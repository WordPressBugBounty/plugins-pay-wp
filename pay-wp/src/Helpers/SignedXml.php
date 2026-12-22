<?php

namespace WPDesk\GatewayWPPay\Helpers;

final class SignedXml {
	public static function parse( string $xml, string $schema ): ?\DOMDocument {
		if ( '' === $xml || false !== stripos( $xml, '<!DOCTYPE' ) ) {
			return null;
		}

		$previous = libxml_use_internal_errors( true );
		try {
			$document = new \DOMDocument();
			if ( ! $document->loadXML( $xml, LIBXML_NONET ) || $document->doctype
				|| ! $document->schemaValidate( $schema )
				|| false !== strpos( $document->documentElement->textContent, '|' ) ) {
				return null;
			}
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}

		return $document;
	}
}
