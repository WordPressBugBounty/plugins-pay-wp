<?php

namespace WPDesk\GatewayWPPay\WooCommerceGateway;

use WPDesk\GatewayWPPay\BlueMediaApi\BlueMediaClient;
use WPDesk\GatewayWPPay\BlueMediaApi\BlueMediaClientFactory;
use WPDesk\GatewayWPPay\BlueMediaApi\Exception\RPANRejected;
use WPDesk\GatewayWPPay\BlueMediaApi\Responses\RPANResponse;
use WPDesk\GatewayWPPay\Helpers\RPANDecoder;
use WPPayVendor\Psr\Log\LoggerInterface;

class SubscriptionGateway extends AbstractEmbedGateway {
	use RefundTrait {
		process_refund as private trait_process_refund;
	}

	const ID = 'wppay_recurring';

	private const ORDER_META_KEY_RPAN_PENDING     = '_autopay_rpan_pending';
	private const ORDER_META_KEY_RPAN             = '_autopay_rpan_value';
	private const ORDER_META_KEY_RPAN_CLIENT_HASH = '_autopay_rpan_client_hash';

	private const ACCEPTANCE_STATE_INIT_SUBSCRIPTION = 'ACCEPTED';
	private const ACCEPTANCE_STATE_PROCESS_RENEWAL   = 'NOT_APPLICABLE';

	private const RECURRING_ACTION_INIT_WITH_PAYMENT = 'INIT_WITH_PAYMENT';
	private const RECURRING_ACTION_INIT_WITH_REFUND  = 'INIT_WITH_REFUND';
	private const RECURRING_ACTION_PROCESS_RENEWAL   = 'AUTO';
	private const AUTOPAY_RECURRING_GATEWAY_ID       = 1503;
	private const MINIMAL_ALLOWED_AMOUNT             = 0.01;

	private const TRANSACTION_DATA_CLIENTHASH_KEY  = 'ClientHash';
	private const TRANSACTION_DATA_REASON_KEY      = 'reason';
	private const TRANSACTION_DATA_REDIRECTURL_KEY = 'redirecturl';

	private const RPAN_CONFIRM = 'CONFIRMED';
	private const RPAN_CUTOVER = 'wppay_rpan_pending_since';

	private string $plugin_url;

	private LoggerInterface $logger;


	public function __construct( BlueMediaClientFactory $client_factory, string $plugin_url, LoggerInterface $logger ) {
		$this->id                 = self::ID;
		$this->icon               = $plugin_url . '/assets/images/icon.svg';
		$this->has_fields         = false;
		$this->method_title       = __( 'Autopay Quick Payments - Recurring', 'pay-wp' );
		$this->method_description = __( 'Autopay online payments for WooCommerce. Pay quickly and securely for subscriptions with credit card.', 'pay-wp' );

		$this->client_factory = $client_factory;
		$this->plugin_url     = $plugin_url;

		$this->init_form_fields();
		$this->init_settings();

		$this->enabled     = $this->get_option( 'enabled', 'no' );
		$this->description = $this->get_option( 'description', 'Autopay online payments for WooCommerce. Pay quickly and securely for subscriptions with credit card.' );
		$this->title       = $this->get_option( 'title', __( 'Autopay Quick Payments - Recurring', 'pay-wp' ) );

		$this->supports = [
			'products',
			'refunds',
			'subscriptions',
			'subscription_cancellation',
			'subscription_suspension',
			'subscription_reactivation',
			'subscription_amount_changes',
			'subscription_date_changes',
			'subscription_payment_method_change',
			'subscription_payment_method_change_customer',
			'subscription_payment_method_change_admin',
			'multiple_subscriptions',
		];
		$this->logger   = $logger;
	}

