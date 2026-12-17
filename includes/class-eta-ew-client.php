<?php
/**
 * ETA API client.
 *
 * Endpoints and the OAuth 2.0 client credentials flow are documented at
 * https://sdk.invoicing.eta.gov.eg/api/01-login-as-taxpayer-system/ and
 * https://sdk.invoicing.eta.gov.eg/einvoicingapi/01-submit-documents/
 *
 * @package ETA_EW
 */

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the ETA identity service and the eInvoicing / eReceipt APIs.
 */
class ETA_EW_Client {

	/**
	 * Settings.
	 *
	 * @var ETA_EW_Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param ETA_EW_Settings|null $settings Settings.
	 */
	public function __construct( $settings = null ) {
		$this->settings = $settings ? $settings : new ETA_EW_Settings();
	}

	/**
	 * Identity service base URL.
	 *
	 * @return string
	 */
	public function identity_base() {
		return ( 'production' === $this->settings->get( 'environment' ) )
			? 'https://id.eta.gov.eg'
			: 'https://id.preprod.eta.gov.eg';
	}

	/**
	 * API base URL.
	 *
	 * @return string
	 */
	public function api_base() {
		return ( 'production' === $this->settings->get( 'environment' ) )
			? 'https://api.invoicing.eta.gov.eg'
			: 'https://api.preprod.invoicing.eta.gov.eg';
	}

	/**
	 * Access token, cached until it expires.
	 *
	 * @param bool $force Ignore the cache.
	 * @return string|WP_Error
	 */
	public function token( $force = false ) {
		$client_id     = (string) $this->settings->get( 'client_id' );
		$client_secret = (string) $this->settings->get( 'client_secret' );

		if ( '' === $client_id || '' === $client_secret ) {
			return new WP_Error( 'eta_ew_no_credentials', __( 'No ETA client ID and secret saved yet. Add them in the plugin settings.', 'fattora-e-invoice-for-woocommerce' ) );
		}

		$cache_key = 'eta_ew_token_' . md5( $this->settings->get( 'environment' ) . '|' . $client_id );
		if ( ! $force ) {
			$cached = get_transient( $cache_key );
			if ( is_string( $cached ) && '' !== $cached ) {
				return $cached;
			}
		}

		$response = wp_remote_post(
			$this->identity_base() . '/connect/token',
			array(
				'timeout' => 45,
				'headers' => array(
					'Authorization' => 'Basic ' . base64_encode( $client_id . ':' . $client_secret ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
					'Content-Type'  => 'application/x-www-form-urlencoded',
					'Accept'        => 'application/json',
				),
				'body'    => array( 'grant_type' => 'client_credentials' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'eta_ew_login_failed', $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || empty( $body['access_token'] ) ) {
			$message = isset( $body['error'] ) ? $body['error'] : wp_remote_retrieve_response_message( $response );
			if ( isset( $body['error_description'] ) ) {
				$message .= ': ' . $body['error_description'];
			}
			return new WP_Error(
				'eta_ew_login_rejected',
				sprintf(
					/* translators: 1: HTTP status, 2: error message. */
					__( 'ETA refused the login (HTTP %1$s): %2$s', 'fattora-e-invoice-for-woocommerce' ),
					$code,
					$message
				)
			);
		}

		$lifetime = isset( $body['expires_in'] ) ? (int) $body['expires_in'] : 3600;
		set_transient( $cache_key, $body['access_token'], max( 60, $lifetime - 120 ) );

		return $body['access_token'];
	}

	/**
	 * Submit one invoice document.
	 *
	 * @param array       $document  Document array.
	 * @param string|null $signature Base64 CAdES-BES signature.
	 * @return array|WP_Error
	 */
	public function submit_invoice( array $document, $signature = null ) {
		if ( null !== $signature && '' !== $signature ) {
			$document['signatures'] = array(
				array(
					'signatureType' => 'I',
					'value'         => $signature,
				),
			);
		}

		$payload = array( 'documents' => array( $document ) );
		return $this->request( 'POST', '/api/v1.0/documentsubmissions/', $payload );
	}

	/**
	 * Submit one receipt.
	 *
	 * @param array       $receipt   Receipt array.
	 * @param string|null $signature Base64 CAdES-BES signature.
	 * @return array|WP_Error
	 */
	public function submit_receipt( array $receipt, $signature = null ) {
		$payload = array( 'receipts' => array( $receipt ) );
		if ( null !== $signature && '' !== $signature ) {
			$payload['signatures'] = array(
				array(
					'signatureType' => 'I',
					'value'         => $signature,
				),
			);
		}
		return $this->request( 'POST', '/api/v1/receiptsubmissions', $payload );
	}

	/**
	 * Submission status for invoices.
	 *
	 * @param string $uuid Submission UUID.
	 * @return array|WP_Error
	 */
	public function get_submission( $uuid ) {
		return $this->request( 'GET', '/api/v1.0/documentsubmissions/' . rawurlencode( $uuid ) );
	}

	/**
	 * Submission status for receipts.
	 *
	 * @param string $uuid Submission UUID.
	 * @return array|WP_Error
	 */
	public function get_receipt_submission( $uuid ) {
		return $this->request( 'GET', '/api/v1/receiptsubmissions/' . rawurlencode( $uuid ) );
	}

	/**
	 * Perform a request.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path on the API host.
	 * @param array|null $body   JSON body.
	 * @return array|WP_Error
	 */
	private function request( $method, $path, $body = null ) {
		$token = $this->token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$args = array(
			'method'  => $method,
			'timeout' => 60,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Accept'        => 'application/json',
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = ETA_EW_Json::encode( $body );
		}

		$response = wp_remote_request( $this->api_base() . $path, $args );

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'eta_ew_http_error', $response->get_error_message() );
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$raw     = wp_remote_retrieve_body( $response );
		$decoded = json_decode( $raw, true );

		if ( 401 === $code ) {
			$this->token( true );
		}

		if ( $code >= 200 && $code < 300 ) {
			return array(
				'code' => $code,
				'body' => is_array( $decoded ) ? $decoded : array( 'raw' => $raw ),
			);
		}

		$message = '';
		if ( is_array( $decoded ) ) {
			if ( isset( $decoded['error']['message'] ) ) {
				$message = $decoded['error']['message'];
			} elseif ( isset( $decoded['message'] ) ) {
				$message = $decoded['message'];
			} elseif ( isset( $decoded['error'] ) && is_string( $decoded['error'] ) ) {
				$message = $decoded['error'];
			}
		}
		if ( '' === $message ) {
			$message = wp_remote_retrieve_response_message( $response );
		}

		$retryable = in_array( $code, array( 429, 503 ), true );

		return new WP_Error(
			$retryable ? 'eta_ew_rate_limited' : 'eta_ew_api_error',
			sprintf(
				/* translators: 1: HTTP status, 2: message. */
				__( 'ETA returned HTTP %1$s: %2$s', 'fattora-e-invoice-for-woocommerce' ),
				$code,
				$message
			),
			array(
				'status'   => $code,
				'response' => $raw,
				'retry'    => $retryable,
			)
		);
	}
}
