<?php
/**
 * Document generation, submission and the retry queue.
 *
 * @package ETA_EW
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates documents for orders and submits them, with retries.
 */
class ETA_EW_Queue {

	/**
	 * Cron hook name.
	 */
	const CRON_HOOK = 'eta_ew_process_queue';

	/**
	 * Settings.
	 *
	 * @var ETA_EW_Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->settings = new ETA_EW_Settings();
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) );
		add_action( self::CRON_HOOK, array( $this, 'process' ) );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_change' ), 20, 3 );
	}

	/**
	 * Add a five minute schedule.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public static function add_schedule( $schedules ) {
		if ( ! isset( $schedules['eta_ew_five_minutes'] ) ) {
			$schedules['eta_ew_five_minutes'] = array(
				'interval' => 300,
				'display'  => __( 'Every five minutes (ETA documents)', 'fattora-e-invoice-for-woocommerce' ),
			);
		}
		return $schedules;
	}

	/**
	 * Schedule the queue when the plugin is activated.
	 *
	 * @return void
	 */
	public static function activate() {
		// The custom schedule has to exist before it can be used: on activation
		// the plugin constructor has not run, so register the filter here first.
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) );

		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'eta_ew_five_minutes', self::CRON_HOOK );
		}
	}

	/**
	 * Clear the schedule when the plugin is deactivated.
	 *
	 * @return void
	 */
	public static function deactivate() {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * Generate a document for an order.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $doc_type invoice|receipt.
	 * @return int|WP_Error Row ID.
	 */
	public function generate( $order_id, $doc_type = 'invoice' ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return new WP_Error( 'eta_ew_no_order', __( 'That order could not be loaded.', 'fattora-e-invoice-for-woocommerce' ) );
		}

		$doc = ( 'receipt' === $doc_type )
			? ETA_EW_Document::build_receipt( $order, $this->settings )
			: ETA_EW_Document::build_invoice( $order, $this->settings );

		$errors = ETA_EW_Document::validate( $doc, $doc_type, $this->settings );
		if ( ! empty( $errors ) ) {
			return new WP_Error( 'eta_ew_invalid_document', implode( ' ', $errors ), array( 'errors' => $errors ) );
		}

		$json = ETA_EW_Json::encode( $doc );

		$row_id = ETA_EW_Log::insert(
			array(
				'order_id'    => $order->get_id(),
				'doc_type'    => $doc_type,
				'internal_id' => ( 'receipt' === $doc_type ) ? (string) $order->get_order_number() : ETA_EW_Document::internal_id( $order ),
				'uuid'        => ( 'receipt' === $doc_type ) ? $doc['header']['uuid'] : '',
				'status'      => 'draft',
				'environment' => $this->settings->get( 'environment' ),
				'payload'     => $json,
			)
		);

		if ( ! $row_id ) {
			return new WP_Error( 'eta_ew_db_error', __( 'The document could not be saved to the log.', 'fattora-e-invoice-for-woocommerce' ) );
		}

		if ( 'receipt' === $doc_type ) {
			ETA_EW_Document::store_receipt_uuid( $this->settings, $doc['header']['uuid'] );
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: document type, 2: log row id. */
				__( 'ETA %1$s document #%2$d generated as a draft.', 'fattora-e-invoice-for-woocommerce' ),
				$doc_type,
				$row_id
			)
		);

		return $row_id;
	}

	/**
	 * Submit a stored document.
	 *
	 * @param int $row_id Log row ID.
	 * @return array|WP_Error Submission result.
	 */
	public function submit( $row_id ) {
		$row = ETA_EW_Log::get( $row_id );
		if ( ! $row ) {
			return new WP_Error( 'eta_ew_no_row', __( 'That document is not in the log.', 'fattora-e-invoice-for-woocommerce' ) );
		}
		if ( ! in_array( $row['status'], array( 'draft', 'queued', 'failed' ), true ) ) {
			return new WP_Error( 'eta_ew_already_sent', __( 'This document was already submitted.', 'fattora-e-invoice-for-woocommerce' ) );
		}

		$doc = json_decode( $row['payload'], true );
		if ( ! is_array( $doc ) ) {
			return new WP_Error( 'eta_ew_broken_payload', __( 'The stored document could not be read.', 'fattora-e-invoice-for-woocommerce' ) );
		}

		$signature = null;
		if ( 'p12' === $this->settings->get( 'sign_mode' ) ) {
			$p12_bytes = base64_decode( $this->settings->get( 'p12_data_b64' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			if ( false === $p12_bytes || '' === $p12_bytes ) {
				$signature = new WP_Error( 'eta_ew_no_certificate', __( 'No signing certificate is saved. Upload one in the plugin settings.', 'fattora-e-invoice-for-woocommerce' ) );
			} else {
				$tmp_path = tempnam( sys_get_temp_dir(), 'eta-ew-' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_tempnam
				if ( false === $tmp_path || ! chmod( $tmp_path, 0600 ) || strlen( $p12_bytes ) !== file_put_contents( $tmp_path, $p12_bytes, LOCK_EX ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions
					if ( false !== $tmp_path && file_exists( $tmp_path ) ) {
						wp_delete_file( $tmp_path );
					}
					$signature = new WP_Error( 'eta_ew_temp_certificate', __( 'A private temporary certificate file could not be created on this server.', 'fattora-e-invoice-for-woocommerce' ) );
				} else {
					try {
						$signer = new ETA_EW_Signer( $tmp_path, $this->settings->get( 'p12_passphrase' ) );
						$text   = ( 'receipt' === $row['doc_type'] )
							? ETA_EW_Canonical::from_json( ETA_EW_Json::encode( array( 'receipts' => array( $doc ) ) ) )
							: ETA_EW_Canonical::from_json( $row['payload'] );
						$signature = $signer->sign( $text );
					} finally {
						wp_delete_file( $tmp_path );
					}
				}
			}
			if ( is_wp_error( $signature ) ) {
				ETA_EW_Log::update(
					$row_id,
					array(
						'status' => 'failed',
						'error'  => $signature->get_error_message(),
					)
				);
				return $signature;
			}
		}

		$client = new ETA_EW_Client( $this->settings );
		$result = ( 'receipt' === $row['doc_type'] )
			? $client->submit_receipt( $doc, $signature )
			: $client->submit_invoice( $doc, $signature );

		if ( is_wp_error( $result ) ) {
			$data     = $result->get_error_data();
			$attempts = (int) $row['attempts'] + 1;
			$retry    = ! empty( $data['retry'] ) && $attempts < (int) $this->settings->get( 'queue_retries', 3 );
			ETA_EW_Log::update(
				$row_id,
				array(
					'status'   => $retry ? 'queued' : 'failed',
					'error'    => $result->get_error_message(),
					'response' => isset( $data['response'] ) ? $data['response'] : '',
					'attempts' => $attempts,
				)
			);
			return $result;
		}

		$body          = $result['body'];
		$submission_id = isset( $body['submissionUUID'] ) ? (string) $body['submissionUUID'] : '';
		$accepted      = isset( $body['acceptedDocuments'][0] ) ? $body['acceptedDocuments'][0] : array();
		$rejected      = isset( $body['rejectedDocuments'][0] ) ? $body['rejectedDocuments'][0] : array();

		$status = 'submitted';
		$error  = '';
		if ( ! empty( $rejected ) ) {
			$status = 'rejected';
			$error  = isset( $rejected['error']['message'] ) ? $rejected['error']['message'] : __( 'ETA rejected the document.', 'fattora-e-invoice-for-woocommerce' );
		}

		ETA_EW_Log::update(
			$row_id,
			array(
				'status'          => $status,
				'submission_uuid' => $submission_id,
				'uuid'            => isset( $accepted['uuid'] ) ? (string) $accepted['uuid'] : $row['uuid'],
				'long_id'         => isset( $accepted['longId'] ) ? (string) $accepted['longId'] : '',
				'response'        => ETA_EW_Json::encode( $body ),
				'error'           => $error,
				'attempts'        => (int) $row['attempts'] + 1,
			)
		);

		$order = wc_get_order( (int) $row['order_id'] );
		if ( $order ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: document type, 2: status, 3: submission id. */
					__( 'ETA %1$s %2$s. Submission %3$s.', 'fattora-e-invoice-for-woocommerce' ),
					$row['doc_type'],
					$status,
					$submission_id
				)
			);
		}

		return array(
			'status'   => $status,
			'body'     => $body,
			'rejected' => $rejected,
		);
	}

	/**
	 * Ask ETA for the final state of a submission.
	 *
	 * @param int $row_id Log row ID.
	 * @return array|WP_Error
	 */
	public function refresh( $row_id ) {
		$row = ETA_EW_Log::get( $row_id );
		if ( ! $row || '' === $row['submission_uuid'] ) {
			return new WP_Error( 'eta_ew_no_submission', __( 'This document has no submission to check yet.', 'fattora-e-invoice-for-woocommerce' ) );
		}

		$client = new ETA_EW_Client( $this->settings );
		$result = ( 'receipt' === $row['doc_type'] )
			? $client->get_receipt_submission( $row['submission_uuid'] )
			: $client->get_submission( $row['submission_uuid'] );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$body   = $result['body'];
		$status = isset( $body['status'] ) ? strtolower( (string) $body['status'] ) : '';
		$map    = array(
			'valid'      => 'valid',
			'invalid'    => 'invalid',
			'canceled'   => 'canceled',
			'cancelled'  => 'canceled',
			'submitted'  => 'submitted',
			'processing' => 'submitted',
		);
		$new_status = isset( $map[ $status ] ) ? $map[ $status ] : $row['status'];

		ETA_EW_Log::update(
			$row_id,
			array(
				'status'   => $new_status,
				'response' => ETA_EW_Json::encode( $body ),
			)
		);

		return array(
			'status' => $new_status,
			'body'   => $body,
		);
	}

	/**
	 * Submit anything left in the queue.
	 *
	 * @return void
	 */
	public function process() {
		if ( ! $this->settings->is_configured() ) {
			return;
		}
		foreach ( ETA_EW_Log::queued( 10 ) as $row ) {
			$this->submit( (int) $row['id'] );
		}
	}

	/**
	 * Queue a document automatically when an order reaches the chosen status.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $from     Previous status.
	 * @param string $to       New status.
	 * @return void
	 */
	public function on_status_change( $order_id, $from, $to ) {
		if ( 'yes' !== $this->settings->get( 'auto_submit' ) ) {
			return;
		}
		if ( $to !== $this->settings->get( 'auto_status' ) ) {
			return;
		}
		if ( ! $this->settings->is_configured() ) {
			return;
		}

		$existing = ETA_EW_Log::for_order( $order_id, 'invoice' );
		if ( $existing ) {
			return;
		}

		$row_id = $this->generate( $order_id, 'invoice' );
		if ( is_wp_error( $row_id ) ) {
			$order = wc_get_order( $order_id );
			if ( $order ) {
				$order->add_order_note(
					sprintf(
						/* translators: %s: error message. */
						__( 'ETA e-invoice was not created: %s', 'fattora-e-invoice-for-woocommerce' ),
						$row_id->get_error_message()
					)
				);
			}
			return;
		}

		ETA_EW_Log::update( $row_id, array( 'status' => 'queued' ) );
		$this->submit( $row_id );
	}
}
