<?php

namespace WPDesk\GatewayWPPay\BlueMediaApi;

use WPDesk\GatewayWPPay\WooCommerceGateway\StandardPaymentGateway;
use WPPayVendor\Psr\Log\LoggerInterface;

class BlueMediaClientFactory {

	/**
	 * @var \WC_Settings_API
	 */
	private $settings;

	private LoggerInterface $logger;

	public function __construct( LoggerInterface $logger ) {
		$this->logger = $logger;
	}

	public function set_settings( \WC_Settings_API $settings ): void {
		$this->settings = $settings;
	}

	public function get_settings(): \WC_Settings_API {
		return $this->settings;
	}

	public function has_credentials( string $currency = 'PLN' ): bool {
		$a           = unserialize( $this->settings->get_option( 'pos' ) ) ?? [];
		$credentials = $a[ $currency ] ?? [];

		return ! empty( $credentials );
	}

	public function get_client( string $currency = 'PLN' ): BlueMediaClient {
		$a           = unserialize( $this->settings->get_option( 'pos' ) ) ?? [];
		$credentials = $a[ $currency ] ?? [];
		if ( empty( $credentials ) ) {
			$this->logger->debug( sprintf( 'Credentials for currency \'%s\' not found', $currency ) );
			throw new BlueMediaNoCredentilalsException( sprintf( /* translators: %s: currency code. */ __( 'No valid credentials for currency %s', 'pay-wp' ), $currency ) );
		}

		if ( $this->settings->get_option( StandardPaymentGateway::SETTINGS_FIELD_TEST ) === 'yes' ) {
			return new BlueMediaClientTest( $credentials['wppay'], $credentials['hash'], 'sha256', '|', null, $this->logger );
		}

		return new BlueMediaClient( $credentials['wppay'], $credentials['hash'], 'sha256', '|', null, $this->logger );
	}
}
