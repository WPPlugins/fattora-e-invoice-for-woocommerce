<?php
/**
 * CAdES-BES signing of ETA documents.
 *
 * ETA requires every submitted document (and every receipt batch) to carry a
 * CAdES-BES signature made with the taxpayer's own certificate. The algorithm
 * is published at https://sdk.invoicing.eta.gov.eg/receipt-batch-signature-creation/
 *
 * The plugin can only sign with a certificate whose private key it can read, so
 * this class accepts a PKCS#12 file (.pfx/.p12) that the store owner uploads.
 * Certificates that live on a USB token cannot be used this way; see readme.txt.
 *
 * @package ETA_EW
 */

defined( 'ABSPATH' ) || exit;

/**
 * Minimal DER writer/reader.
 */
class ETA_EW_Der {

	/**
	 * Encode a length.
	 *
	 * @param int $length Length.
	 * @return string
	 */
	public static function length( $length ) {
		if ( $length < 0x80 ) {
			return chr( $length );
		}
		$bytes = ltrim( pack( 'N', $length ), "\0" );
		return chr( 0x80 | strlen( $bytes ) ) . $bytes;
	}

	/**
	 * Encode a tag-length-value block.
	 *
	 * @param int    $tag   Tag byte.
	 * @param string $value Content.
	 * @return string
	 */
	public static function tlv( $tag, $value ) {
		return chr( $tag ) . self::length( strlen( $value ) ) . $value;
	}

	/**
	 * SEQUENCE.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function sequence( $content ) {
		return self::tlv( 0x30, $content );
	}

	/**
	 * SET.
	 *
	 * @param string $content Content.
	 * @return string
	 */
	public static function set( $content ) {
		return self::tlv( 0x31, $content );
	}

	/**
	 * OCTET STRING.
	 *
	 * @param string $bytes Bytes.
	 * @return string
	 */
	public static function octet_string( $bytes ) {
		return self::tlv( 0x04, $bytes );
	}

	/**
	 * INTEGER from a positive number.
	 *
	 * @param int $number Number.
	 * @return string
	 */
	public static function integer( $number ) {
		$bytes = ltrim( pack( 'N', (int) $number ), "\0" );
		if ( '' === $bytes ) {
			$bytes = "\0";
		}
		if ( ord( $bytes[0] ) > 0x7F ) {
			$bytes = "\0" . $bytes;
		}
		return self::tlv( 0x02, $bytes );
	}

	/**
	 * NULL.
	 *
	 * @return string
	 */
	public static function null_value() {
		return "\x05\x00";
	}

	/**
	 * OBJECT IDENTIFIER.
	 *
	 * @param string $oid Dotted OID.
	 * @return string
	 */
	public static function oid( $oid ) {
		$parts = explode( '.', $oid );
		$first = ( 40 * (int) $parts[0] ) + (int) $parts[1];
		$out   = chr( $first );
		for ( $i = 2; $i < count( $parts ); $i++ ) {
			$value = (int) $parts[ $i ];
			$chunk = chr( $value & 0x7F );
			$value = $value >> 7;
			while ( $value > 0 ) {
				$chunk = chr( 0x80 | ( $value & 0x7F ) ) . $chunk;
				$value = $value >> 7;
			}
			$out .= $chunk;
		}
		return self::tlv( 0x06, $out );
	}

	/**
	 * UTCTime.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string
	 */
	public static function utc_time( $timestamp ) {
		return self::tlv( 0x17, gmdate( 'ymdHis', $timestamp ) . 'Z' );
	}

	/**
	 * Context specific constructed tag, for example [0] EXPLICIT.
	 *
	 * @param int    $number Tag number.
	 * @param string $value  Content.
	 * @return string
	 */
	public static function context( $number, $value ) {
		return self::tlv( 0xA0 | $number, $value );
	}