	public function hooks(): void {
		parent::hooks();
		// Record the first run with pending metadata once, before checkout or callbacks.
		if ( false === get_option( self::RPAN_CUTOVER ) ) {
			add_option( self::RPAN_CUTOVER, time() );
		}

		add_action(
			'woocommerce_scheduled_subscription_payment_' . $this->id,
			[
				$this,
				'scheduled_subscription_payment',
			],
			10,
			2
		);
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );
	}

	public function process_payment( $order_id ): array {
		$order  = wc_get_order( $order_id );
		$client = $this->client_factory->get_client( $order->get_currency() );

		$action           = 0.0 === (float) $order->get_total() ? self::RECURRING_ACTION_INIT_WITH_REFUND : self::RECURRING_ACTION_INIT_WITH_PAYMENT;
		$transaction_data = $this->get_transaction_data( $order, self::ACCEPTANCE_STATE_INIT_SUBSCRIPTION, $action );

		$response = $client->do_recurring_transaction_init( $transaction_data );
		$data     = $response->getData();

		if ( ! empty( $data[ self::TRANSACTION_DATA_REDIRECTURL_KEY ] ) ) {
			// ITN may mark the order paid before the activation notification arrives.
			$order->update_meta_data(
				self::ORDER_META_KEY_RPAN_PENDING,
				[
					'serviceID'       => $client->get_service_id(),
					'remoteID'        => $data['remoteID'] ?? null,
					'amount'          => $transaction_data['Amount'],
					'currency'        => $transaction_data['Currency'],
					'recurringAction' => $transaction_data['RecurringAction'],
				]
			);
			$order->save_meta_data();

			return [
				'result'   => 'success',
				'redirect' => $data[ self::TRANSACTION_DATA_REDIRECTURL_KEY ],
			];
		}

		wc_add_notice( __( 'An error occurred while processing the payment. Please try again. If the error persists, please contact support.', 'pay-wp' ), 'error' );
		if ( isset( $data[ self::TRANSACTION_DATA_REASON_KEY ] ) ) {
			wc_add_notice( sprintf( __( 'Reason: %s', 'pay-wp' ), $data[ self::TRANSACTION_DATA_REASON_KEY ] ), 'error' );
		}

		//TODO: Logger

		return [
			'result' => 'failure',
		];
	}

	private function process_recurring_payment( $order ) {
		$subscription = $this->get_parent_subscription( $order->get_id() );
		$parent_id    = $subscription->get_parent_id();
		$parent_order = wc_get_order( $parent_id );

		$client = $this->client_factory->get_client( $order->get_currency() );

		$transaction_data = $this->get_transaction_data( $order, self::ACCEPTANCE_STATE_PROCESS_RENEWAL, self::RECURRING_ACTION_PROCESS_RENEWAL );
		$transaction_data[ self::TRANSACTION_DATA_CLIENTHASH_KEY ] = $parent_order->get_meta( self::ORDER_META_KEY_RPAN_CLIENT_HASH );

		$subscription->add_order_note( sprintf( __( 'Subscription renewal has begun. Order %s has been created', 'pay-wp' ), $order->get_id() ) );//TODO: Subscription note.

		$client->do_recurring_transaction_init( $transaction_data );
	}

	public function process_rpan(): void {
		$responder = new RPANResponse();
		try {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Preserve the signed Base64 payload for strict decoding and verification.
			$payload = $_POST['recurring'] ?? '';
			$data    = is_string( $payload ) ? ( new RPANDecoder() )->base64_to_array( $payload ) : [];
			if ( ! $data ) {
				throw new RPANRejected( 'invalid_payload' );
			}

			$transaction = $data['transaction'];
			if ( ! $this->client_factory->has_credentials( $transaction['currency'] ) ) {
				throw new RPANRejected( 'missing_credentials' );
			}
			$client = $this->client_factory->get_client( $transaction['currency'] );
			if ( $data['serviceID'] !== $client->get_service_id() ) {
				throw new RPANRejected( 'service_mismatch' );
			}
			if ( ! $client->verify_transaction_hash( RPANDecoder::hash_parameters( $data ), $data['hash'] ) ) {
				throw new RPANRejected( 'invalid_signature' );
			}

			$order = wc_get_order( (int) $transaction['orderID'] );
			if ( ! $order instanceof \WC_Order || (string) $order->get_id() !== $transaction['orderID'] ) {
				throw new RPANRejected( 'order_not_found' );
			}
			$this->record_activation( $order, $data, $client );

			$client_hash = $data['recurringData']['clientHash'];
			// The schema restricts both IDs to single fields, so this always signs exactly three values.
			$response_hash = $client->hashTransactionParameters( [ $data['serviceID'], $client_hash, self::RPAN_CONFIRM ] );
		} catch ( \Throwable $exception ) {
			$reason = $exception instanceof RPANRejected ? $exception->getMessage() : 'internal_error';
			$this->logger->warning( 'RPAN rejected.', [ 'reason' => $reason ] );
			$responder->respond_with_failure( 'Invalid RPAN.' );
			return;
		}

		$responder->respond_with_success( $data['serviceID'], $client_hash, $response_hash, self::RPAN_CONFIRM );
	}

	private function record_activation( \WC_Order $order, array $data, BlueMediaClient $client ): void {
		$transaction = $data['transaction'];
		$client_hash = $data['recurringData']['clientHash'];
		if ( self::ID !== $order->get_payment_method() ) {
			throw new RPANRejected( 'wrong_gateway' );
		}
		if ( $order->get_currency() !== $transaction['currency'] ) {
			throw new RPANRejected( 'currency_mismatch' );
		}
		if ( ! function_exists( 'wcs_order_contains_subscription' ) || ! wcs_order_contains_subscription( $order, 'any' ) ) {
			throw new RPANRejected( 'subscription_missing' );
		}

		$stored      = $order->get_meta( self::ORDER_META_KEY_RPAN );
		$stored_hash = $order->get_meta( self::ORDER_META_KEY_RPAN_CLIENT_HASH );
		if ( '' !== $stored || '' !== $stored_hash ) {
			// A lost acknowledgement must not cause another write, note or token replacement.
			if ( $stored === $data && $stored_hash === $client_hash ) {
				return;
			}
			throw new RPANRejected( 'activation_conflict' );
		}
		if ( $order->has_status( [ 'cancelled', 'refunded', 'trash' ] ) ) {
			throw new RPANRejected( 'invalid_order_status' );
		}

		$pending = $order->get_meta( self::ORDER_META_KEY_RPAN_PENDING );
		if ( '' === $pending ) {
			$this->validate_legacy_activation( $order, $data, $client );
		} elseif ( is_array( $pending ) ) {
			$this->validate_pending_activation( $pending, $data );
		} else {
			throw new RPANRejected( 'invalid_pending_state' );
		}

		$order->update_meta_data( self::ORDER_META_KEY_RPAN, $data );
		$order->update_meta_data( self::ORDER_META_KEY_RPAN_CLIENT_HASH, $client_hash );
		$order->delete_meta_data( self::ORDER_META_KEY_RPAN_PENDING );
		$order->save_meta_data();
		$order->add_order_note( __( 'Subscription renewal successfully completed', 'pay-wp' ) );
	}

	private function validate_pending_activation( array $pending, array $data ): void {
		$transaction = $data['transaction'];
		if ( ( $pending['serviceID'] ?? null ) !== $data['serviceID'] ) {
			throw new RPANRejected( 'pending_service_mismatch' );
		}
		if ( ( $pending['currency'] ?? null ) !== $transaction['currency'] ) {
			throw new RPANRejected( 'pending_currency_mismatch' );
		}
		if ( ( $pending['amount'] ?? null ) !== ( $transaction['startAmount'] ?? $transaction['amount'] ) ) {
			throw new RPANRejected( 'amount_mismatch' );
		}
		if ( isset( $pending['remoteID'] ) && $pending['remoteID'] !== $transaction['remoteID'] ) {
			throw new RPANRejected( 'transaction_mismatch' );
		}
		if ( isset( $data['recurringData']['recurringAction'] ) && ( $pending['recurringAction'] ?? null ) !== $data['recurringData']['recurringAction'] ) {
			throw new RPANRejected( 'action_mismatch' );
		}
	}

	private function validate_legacy_activation( \WC_Order $order, array $data, BlueMediaClient $client ): void {
		// Creation and cutover timestamps have only second precision. Only later orders are unambiguous.
		$cutover = (int) get_option( self::RPAN_CUTOVER );
		$created = $order->get_date_created();
		if ( ! $created || $cutover <= 0 || $cutover > time() || $created->getTimestamp() > $cutover ) {
			throw new RPANRejected( 'missing_pending_state' );
		}
		if ( ! wcs_order_contains_subscription( $order, 'parent' ) ) {
			throw new RPANRejected( 'not_parent_order' );
		}

		$remote_id = (string) $order->get_transaction_id();
		if ( '' === $remote_id && ! $order->has_status( [ 'pending', 'on-hold', 'failed' ] ) ) {
			throw new RPANRejected( 'missing_transaction' );
		}
		if ( '' !== $remote_id && $remote_id !== $data['transaction']['remoteID'] ) {
			throw new RPANRejected( 'transaction_mismatch' );
		}

		$refund = 0.0 === (float) $order->get_total();
		$action = $refund ? self::RECURRING_ACTION_INIT_WITH_REFUND : self::RECURRING_ACTION_INIT_WITH_PAYMENT;
		if ( isset( $data['recurringData']['recurringAction'] ) && $data['recurringData']['recurringAction'] !== $action ) {
			throw new RPANRejected( 'action_mismatch' );
		}
		// 2.3.4 did not persist the filtered amount. Never replay a checkout filter during a callback.
		$transaction = $data['transaction'];
		$amount      = number_format( $refund ? self::MINIMAL_ALLOWED_AMOUNT : (float) $order->get_total(), 2, '.', '' );
		if ( $amount !== ( $transaction['startAmount'] ?? $transaction['amount'] )
			&& ( $refund || ! $client->confirms_recurring_transaction( $transaction ) ) ) {
			throw new RPANRejected( 'amount_mismatch' );
		}
	}

	public function process_refund( $order_id, $amount = null, $reason = '' ) {
		$refund_response = $this->trait_process_refund( $order_id, $amount, $reason );
		$order           = wc_get_order( $order_id );

		if ( is_wp_error( $refund_response ) ) {
			$order->add_order_note( sprintf( __( 'Refund failed: %s', 'pay-wp' ), $refund_response->get_error_message() ) );
			$this->logger->log( 'debug', 'Refund failed:  ' . print_r( $refund_response, true ) );

			return $refund_response;
		}

		$subscription = $this->get_parent_subscription( $order_id );
		if ( ! $subscription ) {
			$order->add_order_note( sprintf( __( 'Subscription for order %s not found', 'pay-wp' ), $order_id ) );
			$this->logger->log( 'debug', sprintf( 'Subscription for order %s not found', $order_id ) );

			return false;
		}

		$subscription->cancel_order( __( 'Subscription cancelled. Order has been refunded.', 'pay-wp' ) );
		$order->add_order_note( sprintf( __( 'Subscription %s cancelled', 'pay-wp' ), $subscription->get_id() ) );

		return $refund_response;
	}

	private function get_transaction_amount( \WC_Order $order, string $action ): string {
		$amount = self::RECURRING_ACTION_INIT_WITH_REFUND === $action
			? self::MINIMAL_ALLOWED_AMOUNT
			: apply_filters( 'wp_pay\payment\amount', number_format( $order->get_total(), 2, '.', '' ), $order );

		return number_format( $amount, 2, '.', '' );
	}

	private function get_transaction_data( $order, string $acceptanceState, string $recurringAction ) {
		return [
			'OrderID'                  => $order->get_id(),
			'Amount'                   => $this->get_transaction_amount( $order, $recurringAction ),
			'Description'              => apply_filters( 'wp_pay\payment\description', __( 'Autopay transaction', 'pay-wp' ), $order, $this ),
			'GatewayID'                => self::AUTOPAY_RECURRING_GATEWAY_ID,
			'Currency'                 => $order->get_currency(),
			'CustomerEmail'            => $order->get_billing_email(),
			'RecurringAcceptanceState' => $acceptanceState,
			'RecurringAction'          => $recurringAction,
		];
	}

	public function scheduled_subscription_payment( $amount_to_charge, $order ) {
		$order->add_order_note( 'Processing renewal' );
		$this->process_recurring_payment( $order );
	}

	public function is_available() {
		$cart = WC()->cart;
		if ( ! empty( $cart ) && $this->enabled === 'yes' ) {
			/** @var WC_Product $item */
			foreach ( $cart->get_cart() as $cart_item ) {
				$item = $cart_item['data'];
				if ( $item->is_type( [ 'subscription', 'subscription_variation' ] ) ) {
					return true;
				}
				if ( isset( $cart_item['wcsatt_data']['active_subscription_scheme'] ) && ! empty( $cart_item['wcsatt_data']['active_subscription_scheme'] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	private function get_parent_subscription( $order_id ) {

		$subscriptions       = wcs_get_subscriptions_for_order( $order_id, [ 'order_type' => 'any' ] );
		$parent_subscription = null;
		foreach ( $subscriptions as $subscription ) {
			$parent_subscription = $subscription;
		}

		return $parent_subscription;
	}
}
