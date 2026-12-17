<?php
/**
 * Admin screens: settings, document log, order panel, product fields.
 *
 * @package ETA_EW
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI and form handlers.
 */
class ETA_EW_Admin {

	/**
	 * Settings.
	 *
	 * @var ETA_EW_Settings
	 */
	private $settings;

	/**
	 * Queue service.
	 *
	 * @var ETA_EW_Queue
	 */
	private $queue;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->settings = new ETA_EW_Settings();
		$this->queue    = new ETA_EW_Queue();

		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );

		add_action( 'admin_post_eta_ew_test', array( $this, 'handle_test' ) );
		add_action( 'admin_post_eta_ew_upload_cert', array( $this, 'handle_certificate_upload' ) );
		add_action( 'admin_post_eta_ew_order_action', array( $this, 'handle_order_action' ) );
		add_action( 'admin_post_eta_ew_log_action', array( $this, 'handle_log_action' ) );

		add_action( 'add_meta_boxes', array( $this, 'order_metabox' ) );

		add_action( 'woocommerce_product_options_general_product_data', array( $this, 'product_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( $this, 'save_product_fields' ) );

		add_filter( 'woocommerce_checkout_fields', array( $this, 'checkout_fields' ) );
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_checkout_fields' ), 10, 2 );
	}

	/**
	 * Register menus.
	 *
	 * @return void
	 */
	public function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'ETA e-Invoice', 'fattora-e-invoice-for-woocommerce' ),
			__( 'ETA e-Invoice', 'fattora-e-invoice-for-woocommerce' ),
			'manage_woocommerce',
			'eta-ew-settings',
			array( $this, 'render_settings' )
		);
		add_submenu_page(
			'woocommerce',
			__( 'ETA documents', 'fattora-e-invoice-for-woocommerce' ),
			__( 'ETA documents', 'fattora-e-invoice-for-woocommerce' ),
			'manage_woocommerce',
			'eta-ew-documents',
			array( $this, 'render_log' )
		);
	}

	/**
	 * Load the small admin stylesheet on our screens only.
	 *
	 * @param string $hook Current screen hook.
	 * @return void
	 */
	public function assets( $hook ) {
		if ( false === strpos( $hook, 'eta-ew' ) && 'post.php' !== $hook && 'woocommerce_page_wc-orders' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'eta-ew-admin', ETA_EW_URL . 'assets/admin.css', array(), ETA_EW_VERSION );
	}

	/**
	 * Register the settings group.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			'eta_ew_settings_group',
			ETA_EW_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'ETA_EW_Settings', 'sanitize' ),
				'default'           => ETA_EW_Settings::defaults(),
			)
		);
	}

	/**
	 * Store an uploaded PKCS#12 certificate in the settings option.
	 *
	 * @return void
	 */
	public function handle_certificate_upload() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'fattora-e-invoice-for-woocommerce' ) );
		}
		check_admin_referer( 'eta_ew_upload_cert' );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- Temporary uploaded file is validated with is_uploaded_file() below.
		if ( empty( $_FILES['eta_ew_p12']['tmp_name'] ) || ! is_uploaded_file( $_FILES['eta_ew_p12']['tmp_name'] ) ) {
			wp_safe_redirect( add_query_arg( 'eta_ew_notice', 'failed', $this->settings_url() ) );
			exit;
		}

		$name = isset( $_FILES['eta_ew_p12']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['eta_ew_p12']['name'] ) ) : '';
		if ( ! preg_match( '/\.(p12|pfx)$/i', $name ) ) {
			wp_die( esc_html__( 'Upload a .p12 or .pfx certificate file.', 'fattora-e-invoice-for-woocommerce' ) );
		}

		// Read the temporary upload directly; never copy certificate bytes to a web-served location.
		$p12_bytes = file_get_contents( $_FILES['eta_ew_p12']['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === $p12_bytes || '' === $p12_bytes ) {
			wp_die( esc_html__( 'The certificate could not be read. Please try again.', 'fattora-e-invoice-for-woocommerce' ) );
		}

		$stored               = get_option( ETA_EW_Settings::OPTION, array() );
		$stored               = is_array( $stored ) ? $stored : array();
		$stored['p12_data_b64'] = base64_encode( $p12_bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		unset( $stored['p12_path'] );
		update_option( ETA_EW_Settings::OPTION, $stored, false );

		$confirmed = get_option( ETA_EW_Settings::OPTION, array() );
		if ( ! is_array( $confirmed ) || ! isset( $confirmed['p12_data_b64'] ) || $confirmed['p12_data_b64'] !== $stored['p12_data_b64'] ) {
			wp_die( esc_html__( 'The certificate could not be saved. Check the database and try again.', 'fattora-e-invoice-for-woocommerce' ) );
		}

		ETA_EW_Certificate::remove_legacy_upload_directory();
		wp_safe_redirect( add_query_arg( 'eta_ew_notice', 'cert_uploaded', $this->settings_url() ) );
		exit;
	}

	/**
	 * Settings page URL.
	 *
	 * @return string
	 */
	private function settings_url() {
		return admin_url( 'admin.php?page=eta-ew-settings' );
	}

	/**
	 * Log page URL.
	 *
	 * @return string
	 */
	private function log_url() {
		return admin_url( 'admin.php?page=eta-ew-documents' );
	}

	/**
	 * Render the settings screen.
	 *
	 * @return void
	 */
	public function render_settings() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$settings = $this->settings->all();
		$tab      = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
		$tabs     = array(
			'connection' => __( 'Connection', 'fattora-e-invoice-for-woocommerce' ),
			'seller'     => __( 'Seller details', 'fattora-e-invoice-for-woocommerce' ),
			'documents'  => __( 'Documents', 'fattora-e-invoice-for-woocommerce' ),
			'signing'    => __( 'Signing', 'fattora-e-invoice-for-woocommerce' ),
		);
		?>
		<div class="wrap eta-ew-wrap">
			<h1><?php esc_html_e( 'ETA e-Invoice & e-Receipt', 'fattora-e-invoice-for-woocommerce' ); ?></h1>
			<?php $this->render_notice(); ?>
			<nav class="nav-tab-wrapper">
				<?php foreach ( $tabs as $slug => $label ) : ?>
					<a class="nav-tab <?php echo ( $tab === $slug ) ? 'nav-tab-active' : ''; ?>"
						href="<?php echo esc_url( add_query_arg( array( 'page' => 'eta-ew-settings', 'tab' => $slug ), admin_url( 'admin.php' ) ) ); ?>">
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>
			<form method="post" action="options.php" enctype="multipart/form-data">
				<?php settings_fields( 'eta_ew_settings_group' ); ?>
				<input type="hidden" name="<?php echo esc_attr( ETA_EW_Settings::OPTION ); ?>[tab]" value="<?php echo esc_attr( $tab ); ?>" />
				<table class="form-table" role="presentation">
					<?php
					if ( 'connection' === $tab ) {
						$this->fields_connection( $settings );
					} elseif ( 'seller' === $tab ) {
						$this->fields_seller( $settings );
					} elseif ( 'documents' === $tab ) {
						$this->fields_documents( $settings );
					} else {
						$this->fields_signing( $settings );
					}
					?>
				</table>
				<?php submit_button(); ?>
			</form>
			<?php if ( 'signing' === $tab ) : ?>
				<h2><?php esc_html_e( 'Upload a certificate', 'fattora-e-invoice-for-woocommerce' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
					<?php wp_nonce_field( 'eta_ew_upload_cert' ); ?>
					<input type="hidden" name="action" value="eta_ew_upload_cert" />
					<input type="file" name="eta_ew_p12" accept=".p12,.pfx" required />
					<?php submit_button( __( 'Upload certificate', 'fattora-e-invoice-for-woocommerce' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
			<?php if ( 'connection' === $tab ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'eta_ew_test' ); ?>
					<input type="hidden" name="action" value="eta_ew_test" />
					<p class="description">
						<?php esc_html_e( 'Saves nothing. Asks ETA for an access token with the saved client ID and secret, which is the same call the plugin makes before submitting a document.', 'fattora-e-invoice-for-woocommerce' ); ?>
					</p>
					<?php submit_button( __( 'Test the connection', 'fattora-e-invoice-for-woocommerce' ), 'secondary', 'submit', false ); ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Connection tab fields.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function fields_connection( $settings ) {
		$name = ETA_EW_Settings::OPTION;
		?>
		<tr>
			<th scope="row"><label for="eta_ew_environment"><?php esc_html_e( 'Environment', 'fattora-e-invoice-for-woocommerce' ); ?></label></th>
			<td>
				<select id="eta_ew_environment" name="<?php echo esc_attr( $name ); ?>[environment]">
					<option value="preprod" <?php selected( $settings['environment'], 'preprod' ); ?>><?php esc_html_e( 'Pre-production (testing)', 'fattora-e-invoice-for-woocommerce' ); ?></option>
					<option value="production" <?php selected( $settings['environment'], 'production' ); ?>><?php esc_html_e( 'Production (real invoices)', 'fattora-e-invoice-for-woocommerce' ); ?></option>
				</select>
				<p class="description"><?php esc_html_e( 'Pre-production uses the ETA test environment. Documents submitted there are not real invoices.', 'fattora-e-invoice-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="eta_ew_client_id"><?php esc_html_e( 'Client ID', 'fattora-e-invoice-for-woocommerce' ); ?></label></th>
			<td><input type="text" class="regular-text" id="eta_ew_client_id" name="<?php echo esc_attr( $name ); ?>[client_id]" value="<?php echo esc_attr( $settings['client_id'] ); ?>" autocomplete="off" /></td>
		</tr>
		<tr>
			<th scope="row"><label for="eta_ew_client_secret"><?php esc_html_e( 'Client secret', 'fattora-e-invoice-for-woocommerce' ); ?></label></th>
			<td>
				<input type="password" class="regular-text" id="eta_ew_client_secret" name="<?php echo esc_attr( $name ); ?>[client_secret]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $settings['client_secret'] ? __( 'Saved - leave empty to keep it', 'fattora-e-invoice-for-woocommerce' ) : '' ); ?>" />
				<p class="description"><?php esc_html_e( 'Both values come from the ETA portal: log in, open the ERP/system integration page, and create a client. Stored encrypted.', 'fattora-e-invoice-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Seller tab fields.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function fields_seller( $settings ) {
		$name  = ETA_EW_Settings::OPTION;
		$texts = array(
			'rin'             => __( 'Tax registration number (RIN)', 'fattora-e-invoice-for-woocommerce' ),
			'company_name'    => __( 'Registered business name', 'fattora-e-invoice-for-woocommerce' ),
			'branch_id'       => __( 'Branch ID', 'fattora-e-invoice-for-woocommerce' ),
			'activity_code'   => __( 'Activity code', 'fattora-e-invoice-for-woocommerce' ),
			'governate'       => __( 'Governorate', 'fattora-e-invoice-for-woocommerce' ),
			'region_city'     => __( 'City / region', 'fattora-e-invoice-for-woocommerce' ),
			'street'          => __( 'Street', 'fattora-e-invoice-for-woocommerce' ),
			'building_number' => __( 'Building number', 'fattora-e-invoice-for-woocommerce' ),
			'postal_code'     => __( 'Postal code', 'fattora-e-invoice-for-woocommerce' ),
			'floor'           => __( 'Floor', 'fattora-e-invoice-for-woocommerce' ),
			'room'            => __( 'Room', 'fattora-e-invoice-for-woocommerce' ),
			'landmark'        => __( 'Landmark', 'fattora-e-invoice-for-woocommerce' ),
			'extra_address'   => __( 'Additional information', 'fattora-e-invoice-for-woocommerce' ),
		);
		foreach ( $texts as $key => $label ) {
			?>
			<tr>
				<th scope="row"><label for="eta_ew_<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
				<td><input type="text" class="regular-text" id="eta_ew_<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $name ); ?>[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $settings[ $key ] ); ?>" /></td>
			</tr>
			<?php
		}
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Country', 'fattora-e-invoice-for-woocommerce' ); ?></th>
			<td><input type="text" class="small-text" name="<?php echo esc_attr( $name ); ?>[country]" value="<?php echo esc_attr( $settings['country'] ); ?>" maxlength="2" /></td>
		</tr>
		<?php
	}

	/**
	 * Documents tab fields.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function fields_documents( $settings ) {
		$name = ETA_EW_Settings::OPTION;
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Invoice document version', 'fattora-e-invoice-for-woocommerce' ); ?></th>
			<td>
				<select name="<?php echo esc_attr( $name ); ?>[invoice_version]">
					<option value="0.9" <?php selected( $settings['invoice_version'], '0.9' ); ?>>0.9</option>
					<option value="1.0" <?php selected( $settings['invoice_version'], '1.0' ); ?>>1.0</option>
				</select>
				<p class="description"><?php esc_html_e( 'ETA treats 0.9 as the same structure as 1.0 with signature checking switched off. Use 1.0 once you upload a certificate.', 'fattora-e-invoice-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Item code type', 'fattora-e-invoice-for-woocommerce' ); ?></th>
			<td>
				<select name="<?php echo esc_attr( $name ); ?>[item_type]">
					<?php foreach ( array( 'EGS', 'GS1', 'GPC' ) as $type ) : ?>
						<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $settings['item_type'], $type ); ?>><?php echo esc_html( $type ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php esc_html_e( 'EGS is the Egyptian goods and services code published by ETA. GS1 is a barcode. The code itself is set per product.', 'fattora-e-invoice-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Default unit type', 'fattora-e-invoice-for-woocommerce' ); ?></th>
			<td>
				<select name="<?php echo esc_attr( $name ); ?>[unit_type]">
					<?php foreach ( array( 'EA', 'KGM', 'LTR', 'MTR', 'HUR' ) as $unit ) : ?>
						<option value="<?php echo esc_attr( $unit ); ?>" <?php selected( $settings['unit_type'], $unit ); ?>><?php echo esc_html( $unit ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Tax type', 'fattora-e-invoice-for-woocommerce' ); ?></th>
			<td>
				<select name="<?php echo esc_attr( $name ); ?>[tax_type]">
					<?php for ( $i = 1; $i <= 20; $i++ ) : $code = 'T' . $i; ?>
						<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $settings['tax_type'], $code ); ?>><?php echo esc_html( $code ); ?></option>
					<?php endfor; ?>
				</select>
				<select name="<?php echo esc_attr( $name ); ?>[tax_subtype]">
					<?php foreach ( array( 'V001', 'V002', 'V003', 'V004', 'V005', 'V006', 'V007', 'V008', 'V009', 'V010', 'Tbl01', 'Tbl02', 'W001', 'W002', 'W003', 'W004', 'W005', 'W006', 'W007', 'W008', 'W009', 'W010' ) as $sub ) : ?>
						<option value="<?php echo esc_attr( $sub ); ?>" <?php selected( $settings['tax_subtype'], $sub ); ?>><?php echo esc_html( $sub ); ?></option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php esc_html_e( 'T1 with V009 is general VAT at 14%. V003 is exempt, V004 is outside the scope of VAT.', 'fattora-e-invoice-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Receipt type', 'fattora-e-invoice-for-woocommerce' ); ?></th>
			<td>
				<select name="<?php echo esc_attr( $name ); ?>[receipt_type]">
					<?php
					$receipt_types = array(
						'SR' => __( 'Retail receipt', 'fattora-e-invoice-for-woocommerce' ),
						'GR' => __( 'General services receipt', 'fattora-e-invoice-for-woocommerce' ),
						'CR' => __( 'Coffee and restaurant receipt', 'fattora-e-invoice-for-woocommerce' ),
						'TR' => __( 'Transportation receipt', 'fattora-e-invoice-for-woocommerce' ),
					);
					foreach ( $receipt_types as $code => $label ) :
						?>
						<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $settings['receipt_type'], $code ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'POS device serial number', 'fattora-e-invoice-for-woocommerce' ); ?></th>
			<td>
				<input type="text" class="regular-text" name="<?php echo esc_attr( $name ); ?>[device_serial]" value="<?php echo esc_attr( $settings['device_serial'] ); ?>" />
				<p class="description"><?php esc_html_e( 'Needed for e-receipts only. Register the device on pos.eta.gov.eg first; ETA rejects receipts from a device it does not know.', 'fattora-e-invoice-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Submit automatically', 'fattora-e-invoice-for-woocommerce' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[auto_submit]" value="yes" <?php checked( $settings['auto_submit'], 'yes' ); ?> />
					<?php esc_html_e( 'Create and submit an e-invoice when an order reaches this status:', 'fattora-e-invoice-for-woocommerce' ); ?>
				</label>
				<select name="<?php echo esc_attr( $name ); ?>[auto_status]">
					<?php foreach ( array( 'processing', 'completed', 'on-hold' ) as $status ) : ?>
						<option value="<?php echo esc_attr( $status ); ?>" <?php selected( $settings['auto_status'], $status ); ?>><?php echo esc_html( wc_get_order_status_name( $status ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
		</tr>
		<?php
	}

	/**
	 * Signing tab fields.
	 *
	 * @param array $settings Settings.
	 * @return void
	 */
	private function fields_signing( $settings ) {
		$name = ETA_EW_Settings::OPTION;
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Signing mode', 'fattora-e-invoice-for-woocommerce' ); ?></th>
			<td>
				<select name="<?php echo esc_attr( $name ); ?>[sign_mode]">
					<option value="none" <?php selected( $settings['sign_mode'], 'none' ); ?>><?php esc_html_e( 'Do not sign (version 0.9 only)', 'fattora-e-invoice-for-woocommerce' ); ?></option>
					<option value="p12" <?php selected( $settings['sign_mode'], 'p12' ); ?>><?php esc_html_e( 'Sign with an uploaded certificate', 'fattora-e-invoice-for-woocommerce' ); ?></option>
				</select>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Certificate file', 'fattora-e-invoice-for-woocommerce' ); ?></th>
			<td>
				<?php if ( ! empty( $settings['p12_data_b64'] ) ) : ?>
					<p><?php esc_html_e( 'A certificate is saved.', 'fattora-e-invoice-for-woocommerce' ); ?></p>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'A PKCS#12 (.p12/.pfx) file exported from the taxpayer certificate. Certificates kept on a USB token cannot be used here because the private key cannot leave the token.', 'fattora-e-invoice-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Certificate passphrase', 'fattora-e-invoice-for-woocommerce' ); ?></th>
			<td>
				<input type="password" class="regular-text" name="<?php echo esc_attr( $name ); ?>[p12_passphrase]" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( '' !== $settings['p12_passphrase'] ? __( 'Saved - leave empty to keep it', 'fattora-e-invoice-for-woocommerce' ) : '' ); ?>" />
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'On uninstall', 'fattora-e-invoice-for-woocommerce' ); ?></th>
			<td>
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[delete_on_uninstall]" value="yes" <?php checked( $settings['delete_on_uninstall'], 'yes' ); ?> />
					<?php esc_html_e( 'Delete the document log and settings when the plugin is deleted. Orders and products are never touched.', 'fattora-e-invoice-for-woocommerce' ); ?>
				</label>
			</td>
		</tr>
		<?php
	}

	/**
	 * Notice after an action.
	 *
	 * @return void
	 */
	private function render_notice() {
		if ( ! isset( $_GET['eta_ew_notice'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice key.
			return;
		}
		$notice  = sanitize_key( wp_unslash( $_GET['eta_ew_notice'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice key.
		$message = isset( $_GET['eta_ew_message'] ) ? sanitize_text_field( rawurldecode( wp_unslash( $_GET['eta_ew_message'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only, sanitized on this line.
		$map     = array(
			'cert_uploaded' => array( 'success', __( 'Certificate uploaded.', 'fattora-e-invoice-for-woocommerce' ) ),
			'test_ok'       => array( 'success', __( 'ETA accepted the credentials and returned an access token.', 'fattora-e-invoice-for-woocommerce' ) ),
			'test_fail'     => array( 'error', __( 'ETA rejected the connection test.', 'fattora-e-invoice-for-woocommerce' ) ),
			'done'          => array( 'success', __( 'Done.', 'fattora-e-invoice-for-woocommerce' ) ),
			'failed'        => array( 'error', __( 'The action failed.', 'fattora-e-invoice-for-woocommerce' ) ),
		);
		if ( ! isset( $map[ $notice ] ) ) {
			return;
		}
		$class = $map[ $notice ][0];
		$text  = $map[ $notice ][1];
		if ( '' !== $message ) {
			$text .= ' ' . $message;
		}
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $class ), esc_html( $text ) );
	}

	/**
	 * Connection test handler.
	 *
	 * @return void
	 */
	public function handle_test() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'fattora-e-invoice-for-woocommerce' ) );
		}
		check_admin_referer( 'eta_ew_test' );

		$client = new ETA_EW_Client( $this->settings );
		$token  = $client->token( true );

		if ( is_wp_error( $token ) ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'eta_ew_notice'  => 'test_fail',
						'eta_ew_message' => rawurlencode( $token->get_error_message() ),
					),
					$this->settings_url()
				)
			);
			exit;
		}

		wp_safe_redirect( add_query_arg( 'eta_ew_notice', 'test_ok', $this->settings_url() ) );
		exit;
	}

	/**
	 * Render the document log.
	 *
	 * @return void
	 */
	public function render_log() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$status   = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only log filter.
		$page     = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination.
		$result   = ETA_EW_Log::query(
			array(
				'status'   => $status,
				'page'     => $page,
				'per_page' => 20,
			)
		);
		$statuses = array( '', 'draft', 'queued', 'submitted', 'valid', 'invalid', 'rejected', 'failed' );
		$view_id  = isset( $_GET['document'] ) ? absint( $_GET['document'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only document view.
		?>
		<div class="wrap eta-ew-wrap">
			<h1><?php esc_html_e( 'ETA documents', 'fattora-e-invoice-for-woocommerce' ); ?></h1>
			<?php $this->render_notice(); ?>
			<ul class="subsubsub">
				<?php foreach ( $statuses as $item ) : ?>
					<li>
						<a class="<?php echo ( $status === $item ) ? 'current' : ''; ?>"
							href="<?php echo esc_url( add_query_arg( array( 'page' => 'eta-ew-documents', 'status' => $item ), admin_url( 'admin.php' ) ) ); ?>">
							<?php echo esc_html( '' === $item ? __( 'All', 'fattora-e-invoice-for-woocommerce' ) : $item ); ?>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
			<table class="widefat striped eta-ew-table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'ID', 'fattora-e-invoice-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Order', 'fattora-e-invoice-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Type', 'fattora-e-invoice-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Status', 'fattora-e-invoice-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'ETA document ID', 'fattora-e-invoice-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Created', 'fattora-e-invoice-for-woocommerce' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'fattora-e-invoice-for-woocommerce' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $result['rows'] ) ) : ?>
					<tr><td colspan="7"><?php esc_html_e( 'No documents yet. Open an order and press "Generate e-invoice".', 'fattora-e-invoice-for-woocommerce' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $result['rows'] as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row['id'] ); ?></td>
							<td>
								<?php
								$order = wc_get_order( (int) $row['order_id'] );
								if ( $order ) {
									printf(
										'<a href="%s">#%s</a>',
										esc_url( $order->get_edit_order_url() ),
										esc_html( $order->get_order_number() )
									);
								}
								?>
							</td>
							<td><?php echo esc_html( $row['doc_type'] ); ?></td>
							<td><span class="eta-ew-status eta-ew-status--<?php echo esc_attr( $row['status'] ); ?>"><?php echo esc_html( $row['status'] ); ?></span></td>
							<td><code><?php echo esc_html( '' !== $row['uuid'] ? $row['uuid'] : '—' ); ?></code></td>
							<td><?php echo esc_html( $row['created_at'] ); ?></td>
							<td>
								<a href="<?php echo esc_url( add_query_arg( array( 'page' => 'eta-ew-documents', 'document' => (int) $row['id'] ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'View', 'fattora-e-invoice-for-woocommerce' ); ?></a>
								<?php if ( in_array( $row['status'], array( 'draft', 'queued', 'failed' ), true ) ) : ?>
									|
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="eta-ew-inline">
										<?php wp_nonce_field( 'eta_ew_log_action' ); ?>
										<input type="hidden" name="action" value="eta_ew_log_action" />
										<input type="hidden" name="operation" value="submit" />
										<input type="hidden" name="document" value="<?php echo esc_attr( $row['id'] ); ?>" />
										<button type="submit" class="button button-small"><?php esc_html_e( 'Submit', 'fattora-e-invoice-for-woocommerce' ); ?></button>
									</form>
								<?php endif; ?>
								<?php if ( '' !== $row['submission_uuid'] ) : ?>
									|
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="eta-ew-inline">
										<?php wp_nonce_field( 'eta_ew_log_action' ); ?>
										<input type="hidden" name="action" value="eta_ew_log_action" />
										<input type="hidden" name="operation" value="refresh" />
										<input type="hidden" name="document" value="<?php echo esc_attr( $row['id'] ); ?>" />
										<button type="submit" class="button button-small"><?php esc_html_e( 'Check status', 'fattora-e-invoice-for-woocommerce' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>
			<?php if ( $view_id ) : ?>
				<?php $this->render_document_detail( $view_id ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Detail panel for one document.
	 *
	 * @param int $id Row ID.
	 * @return void
	 */
	private function render_document_detail( $id ) {
		$row = ETA_EW_Log::get( $id );
		if ( ! $row ) {
			return;
		}
		?>
		<h2><?php esc_html_e( 'Document detail', 'fattora-e-invoice-for-woocommerce' ); ?></h2>
		<?php if ( ! empty( $row['error'] ) ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $row['error'] ); ?></p></div>
		<?php endif; ?>
		<textarea class="large-text code" rows="18" readonly><?php echo esc_textarea( $row['payload'] ); ?></textarea>
		<?php if ( ! empty( $row['response'] ) ) : ?>
			<h3><?php esc_html_e( 'ETA response', 'fattora-e-invoice-for-woocommerce' ); ?></h3>
			<textarea class="large-text code" rows="10" readonly><?php echo esc_textarea( $row['response'] ); ?></textarea>
		<?php endif; ?>
		<?php
	}

	/**
	 * Log action handler.
	 *
	 * @return void
	 */
	public function handle_log_action() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'fattora-e-invoice-for-woocommerce' ) );
		}
		check_admin_referer( 'eta_ew_log_action' );

		$operation = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
		$document  = isset( $_POST['document'] ) ? absint( $_POST['document'] ) : 0;

		if ( 'refresh' === $operation ) {
			$result = $this->queue->refresh( $document );
		} else {
			$result = $this->queue->submit( $document );
		}

		$notice  = is_wp_error( $result ) ? 'failed' : 'done';
		$message = is_wp_error( $result ) ? $result->get_error_message() : '';

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'           => 'eta-ew-documents',
					'eta_ew_notice'  => $notice,
					'eta_ew_message' => rawurlencode( $message ),
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Add the order panel.
	 *
	 * @return void
	 */
	public function order_metabox() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box(
			'eta_ew_order_panel',
			__( 'ETA e-invoice', 'fattora-e-invoice-for-woocommerce' ),
			array( $this, 'render_order_metabox' ),
			$screen,
			'side',
			'high'
		);
	}

	/**
	 * Order panel contents.
	 *
	 * @param WP_Post|WC_Order $post_or_order Post or order.
	 * @return void
	 */
	public function render_order_metabox( $post_or_order ) {
		$order = ( $post_or_order instanceof WC_Order ) ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}

		$invoice = ETA_EW_Log::for_order( $order->get_id(), 'invoice' );
		$receipt = ETA_EW_Log::for_order( $order->get_id(), 'receipt' );

		foreach ( array( 'invoice' => $invoice, 'receipt' => $receipt ) as $type => $row ) {
			echo '<p><strong>' . esc_html( ucfirst( $type ) ) . ':</strong> ';
			if ( $row ) {
				printf(
					'<span class="eta-ew-status eta-ew-status--%s">%s</span> <a href="%s">#%d</a>',
					esc_attr( $row['status'] ),
					esc_html( $row['status'] ),
					esc_url( add_query_arg( array( 'page' => 'eta-ew-documents', 'document' => (int) $row['id'] ), admin_url( 'admin.php' ) ) ),
					(int) $row['id']
				);
			} else {
				echo '<em>' . esc_html__( 'not created', 'fattora-e-invoice-for-woocommerce' ) . '</em>';
			}
			echo '</p>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'eta_ew_order_action' ); ?>
			<input type="hidden" name="action" value="eta_ew_order_action" />
			<input type="hidden" name="order_id" value="<?php echo esc_attr( $order->get_id() ); ?>" />
			<p>
				<button type="submit" class="button" name="operation" value="generate_invoice"><?php esc_html_e( 'Generate e-invoice', 'fattora-e-invoice-for-woocommerce' ); ?></button>
				<button type="submit" class="button" name="operation" value="generate_receipt"><?php esc_html_e( 'Generate e-receipt', 'fattora-e-invoice-for-woocommerce' ); ?></button>
			</p>
			<p>
				<button type="submit" class="button button-primary" name="operation" value="submit_invoice"><?php esc_html_e( 'Submit invoice to ETA', 'fattora-e-invoice-for-woocommerce' ); ?></button>
			</p>
		</form>
		<?php
	}

	/**
	 * Order panel actions.
	 *
	 * @return void
	 */
	public function handle_order_action() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'fattora-e-invoice-for-woocommerce' ) );
		}
		check_admin_referer( 'eta_ew_order_action' );

		$order_id  = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$operation = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
		$result    = null;

		if ( 'generate_invoice' === $operation ) {
			$result = $this->queue->generate( $order_id, 'invoice' );
		} elseif ( 'generate_receipt' === $operation ) {
			$result = $this->queue->generate( $order_id, 'receipt' );
		} elseif ( 'submit_invoice' === $operation ) {
			$row = ETA_EW_Log::for_order( $order_id, 'invoice' );
			if ( ! $row ) {
				$created = $this->queue->generate( $order_id, 'invoice' );
				$row     = is_wp_error( $created ) ? null : ETA_EW_Log::get( $created );
			}
			$result = $row ? $this->queue->submit( (int) $row['id'] ) : new WP_Error( 'eta_ew_missing', __( 'No invoice to submit.', 'fattora-e-invoice-for-woocommerce' ) );
		}

		$notice  = ( is_wp_error( $result ) ) ? 'failed' : 'done';
		$message = is_wp_error( $result ) ? $result->get_error_message() : '';

		wp_safe_redirect(
			add_query_arg(
				array(
					'eta_ew_notice'  => $notice,
					'eta_ew_message' => rawurlencode( $message ),
				),
				$order_id ? get_edit_post_link( $order_id, 'url' ) : $this->log_url()
			)
		);
		exit;
	}

	/**
	 * ETA fields on the product edit screen.
	 *
	 * @return void
	 */
	public function product_fields() {
		echo '<div class="options_group">';
		woocommerce_wp_text_input(
			array(
				'id'          => '_eta_ew_item_code',
				'label'       => __( 'ETA item code', 'fattora-e-invoice-for-woocommerce' ),
				'description' => __( 'EGS or GS1 code published by the Egyptian Tax Authority. Falls back to the SKU.', 'fattora-e-invoice-for-woocommerce' ),
				'desc_tip'    => true,
			)
		);
		woocommerce_wp_select(
			array(
				'id'      => '_eta_ew_unit_type',
				'label'   => __( 'ETA unit type', 'fattora-e-invoice-for-woocommerce' ),
				'options' => array(
					''    => __( 'Use the store default', 'fattora-e-invoice-for-woocommerce' ),
					'EA'  => 'EA',
					'KGM' => 'KGM',
					'LTR' => 'LTR',
					'MTR' => 'MTR',
					'HUR' => 'HUR',
				),
			)
		);
		echo '</div>';
	}

	/**
	 * Save the product fields.
	 *
	 * @param WC_Product $product Product.
	 * @return void
	 */
	public function save_product_fields( $product ) {
		$code = isset( $_POST['_eta_ew_item_code'] ) ? sanitize_text_field( wp_unslash( $_POST['_eta_ew_item_code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$unit = isset( $_POST['_eta_ew_unit_type'] ) ? sanitize_text_field( wp_unslash( $_POST['_eta_ew_unit_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$product->update_meta_data( '_eta_ew_item_code', $code );
		$product->update_meta_data( '_eta_ew_unit_type', $unit );
	}

	/**
	 * Optional buyer tax number at checkout.
	 *
	 * @param array $fields Checkout fields.
	 * @return array
	 */
	public function checkout_fields( $fields ) {
		$fields['billing']['billing_eta_rin'] = array(
			'label'       => __( 'Tax registration number (optional)', 'fattora-e-invoice-for-woocommerce' ),
			'required'    => false,
			'class'       => array( 'form-row-wide' ),
			'priority'    => 90,
			'maxlength'   => 9,
		);
		return $fields;
	}

	/**
	 * Save the buyer tax number on the order.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Posted data.
	 * @return void
	 */
	public function save_checkout_fields( $order, $data ) {
		if ( ! empty( $data['billing_eta_rin'] ) ) {
			$rin = preg_replace( '/\D/', '', (string) $data['billing_eta_rin'] );
			$order->update_meta_data( '_eta_ew_buyer_rin', $rin );
		}
	}
}
