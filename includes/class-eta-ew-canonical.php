<?php
/**
 * ETA document serialization (canonical text) and hashing.
 *
 * Implements the algorithm published by the Egyptian Tax Authority at
 * https://sdk.invoicing.eta.gov.eg/document-serialization-approach/ :
 * every property name and value is quoted, property names are upper-cased,
 * values are used exactly as written, and in JSON each array element repeats
 * the array's property name.
 *
 * @package ETA_EW
 */

defined( 'ABSPATH' ) || exit;

/**
 * Canonical serializer.
 */
class ETA_EW_Canonical {

	/**
	 * Canonical text for a decoded document.
	 *
	 * @param mixed  $value Decoded JSON value (see ETA_EW_Json::decode()).
	 * @param string $name  Property name that encloses the value.
	 * @return string
	 */
	public static function serialize( $value, $name = '' ) {
		if ( is_array( $value ) ) {
			$is_list = ( array_keys( $value ) === range( 0, count( $value ) - 1 ) );
			if ( $is_list ) {
				$out = '"' . $name . '"';
				foreach ( $value as $item ) {
					$out .= self::serialize( $item, $name );
				}
				return $out;
			}
			$out = ( '' === $name ) ? '' : '"' . $name . '"';
			foreach ( $value as $key => $item ) {
				$out .= self::serialize( $item, strtoupper( (string) $key ) );
			}
			return $out;
		}
		if ( is_null( $value ) ) {
			return '';
		}
		if ( $value instanceof ETA_EW_Json_Number ) {
			return '"' . $name . '""' . $value->raw . '"';
		}
		if ( is_bool( $value ) ) {
			return '"' . $name . '""' . ( $value ? 'true' : 'false' ) . '"';
		}
		return '"' . $name . '""' . (string) $value . '"';
	}

	/**
	 * Canonical text from a JSON document string.
	 *
	 * @param string $json JSON document (one document, not the submission wrapper).
	 * @return string
	 */
	public static function from_json( $json ) {
		return self::serialize( ETA_EW_Json::decode( $json ) );
	}

	/**
	 * SHA-256 of the canonical text, as a 64 character lowercase hex string.
	 *
	 * @param string $json JSON document.
	 * @return string
	 */
	public static function hash( $json ) {
		return hash( 'sha256', self::from_json( $json ) );
	}
}
