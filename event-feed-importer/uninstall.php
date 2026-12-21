<?php
/**
 * Remove importer configuration only. Keep the site's events and related records.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'efi_cron_import' );
delete_transient( 'efi_import_lock' );
delete_transient( 'efi_notice' );
delete_transient( 'efi_run_results' );
delete_transient( 'event_feed_importer_run_results' );
delete_transient( 'efi_test_result' );
delete_option( 'efi_settings' );
delete_option( 'efi_state' );
delete_option( 'efi_log' );
