<?php

namespace WPDesk\GatewayWPPay\Helpers;

class RPANDecoder {
	// RPAN hash order, https://developers.autopay.pl/pdf?documentId=663, pp. 72–75.
	private const FIELDS = [
		'transaction'   => [
			'orderID',
			'remoteID',
			'amount',
			'currency',
			'gatewayID',
			'paymentDate',
			'paymentStatus',
			'paymentStatusDetails',
			'startAmount',
			'invoiceNumber',
			'customerNumber',
			'customerEmail',
			'customerPhone',
		],
		'recurringData' => [ 'recurringAction', 'clientHash', 'expirationDate' ],
		'cardData'      => [ 'index', 'validityYear', 'validityMonth', 'issuer', 'bin', 'mask' ],
	];

	public function base64_to_array( string $encoded_data ): array {
		if ( '' === $encoded_data || strlen( $encoded_data ) > 65536 ) {
			return [];
		}
		$xml = base64_decode( $encoded_data, true );
		$document = false === $xml ? null : SignedXml::parse( $xml, __DIR__ . '/rpan.xsd' );
		if ( ! $document ) {
			return [];
		}

		$xpath = new \DOMXPath( $document );
		$data  = [ 'serviceID' => $xpath->evaluate( 'string(/recurringActivation/serviceID)' ) ];
		foreach ( self::FIELDS as $section => $fields ) {
			foreach ( $fields as $field ) {
				$value = $xpath->evaluate( "string(/recurringActivation/$section/$field)" );
				if ( '' !== $value ) {
					$data[ $section ][ $field ] = $value;
				}
			}
		}
		$data['hash'] = $xpath->evaluate( 'string(/recurringActivation/hash)' );

		return $data;
	}

	public static function hash_parameters( array $data ): array {
		$parameters = [ $data['serviceID'] ];
		foreach ( self::FIELDS as $section => $fields ) {
			foreach ( $fields as $field ) {
				if ( isset( $data[ $section ][ $field ] ) ) {
					$parameters[] = $data[ $section ][ $field ];
				}
			}
		}

		return $parameters;
	}
}