	/**
	 * Read one TLV block.
	 *
	 * @param string $der    DER bytes.
	 * @param int    $offset Cursor, advanced past the block.
	 * @return array{tag:int,start:int,length:int,total:int,value:string}
	 * @throws RuntimeException When the DER is malformed.
	 */
	public static function read( $der, &$offset ) {
		$start = $offset;
		if ( $offset + 2 > strlen( $der ) ) {
			throw new RuntimeException( 'Truncated DER.' );
		}
		$tag  = ord( $der[ $offset ] );
		$len  = ord( $der[ $offset + 1 ] );
		$head = 2;
		if ( $len & 0x80 ) {
			$count = $len & 0x7F;
			$len   = 0;
			for ( $i = 0; $i < $count; $i++ ) {
				$len = ( $len << 8 ) | ord( $der[ $offset + 2 + $i ] );
			}
			$head += $count;
		}
		$value = substr( $der, $offset + $head, $len );
		$total = $head + $len;
		$offset += $total;
		return array(
			'tag'    => $tag,
			'start'  => $start,
			'length' => $len,
			'total'  => $total,
			'value'  => $value,
		);
	}
}

/**
 * Builds a CAdES-BES signature over the canonical document text.
 */
class ETA_EW_Signer {

	const OID_DATA                = '1.2.840.113549.1.7.1';
	const OID_SIGNED_DATA         = '1.2.840.113549.1.7.2';
	const OID_CONTENT_TYPE        = '1.2.840.113549.1.9.3';
	const OID_MESSAGE_DIGEST      = '1.2.840.113549.1.9.4';
	const OID_SIGNING_TIME        = '1.2.840.113549.1.9.5';
	const OID_SIGNING_CERT_V2     = '1.2.840.113549.1.9.16.2.47';
	const OID_SHA256              = '2.16.840.1.101.3.4.2.1';
	const OID_RSA_ENCRYPTION      = '1.2.840.113549.1.1.1';
	const OID_SHA256_WITH_RSA     = '1.2.840.113549.1.1.11';

	/**
	 * Private PKCS#12 temporary file path.
	 *
	 * @var string
	 */
	private $p12_path;

	/**
	 * PKCS#12 passphrase.
	 *
	 * @var string
	 */
	private $passphrase;

	/**
	 * Constructor.
	 *
	 * @param string $p12_path   Private temporary file path.
	 * @param string $passphrase Passphrase.
	 */
	public function __construct( $p12_path, $passphrase ) {
		$this->p12_path   = $p12_path;
		$this->passphrase = $passphrase;
	}

