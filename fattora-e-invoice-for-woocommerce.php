<?php
/**
 * Plugin Name:       Fattora e-Invoice for WooCommerce
 * Description:       Creates Egyptian Tax Authority (ETA) e-invoice and e-receipt documents from WooCommerce orders, keeps a document log, and submits them to the ETA eInvoicing and eReceipt APIs using the store owner's own ETA credentials.
 * Version:           0.1.1
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            Hazem
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       fattora-e-invoice-for-woocommerce
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 11.3
 *
 * @package ETA_EW
 */

defined( 'ABSPATH' ) || exit;

define( 'ETA_EW_VERSION', '0.1.1' );
define( 'ETA_EW_FILE', __FILE__ );
define( 'ETA_EW_PATH', plugin_dir_path( __FILE__ ) );
define( 'ETA_EW_URL', plugin_dir_url( __FILE__ ) );
define( 'ETA_EW_DB_VERSION', '1' );

require_once ETA_EW_PATH . 'includes/class-eta-ew-settings.php';
require_once ETA_EW_PATH . 'includes/class-eta-ew-certificate.php';
require_once ETA_EW_PATH . 'includes/class-eta-ew-log.php';
require_once ETA_EW_PATH . 'includes/class-eta-ew-json.php';
require_once ETA_EW_PATH . 'includes/class-eta-ew-canonical.php';
require_once ETA_EW_PATH . 'includes/class-eta-ew-signer.php';
require_once ETA_EW_PATH . 'includes/class-eta-ew-document.php';
require_once ETA_EW_PATH . 'includes/class-eta-ew-client.php';
require_once ETA_EW_PATH . 'includes/class-eta-ew-admin.php';
require_once ETA_EW_PATH . 'includes/class-eta-ew-queue.php';

/**
 * Main plugin bootstrap.
 */
final class ETA_EW_Plugin {

	/**
	 * Single instance.
	 *
	 * @var ETA_EW_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Settings helper.
	 *
	 * @var ETA_EW_Settings
	 */
	public $settings;

	/**
	 * Get instance.
	 *
	 * @return ETA_EW_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->settings = new ETA_EW_Settings();

		add_action( 'plugins_loaded', array( $this, 'init' ) );
		add_action( 'before_woocommerce_init', array( $this, 'declare_hpos_compatibility' ) );
		register_activation_hook( ETA_EW_FILE, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( ETA_EW_FILE, array( 'ETA_EW_Queue', 'deactivate' ) );
	}

	/**
	 * Activation: create the log table and schedule the queue.
	 *
	 * @return void
	 */
	public static function activate() {
		ETA_EW_Log::install();
		ETA_EW_Queue::activate();
	}

	/**
	 * Declare compatibility with WooCommerce High-Performance Order Storage.
	 *
	 * @return void
	 */
	public function declare_hpos_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ETA_EW_FILE, true );
		}
	}

	/**
	 * Boot the plugin once all plugins are loaded.
	 *
	 * @return void
	 */
	public function init() {
		ETA_EW_Certificate::maybe_migrate();

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'notice_woocommerce_missing' ) );
			return;
		}

		new ETA_EW_Admin();
		new ETA_EW_Queue();
	}

	/**
	 * Notice shown when WooCommerce is not active.
	 *
	 * @return void
	 */
	public function notice_woocommerce_missing() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>';
		echo esc_html__( 'ETA e-Invoice & e-Receipt for WooCommerce needs WooCommerce to be installed and active.', 'fattora-e-invoice-for-woocommerce' );
		echo '</p></div>';
	}
}

ETA_EW_Plugin::instance();
