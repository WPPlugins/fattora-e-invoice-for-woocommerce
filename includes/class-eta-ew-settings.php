<?php
/**
 * Plugin settings.
 *
 * @package ETA_EW
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads, writes and sanitizes the plugin options.
 */
class ETA_EW_Settings {

	/**
	 * Option name holding every setting.
	 */
	const OPTION = 'eta_ew_settings';

	/**
	 * Settings that are encrypted at rest.
	 *
	 * @var string[]
	 */
	const SECRET_KEYS = array( 'client_secret', 'p12_passphrase' );

	/**
	 * Cached settings.
	 *
	 * @var array|null
	 */
	private $cache = null;

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'environment'      => 'preprod',
			'client_id'        => '',
			'client_secret'    => '',
			'rin'              => '',
			'company_name'     => '',
			'branch_id'        => '0',
			'activity_code'    => '4620',
			'country'          => 'EG',
			'governate'        => '',
			'region_city'      => '',
			'street'           => '',
			'building_number'  => '',
			'postal_code'      => '',
			'floor'            => '',
			'room'             => '',
			'landmark'         => '',
			'extra_address'    => '',
			'item_type'        => 'EGS',
			'unit_type'        => 'EA',
			'tax_type'         => 'T1',
			'tax_subtype'      => 'V009',
			'invoice_version'  => '0.9',
			'sign_mode'        => 'none',
			'p12_path'         => '',
			'p12_data_b64'     => '',
			'p12_passphrase'   => '',
			'device_serial'    => '',
			'receipt_type'     => 'SR',
			'auto_submit'      => 'no',
			'auto_status'      => 'processing',
			'queue_retries'    => '3',
			'delete_on_uninstall' => 'no',
		);
	}

	/**
	 * All settings, with secrets decrypted.
	 *
	 * @return array
	 */
	public function all() {
		if ( null === $this->cache ) {
			$stored      = get_option( self::OPTION, array() );
			$stored      = is_array( $stored ) ? $stored : array();
			$settings    = wp_parse_args( $stored, self::defaults() );
			foreach ( self::SECRET_KEYS as $key ) {
				if ( ! empty( $settings[ $key ] ) ) {
					$settings[ $key ] = self::decrypt( $settings[ $key ] );
				}
			}
			$this->cache = $settings;
		}
		return $this->cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key     Setting name.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public function get( $key, $default = '' ) {
		$all = $this->all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Save settings. Secret values are encrypted before they are stored.
	 *
	 * @param array $data Raw settings.
	 * @return void
	 */
	public function update( $data ) {
		$current = $this->all();
		$merged  = wp_parse_args( $data, $current );

		foreach ( self::SECRET_KEYS as $key ) {
			if ( isset( $data[ $key ] ) ) {
				$merged[ $key ] = $data[ $key ];
			} else {
				$merged[ $key ] = $current[ $key ];
			}
		}

		$to_store = $merged;
		foreach ( self::SECRET_KEYS as $key ) {
			if ( '' !== $to_store[ $key ] ) {
				$to_store[ $key ] = self::encrypt( $to_store[ $key ] );
			}
		}

		update_option( self::OPTION, $to_store );
		$this->cache = $merged;
	}

	/**
	 * Whether the store has enough information to submit documents.
	 *
	 * @return bool
	 */
	public function is_configured() {
		$all = $this->all();
		return ( '' !== $all['client_id'] && '' !== $all['client_secret'] && '' !== $all['rin'] );
	}

	/**
	 * Whether the store has a complete issuer address.
	 *
	 * @return bool
	 */
	public function has_issuer_address() {
		$all = $this->all();
		return ( '' !== $all['governate'] && '' !== $all['region_city'] && '' !== $all['street'] && '' !== $all['building_number'] );
	}

	/**
	 * Encryption key derived from the site's auth salt.
	 *
	 * @return string
	 */
	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ), true );
	}

	/**
	 * Encrypt a secret for storage.
	 *
	 * @param string $plain Plain value.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		if ( '' === $plain || ! function_exists( 'openssl_encrypt' ) ) {
			return $plain;
		}
		$iv     = random_bytes( 12 );
		$tag    = '';
		$cipher = openssl_encrypt( $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $cipher ) {
			return $plain;
		}
		return 'enc:' . base64_encode( $iv . $tag . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a stored secret.
	 *
	 * @param string $stored Stored value.
	 * @return string
	 */
	public static function decrypt( $stored ) {
		if ( 0 !== strpos( $stored, 'enc:' ) || ! function_exists( 'openssl_decrypt' ) ) {
			return $stored;
		}
		$raw = base64_decode( substr( $stored, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return '';
		}
		$iv     = substr( $raw, 0, 12 );
		$tag    = substr( $raw, 12, 16 );
		$cipher = substr( $raw, 28 );
		$plain  = openssl_decrypt( $cipher, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		return ( false === $plain ) ? '' : $plain;
	}

	/**
	 * Sanitize settings coming from the settings screen.
	 *
	 * @param array $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = self::defaults();

		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? wp_parse_args( $stored, $defaults ) : $defaults;
		foreach ( self::SECRET_KEYS as $key ) {
			if ( ! empty( $stored[ $key ] ) ) {
				$stored[ $key ] = self::decrypt( $stored[ $key ] );
			}
		}

		$clean = $stored;

		$text_fields = array(
			'client_id', 'rin', 'company_name', 'branch_id', 'activity_code', 'country',
			'governate', 'region_city', 'street', 'building_number', 'postal_code',
			'floor', 'room', 'landmark', 'extra_address', 'device_serial',
		);
		foreach ( $text_fields as $field ) {
			if ( isset( $input[ $field ] ) ) {
				$clean[ $field ] = sanitize_text_field( $input[ $field ] );
			}
		}

		$choices = array(
			'environment'         => array( 'preprod', 'production' ),
			'item_type'           => array( 'EGS', 'GS1', 'GPC' ),
			'unit_type'           => array( 'EA', 'KGM', 'LTR', 'MTR', 'HUR' ),
			'tax_type'            => array( 'T1', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'T8', 'T9', 'T10', 'T11', 'T12', 'T13', 'T14', 'T15', 'T16', 'T17', 'T18', 'T19', 'T20' ),
			'tax_subtype'         => array( 'V001', 'V002', 'V003', 'V004', 'V005', 'V006', 'V007', 'V008', 'V009', 'V010', 'Tbl01', 'Tbl02', 'W001', 'W002', 'W003', 'W004', 'W005', 'W006', 'W007', 'W008', 'W009', 'W010' ),
			'invoice_version'     => array( '0.9', '1.0' ),
			'sign_mode'           => array( 'none', 'p12' ),
			'receipt_type'        => array( 'SR', 'GR', 'CR', 'TR' ),
			'auto_submit'         => array( 'yes', 'no' ),
			'delete_on_uninstall' => array( 'yes', 'no' ),
		);
		foreach ( $choices as $field => $allowed ) {
			if ( isset( $input[ $field ] ) ) {
				$value           = sanitize_text_field( $input[ $field ] );
				$clean[ $field ] = in_array( $value, $allowed, true ) ? $value : $defaults[ $field ];
			}
		}
		if ( isset( $input['auto_submit'] ) && 'yes' !== $input['auto_submit'] ) {
			$clean['auto_submit'] = 'no';
		}

		if ( isset( $input['auto_status'] ) ) {
			$clean['auto_status'] = sanitize_key( $input['auto_status'] );
		}
		if ( isset( $input['queue_retries'] ) ) {
			$clean['queue_retries'] = (string) absint( $input['queue_retries'] );
		}

		// Secrets: an empty field means "keep the stored value".
		foreach ( self::SECRET_KEYS as $field ) {
			if ( ! empty( $input[ $field ] ) ) {
				$clean[ $field ] = sanitize_text_field( $input[ $field ] );
			}
		}

		return $clean;
	}
}
