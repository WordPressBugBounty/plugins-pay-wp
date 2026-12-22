<?php

namespace WPDesk\GatewayWPPay\WooCommerceGateway;

use WPDesk\GatewayWPPay\Helpers\WalletPayment;

use WPDesk\GatewayWPPay\BlueMediaApi\BlueMediaClientFactory;
use WPDesk\GatewayWPPay\BlueMediaApi\BlueMediaNoCredentilalsException;
use WPDesk\GatewayWPPay\Helpers\ItnMessage;
use WPPayVendor\BlueMedia\Itn\ValueObject\ItnResponse\ItnResponse;
use WPPayVendor\Psr\Log\LoggerInterface;

final class StandardPaymentGateway extends \WC_Payment_Gateway {
	use RefundTrait;

	const ID                          = 'wppay';
	const SETTINGS_FIELD_ID           = 'id';
	const SETTINGS_FIELD_HASH         = 'hash';
	const SETTINGS_FIELD_TEST         = 'test_mode';
	public const SETTINGS_LOGGER_TEST = 'logger';
	const SETTINGS_FIELD_EMBED        = 'embed';
	const SETTINGS_FIELD_SUBSCRIPTION = 'subscription';

	const AJAX_ACTION_GET_SINGLE_CURRENCY       = 'wppay_get_single_currency';
	const NONCE_AJAX_ACTION_GET_SINGLE_CURRENCY = 'nonce_wppay_get_single_currency';

	const SUPPORTED_CURRENCIES = [ 'PLN', 'EUR', 'GBP', 'USD' ];

	/**
	 * @var BlueMediaClientFactory
	 */
	private $client_factory;

	/**
	 * Optional URL to view a transaction.
	 *
	 * @var string
	 */
	public $view_transaction_url = 'https://oplacasie.bm.pl/admin/transaction/%s';

	private LoggerInterface $logger;

	public function __construct( BlueMediaClientFactory $client_factory, string $plugin_url, LoggerInterface $logger ) {
		$this->client_factory = $client_factory;

		$this->id                 = self::ID;
		$this->icon               = $plugin_url . '/assets/images/icon.svg';
		$this->has_fields         = true;
		$this->method_title       = __( 'Autopay Quick Payments', 'pay-wp' );
		$this->method_description = __( 'Autopay online payments for WooCommerce. Pay quickly and securely with electronic transfer, BLIK, G-Pay, Apple Pay or credit card.', 'pay-wp' );

		$this->init_form_fields();
		$this->init_settings();

		$this->enabled     = $this->get_option( 'enabled', 'no' );
		$this->description = $this->get_option( 'description', 'Autopay - Zapłać szybko i bezpiecznie dowolną metodą.' );

		$this->title = $this->get_option( 'title', __( 'Autopay Quick Payments', 'pay-wp' ) );

		$this->supports = [
			'products',
			'refunds',
		];

		$this->logger = $logger;
	}

