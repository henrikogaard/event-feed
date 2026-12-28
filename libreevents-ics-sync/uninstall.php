<?php
/**
 * Remove importer configuration only. Keep the site's events and related records.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'libreevents_sync_cron_import' );
delete_transient( 'libreevents_sync_import_lock' );
delete_transient( 'libreevents_sync_notice' );
delete_transient( 'libreevents_sync_run_results' );
delete_transient( 'libreevents_sync_test_result' );
delete_option( 'libreevents_sync_settings' );
delete_option( 'libreevents_sync_state' );
delete_option( 'libreevents_sync_log' );