	/**
	 * Whether the certificate can be opened.
	 *
	 * @return true|WP_Error
	 */
	public function check() {
		if ( ! function_exists( 'openssl_pkcs12_read' ) ) {
			return new WP_Error( 'eta_ew_no_openssl', __( 'The PHP OpenSSL extension is not available on this server, so documents cannot be signed.', 'fattora-e-invoice-for-woocommerce' ) );
		}
		if ( ! is_readable( $this->p12_path ) ) {
			return new WP_Error( 'eta_ew_no_certificate', __( 'The certificate could not be read. Upload it again in the plugin settings.', 'fattora-e-invoice-for-woocommerce' ) );
		}
		$certs = array();
		if ( ! openssl_pkcs12_read( file_get_contents( $this->p12_path ), $certs, $this->passphrase ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
			return new WP_Error( 'eta_ew_bad_certificate', __( 'The certificate file could not be opened with that passphrase.', 'fattora-e-invoice-for-woocommerce' ) );
		}
		return true;
	}

	/**
	 * Sign a canonical document text.
	 *
	 * @param string $canonical Canonical text.
	 * @return string|WP_Error Base64 CAdES-BES signature.
	 */
	public function sign( $canonical ) {
		$check = $this->check();
		if ( is_wp_error( $check ) ) {
			return $check;
		}

		$certs = array();
		openssl_pkcs12_read( file_get_contents( $this->p12_path ), $certs, $this->passphrase ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$cert_der = self::pem_to_der( $certs['cert'] );
		$parts    = self::certificate_parts( $cert_der );

		$digest    = hash( 'sha256', $canonical, true );
		$cert_hash = hash( 'sha256', $cert_der, true );

		$attributes_content = self::attribute( self::OID_CONTENT_TYPE, ETA_EW_Der::set( ETA_EW_Der::oid( self::OID_DATA ) ) )
			. self::attribute( self::OID_MESSAGE_DIGEST, ETA_EW_Der::set( ETA_EW_Der::octet_string( $digest ) ) )
			. self::attribute( self::OID_SIGNING_TIME, ETA_EW_Der::set( ETA_EW_Der::utc_time( time() ) ) )
			. self::attribute(
				self::OID_SIGNING_CERT_V2,
				ETA_EW_Der::set( ETA_EW_Der::sequence( ETA_EW_Der::sequence( ETA_EW_Der::octet_string( $cert_hash ) ) ) )
			);

		// Sign the SET OF encoding; carry it in the SignerInfo as [0] IMPLICIT.
		$signed_attributes = ETA_EW_Der::set( $attributes_content );

		$signature = '';
		if ( ! openssl_sign( $signed_attributes, $signature, $certs['pkey'], OPENSSL_ALGO_SHA256 ) ) {
			return new WP_Error( 'eta_ew_sign_failed', __( 'The document could not be signed with that certificate.', 'fattora-e-invoice-for-woocommerce' ) );
		}

		$sha256_alg = ETA_EW_Der::sequence( ETA_EW_Der::oid( self::OID_SHA256 ) . ETA_EW_Der::null_value() );

		$signer_info = ETA_EW_Der::sequence(
			ETA_EW_Der::integer( 1 )
			. ETA_EW_Der::sequence( $parts['issuer'] . $parts['serial'] )
			. $sha256_alg
			. ETA_EW_Der::context( 0, $attributes_content )
			. ETA_EW_Der::sequence( ETA_EW_Der::oid( self::OID_SHA256_WITH_RSA ) . ETA_EW_Der::null_value() )
			. ETA_EW_Der::octet_string( $signature )
		);

		$certificates = ETA_EW_Der::context( 0, $cert_der );
		if ( ! empty( $certs['extracerts'] ) ) {
			foreach ( $certs['extracerts'] as $extra ) {
				$certificates .= self::pem_to_der( $extra );
			}
			$certificates = ETA_EW_Der::context( 0, $certificates );
		}

		$signed_data = ETA_EW_Der::sequence(
			ETA_EW_Der::integer( 1 )
			. ETA_EW_Der::set( $sha256_alg )
			. ETA_EW_Der::sequence( ETA_EW_Der::oid( self::OID_DATA ) )
			. $certificates
			. ETA_EW_Der::set( $signer_info )
		);

		$content_info = ETA_EW_Der::sequence(
			ETA_EW_Der::oid( self::OID_SIGNED_DATA )
			. ETA_EW_Der::context( 0, $signed_data )
		);

		return base64_encode( $content_info ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Build one signed attribute.
	 *
	 * @param string $oid    Attribute OID.
	 * @param string $values Encoded SET OF values.
	 * @return string
	 */
	private static function attribute( $oid, $values ) {
		return ETA_EW_Der::sequence( ETA_EW_Der::oid( $oid ) . $values );
	}

	/**
	 * Strip PEM armour.
	 *
	 * @param string $pem PEM text.
	 * @return string
	 */
	public static function pem_to_der( $pem ) {
		$body = preg_replace( '/-----(BEGIN|END)[^-]+-----/', '', $pem );
		return base64_decode( preg_replace( '/\s+/', '', $body ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	/**
	 * Extract the issuer name and serial number from a certificate.
	 *
	 * @param string $cert_der Certificate DER.
	 * @return array{issuer:string,serial:string}
	 * @throws RuntimeException When the certificate cannot be parsed.
	 */
	public static function certificate_parts( $cert_der ) {
		$offset = 0;
		$outer  = ETA_EW_Der::read( $cert_der, $offset );
		$offset = 0;
		$tbs    = ETA_EW_Der::read( $outer['value'], $offset );

		$inner  = 0;
		$field  = ETA_EW_Der::read( $tbs['value'], $inner );
		if ( 0xA0 === $field['tag'] ) {
			$field = ETA_EW_Der::read( $tbs['value'], $inner );
		}
		$serial = substr( $tbs['value'], $field['start'], $field['total'] );

		$field = ETA_EW_Der::read( $tbs['value'], $inner ); // signature algorithm.
		$field = ETA_EW_Der::read( $tbs['value'], $inner ); // issuer.
		$issuer = substr( $tbs['value'], $field['start'], $field['total'] );

		return array(
			'issuer' => $issuer,
			'serial' => $serial,
		);
	}
}
