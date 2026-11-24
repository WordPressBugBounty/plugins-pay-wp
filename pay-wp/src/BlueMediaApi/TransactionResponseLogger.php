<?php

namespace WPDesk\GatewayWPPay\BlueMediaApi;

use WPPayVendor\BlueMedia\Common\Dto\AbstractDto;
use WPPayVendor\BlueMedia\HttpClient\HttpClientInterface;
use WPPayVendor\Psr\Http\Message\ResponseInterface;
use WPPayVendor\Psr\Log\LoggerInterface;

/** Records non-sensitive details of pre-transaction responses without a hash. */
final class TransactionResponseLogger implements HttpClientInterface {

	private HttpClientInterface $client;

	private LoggerInterface $logger;

	public function __construct( HttpClientInterface $client, LoggerInterface $logger ) {
		$this->client = $client;
		$this->logger = $logger;
	}

	public function post( AbstractDto $requestDto ): ResponseInterface {
		$response = $this->client->post( $requestDto );
		$headers  = $requestDto->getRequest()->getRequestHeaders();
		if ( ! in_array( 'pay-bm-continue-transaction-url', $headers, true ) ) {
			return $response;
		}

		$body     = (string) $response->getBody();
		$previous = libxml_use_internal_errors( true );
		$xml      = strlen( $body ) <= 100000 && stripos( $body, '<!DOCTYPE' ) === false && stripos( $body, '<!ENTITY' ) === false
			? simplexml_load_string( $body, 'SimpleXMLElement', LIBXML_NONET ) : false;
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( $xml && $xml->getName() === 'transaction' && isset( $xml->hash ) ) {
			return $response;
		}

		$context = [
			'http_status' => $response->getStatusCode(),
			'format'      => $xml ? $xml->getName() : 'invalid_xml',
		];
		foreach ( [ 'confirmation', 'reason', 'paymentStatus' ] as $field ) {
			$value = $xml ? (string) ( $xml->$field ?? '' ) : '';
			if ( preg_match( '/^[A-Z_]{1,64}$/D', $value ) ) {
				$context[ $field ] = $value;
			}
		}
		$this->logger->warning( 'Autopay pre-transaction response has no readable hash.', $context );
		return $response;
	}
}
