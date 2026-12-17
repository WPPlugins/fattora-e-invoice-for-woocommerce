<?php
/**
 * Private certificate storage and migration from the legacy uploads folder.
 *
 * @package ETA_EW
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps PKCS#12 data in the WordPress options table, never in web-served files.
 */
final class ETA_EW_Certificate {

	/**
	 * Move a legacy certificate into the options row and remove its public files.
	 *
	 * @return bool True when no legacy file remains, false when migration failed.
	 */
	public static function migrate_legacy_upload() {
		$options = get_option( ETA_EW_Settings::OPTION, array() );
		$options = is_array( $options ) ? $options : array();
		$path    = isset( $options['p12_path'] ) ? $options['p12_path'] : '';

		$uploads      = wp_upload_dir();
		$uploads_root = isset( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
		$legacy_guess = false === $uploads_root ? '' : trailingslashit( $uploads_root ) . 'eta-ew';

		if ( '' === $path ) {
			if ( ! empty( $options['p12_data_b64'] ) ) {
				return self::remove_legacy_upload_directory();
			}
			$entries = ( '' !== $legacy_guess && is_dir( $legacy_guess ) ) ? glob( trailingslashit( $legacy_guess ) . 'certificate-*.p12' ) : array();
			if ( empty( $entries ) ) {
				return self::remove_legacy_upload_directory();
			}
			$path = reset( $entries );
		}

		$base_dir   = isset( $uploads['basedir'] ) ? realpath( $uploads['basedir'] ) : false;
		$legacy_dir = false === $base_dir ? false : realpath( trailingslashit( $base_dir ) . 'eta-ew' );
		$real_path  = realpath( $path );

		if ( false === $base_dir || false === $legacy_dir ) {
			return false;
		}
		$legacy_prefix = trailingslashit( $legacy_dir );
		if ( false === $real_path || ! is_file( $real_path ) || 0 !== strpos( $real_path, $legacy_prefix ) ) {
			return false;
		}

		$bytes = file_get_contents( $real_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === $bytes || '' === $bytes ) {
			return false;
		}

		$options['p12_data_b64'] = base64_encode( $bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		unset( $options['p12_path'] );
		update_option( ETA_EW_Settings::OPTION, $options, false );

		$confirmed = get_option( ETA_EW_Settings::OPTION, array() );
		if ( ! is_array( $confirmed ) || ! isset( $confirmed['p12_data_b64'] ) || $confirmed['p12_data_b64'] !== $options['p12_data_b64'] || isset( $confirmed['p12_path'] ) ) {
			return false;
		}

		return self::remove_legacy_upload_directory();
	}

	/**
	 * Remove all legacy files and the directory under uploads/eta-ew.
	 *
	 * @return bool True if the directory is absent or was removed.
	 */
	public static function remove_legacy_upload_directory() {
		$uploads = wp_upload_dir();
		if ( empty( $uploads['basedir'] ) ) {
			return false;
		}
		$base_dir   = realpath( $uploads['basedir'] );
		$legacy_dir = trailingslashit( $uploads['basedir'] ) . 'eta-ew';
		if ( false === $base_dir || ! is_dir( $legacy_dir ) || is_link( $legacy_dir ) ) {
			return ! file_exists( $legacy_dir );
		}
		$real_dir = realpath( $legacy_dir );
		if ( false === $real_dir || 0 !== strpos( $real_dir, trailingslashit( $base_dir ) ) ) {
			return false;
		}

		$entries = scandir( $real_dir );
		if ( false === $entries ) {
			return false;
		}
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$file = trailingslashit( $real_dir ) . $entry;
			if ( is_dir( $file ) && ! is_link( $file ) ) {
				return false;
			}
			wp_delete_file( $file );
		}
		return rmdir( $real_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
	/**
	 * Run the storage migration once on updated installs, without requiring reactivation.
	 *
	 * @return void
	 */
	public static function maybe_migrate() {
		if ( '1' === (string) get_option( 'eta_ew_certificate_storage_version', '0' ) ) {
			return;
		}
		if ( self::migrate_legacy_upload() ) {
			update_option( 'eta_ew_certificate_storage_version', '1', false );
			return;
		}
		add_action( 'admin_notices', array( __CLASS__, 'migration_error_notice' ) );
	}

	/**
	 * Explain a failed certificate migration to administrators.
	 *
	 * @return void
	 */
	public static function migration_error_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Fattora could not move the existing signing certificate out of the public uploads folder. Signing is unavailable until the certificate is uploaded again. The old certificate file was left in place because migration did not complete.', 'fattora-e-invoice-for-woocommerce' ) . '</p></div>';
	}

}
