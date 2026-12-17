<?php
/**
 * Uninstall routine.
 *
 * Nothing is removed unless the store owner ticked "Delete the document log and
 * settings" in the settings. Orders, order notes and product meta are never
 * deleted, so the invoice history in WooCommerce stays intact either way.
 *
 * @package ETA_EW
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$eta_ew_options = get_option( 'eta_ew_settings', array() );
$eta_ew_delete  = ( is_array( $eta_ew_options ) && isset( $eta_ew_options['delete_on_uninstall'] ) && 'yes' === $eta_ew_options['delete_on_uninstall'] );

// Migrate and clear legacy public uploads even when the user keeps their settings.
require_once __DIR__ . '/includes/class-eta-ew-certificate.php';
ETA_EW_Certificate::migrate_legacy_upload();

if ( ! $eta_ew_delete ) {
	return;
}

global $wpdb;

// Document log.
$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'eta_ew_documents' ); // phpcs:ignore WordPress.DB

// Options and cached tokens.
delete_option( 'eta_ew_settings' );
delete_option( 'eta_ew_db_version' );
delete_option( 'eta_ew_certificate_storage_version' );
delete_option( 'eta_ew_receipt_chain' );

$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_eta_ew_token_%' OR option_name LIKE '_transient_timeout_eta_ew_token_%'" ); // phpcs:ignore WordPress.DB

// Remove any remaining legacy certificate files from versions that stored them under uploads.
ETA_EW_Certificate::remove_legacy_upload_directory();