	public function init_form_fields(): void {
		$this->form_fields = [
			'main_settings'           => [
				'title' => __( 'Main settings', 'pay-wp' ),
				'type'  => 'title',
			],
			'registration_info'       => [
				'type' => 'registration_info',
			],
			'enabled'                 => [
				'title'   => __( 'Enable/Disable', 'pay-wp' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable Autopay', 'pay-wp' ),
				'default' => 'no',
			],
			self::SETTINGS_FIELD_TEST => [
				'title'       => __( 'Test mode', 'pay-wp' ),
				'type'        => 'checkbox',
				'label'       => __( 'Make test payments only', 'pay-wp' ),
				'description' => __(
					'The ID and Hash Key for the test environment are different from the production data. To get the data for the test environment, please contact - dws@autopay.pl.',
					'pay-wp'
				),
				'default'     => 'no',
			],
			'title'                   => [
				'title'       => __( 'Title', 'pay-wp' ),
				'type'        => 'text',
				'description' => __(
					'The name of the payment gateway that the customer sees when placing an order.',
					'pay-wp'
				),
				'desc_tip'    => false,
			],
			'description'             => [
				'description' => __(
					'Description of the payment gateway that the customer sees when placing an order.',
					'pay-wp'
				),
				'default'     => __(
					'Autopay online payments. Pay by electronic transfer, traditional bank transfer or credit card.',
					'pay-wp'
				),
				'type'        => 'textarea',
			],
			'pos'                     => [
				'title' => __( 'Currency management', 'pay-wp' ),
				'type'  => 'accounts',
			],
		];
	}

	public function generate_registration_info_html( $key, $data ) {
		ob_start();
		include __DIR__ . '/../views/registration_info.php';

		return ob_get_clean();
	}

	public function hooks(): void {
		add_action(
			'woocommerce_update_options_payment_gateways_' . $this->id,
			[
				$this,
				'process_admin_options',
			]
		);

		add_action( 'woocommerce_receipt_wppay', [ $this, 'receipt_page' ] );

		add_filter(
			'woocommerce_payment_gateways',
			function ( $methods ) {
				$methods[] = $this;

				return $methods;
			}
		);

		add_action(
			'wp_ajax_' . self::AJAX_ACTION_GET_SINGLE_CURRENCY,
			[ $this, 'ajax_get_single_currency_process' ]
		);
	}

	public function itn_response(): void {
		$stage = 'payload';
		try {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- The signed callback payload must remain intact for parsing and hash verification.
			$transactions = $_REQUEST['transactions'] ?? '';
			$message      = ItnMessage::parse( $transactions );
			$itn          = $message->get_itn();
			$stage        = 'credentials';
			$bm_client    = $this->client_factory->get_client( $itn->getCurrency() );
			$stage        = 'hash';
			if ( ! $bm_client->checkHash( $message ) ) {
				throw new \RuntimeException( 'Invalid ITN hash.' );
			}
			$stage = 'order matching';
			$order = WalletPayment::resolve_order( $itn->getOrderID() );
			if ( ! WalletPayment::confirm_itn( $order, $itn, $bm_client->get_service_id(), $message->toArray()['startAmount'] ?? $itn->getAmount() ) ) {
				throw new \RuntimeException( 'ITN does not match the order.' );
			}
		} catch ( \Throwable $exception ) {
			$context = [
				'stage'     => $stage,
				'exception' => get_class( $exception ),
			];
			if ( $exception instanceof \InvalidArgumentException && 0 === strpos( $exception->getMessage(), 'Invalid ITN ' ) ) {
				$context['reason'] = $exception->getMessage();
			}
			$this->logger->warning( 'ITN rejected.', $context );
			wp_die( 'NOTCONFIRMED', '', [ 'response' => 400 ] );
			return;
		}
		$status = $itn->getPaymentStatus();

		BlikZeroEmbedGateway::update_blik_status( $order->get_id(), $status );

		if ( $status === 'SUCCESS' ) {
			if ( $order->has_status(
				[
					'wc-pending',
					'pending',
					'wc-failed',
					'failed',
					'wc-on-hold',
					'on-hold',
				]
			) ) {
				if ( $order->has_status( [ 'wc-failed', 'failed' ] ) ) {
					$order->add_order_note(
						__(
							'Override FAILURE status due to ITN message',
							'pay-wp'
						)
					);
				}
			}
			$order->payment_complete( $itn->getRemoteID() );

		} elseif ( $status === 'FAILURE' && ( strpos( $itn->getOrderID(), 'wpw' ) !== 0
			|| get_option( 'wppay_wallet_pending_' . $order->get_id() ) === $itn->getOrderID() ) ) {
			if ( $order->has_status( [ 'wc-pending', 'pending', 'wc-on-hold', 'on-hold' ] ) ) {
				$order->update_status( 'failed' );
			}
		}
		if ( in_array( $status, [ 'SUCCESS', 'FAILURE' ], true ) ) {
			WalletPayment::finish_attempt( $order->get_id(), $itn->getOrderID() );
		}

		$itnResponse = $bm_client->doItnInResponse( $itn, true );
		/** @var ItnResponse $responseData */
		$responseData = $itnResponse->getData();
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output is the XML response generated for the payment provider.
		die( $responseData->toXml() );
	}

	public function return_after_transaction(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- The service ID is cast to an integer.
		$serviceId = (int) ( $_GET['ServiceID'] ?? 0 );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The reference is validated when resolving the order.
		$order_id  = isset( $_GET['OrderID'] ) && is_string( $_GET['OrderID'] ) ? wp_unslash( $_GET['OrderID'] ) : '';
		$hash      = sanitize_text_field( wp_unslash( $_GET['Hash'] ?? '' ) );

		try {
			$order = WalletPayment::resolve_order( $order_id );
			if ( ! $order ) {
				throw new \RuntimeException( __( 'Incorrect payment reference.', 'pay-wp' ) );
			}
		} catch ( \Exception $e ) {
			error_log( print_r( $e, true ) );
			wp_die( esc_html( $e->getMessage() ) );
		}
		$bm_client = $this->client_factory->get_client( $order->get_currency() );

		$data = [
			'ServiceID' => $serviceId,
			'OrderID'   => $order_id,
			'Hash'      => $hash,
		];

		$valid = $bm_client->doConfirmationCheck( $data );
		if ( $valid ) {
			wp_redirect( $order->get_checkout_order_received_url() );
		} else {
			$order->add_order_note( __( 'Incorrect hash sent from BM', 'pay-wp' ) );
		}
	}

	public function process_payment( $order_id ): array {
		global $woocommerce;
		$order = new \WC_Order( $order_id );
		WalletPayment::assert_can_start( [ 'orderID' => $order_id ] );
		$order->add_order_note( __( 'Redirected to payment', 'pay-wp' ) );
		$woocommerce->cart->empty_cart();

		if ( isset( $_REQUEST['channel'] ) ) {
			$order->update_meta_data( 'wppay_channel', sanitize_key( $_REQUEST['channel'] ) );
			$order->save();
		}

		return [
			'result'   => 'success',
			'redirect' => $order->get_checkout_payment_url( true ),
		];
	}

	public function receipt_page( $order_id ): void {
		try {
			$order = new \WC_Order( $order_id );

			$form = $this->generate_payment_form( $order );
			echo '<p>' . esc_html__(
				'Thank you for placing your order. Click to make payment by using Autopay.',
				'pay-wp'
			) . '</p>';
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The generated payment form contains required HTML.
			echo $form;
		} catch ( \InvalidArgumentException $e ) {
			esc_html_e( 'An error occurred while processing the payment. Please try again. If the error persists, please contact support.', 'pay-wp' );
		} catch ( BlueMediaNoCredentilalsException $e ) {
			esc_html_e(
				'The payment method was not configured correctly and is not available.',
				'pay-wp'
			);
		}
	}

	private function generate_payment_form( \WC_Order $order ): string {
		$bm_client = $this->client_factory->get_client( $order->get_currency() );

		$transaction = [
			'orderID'       => $order->get_id(),
			'amount'        => apply_filters( 'wp_pay\payment\amount', number_format( $order->get_total(), 2, '.', '' ), $order ),
			'description'   => apply_filters( 'wp_pay\payment\description', __( 'Autopay transaction', 'pay-wp' ), $order, $this ),
			'currency'      => $order->get_currency(),
			'customerEmail' => $order->get_billing_email(),
		];
		$channel     = get_post_meta( $order->get_id(), 'wppay_channel', true );
		if ( ! empty( $channel ) ) {
			$transaction['gatewayID'] = $channel;
		}

		$result = $bm_client->getTransactionRedirect( $transaction );

		return $result->getData();
	}

	public function admin_options(): void {
		?>
		<table class="form-table">
		<?php
			$this->generate_settings_html();
		?>
			</table>
		<?php
	}

	/**
	 * @internal Magic WC_Settings method.
	 */
	public function validate_accounts_field( $key, $value ): string {
		$value = ! is_array( $value ) ? [] : $value;

		foreach ( $value as $currency => $pos ) {
			foreach ( $pos as $pos_key => $pos_value ) {
				$value[ $currency ][ $pos_key ] = wp_kses_post( trim( stripslashes( $pos_value ) ) );
			}
		}

		return serialize( $value );
	}

	/**
	 * @internal Magic WC_Settings method.
	 */
	public function generate_accounts_html( $key, $data ): string {
		$field_key = $this->get_field_key( $key );
		$defaults  = [
			'title'    => '',
			'desc_tip' => false,
		];

		$data = wp_parse_args( $data, $defaults );

		$default  = [
			get_woocommerce_currency() => [],
		];
		$profiles = ! empty( $this->get_option( $key ) ) ? unserialize( $this->get_option( $key ) ) : $default;

		ob_start();
		include __DIR__ . '/../views/wppay-settings-pos.php';

		return ob_get_clean();
	}

	/**
	 * @internal Magic WC_Settings method.
	 */
	public function generate_payments_html( $key, $data ): string {
		$possibleChannels = $this->getPaymentChannels();

		$field_key = $this->get_field_key( $key );
		$defaults  = [
			'title'    => '',
			'desc_tip' => false,
		];

		$data           = wp_parse_args( $data, $defaults );
		$sortedChannels = ! empty( $this->get_option( $key ) ) ? unserialize( $this->get_option( $key ) ) : array_keys( $possibleChannels );

		$intersection = array_diff( array_keys( $possibleChannels ), $sortedChannels );
		if ( count( $intersection ) > 0 ) {
			$sortedChannels += $intersection;
		}

		ob_start();
		include __DIR__ . '/views/wppay-settings-payments.php';

		return ob_get_clean();
	}

	/**
	 * @return array{'gatewayID' :int, 'gatewayName': string, 'gatewayType': string, 'bankName': string, 'iconURL': string}
	 */
	protected function getPaymentChannels(): array {
		try {
			$list = $this->client_factory->get_client()->getPaywayList();
		} catch ( \Exception $e ) {
			error_log( $e->getMessage() );
			$list = [];
		}

		$indexedList = [];
		foreach ( $list->getData() as $channel ) {
			$indexedList[ $channel['gatewayID'] ] = $channel;
		}

		return $indexedList;
	}

	public function validate_payments_field( $key, $value ): string {
		$value = ! is_array( $value ) ? [] : $value;

		return serialize( $value );
	}

	/**
	 * @internal
	 */
	public function ajax_get_single_currency_process(): void {
		try {
			if ( ! wp_verify_nonce(
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- The nonce is verified by wp_verify_nonce.
				( $_POST['security'] ?? '' ),
				self::NONCE_AJAX_ACTION_GET_SINGLE_CURRENCY
			) && ! current_user_can( 'manage_options' ) ) {
				throw new \RuntimeException( 'Error, you are not allowed to do this action' );
			}

			$currency = sanitize_text_field( wp_unslash( $_POST['currency'] ?? '' ) );
			$currency = wp_kses_post( trim( stripslashes( $currency ) ) );

			if ( ! in_array( $currency, self::SUPPORTED_CURRENCIES ) ) {
				throw new \RuntimeException( 'Error, this currency is not supported' );
			}

			wp_send_json(
				[
					'success' => true,
					'content' => $this->generate_single_pos( $currency ),
				]
			);
		} catch ( \Exception $e ) {
			wp_send_json(
				[
					'success' => false,
					'message' => $e->getMessage(),
				]
			);
		}
	}

	public function generate_single_pos( string $currency ): string {

		$is_default_profile = false;
		$is_test_mode       = false;
		$field_key          = $this->get_field_key( 'pos' );

		ob_start();
		include __DIR__ . '/../views/wppay-settings-pos-item.php';

		return ob_get_clean();
	}
}
