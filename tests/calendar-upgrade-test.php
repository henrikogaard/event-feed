<?php
// Disposable WordPress only. Run "prepare" with Event Feed Calendar 1.4.0 active,
// activate the new ZIP in a separate request, then run "verify".
if ( 'cli' !== PHP_SAPI || ! getenv( 'EFC_TEST_WP' ) || ! in_array( $argv[1] ?? '', array( 'prepare', 'verify' ), true ) ) {
	exit( 1 );
}
define( 'WP_ADMIN', true );
require getenv( 'EFC_TEST_WP' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
wp_set_current_user( 1 );
add_filter( 'pre_wp_mail', '__return_true' );

function check_calendar_upgrade( $ok, $message ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $message . "\n";
	if ( ! $ok ) {
		exit( 1 );
	}
}

$url   = 'https://example.org/events.ics';
$feed  = substr( md5( 'ics|' . $url ), 0, 12 );
$day   = gmdate( 'Ymd', time() + 3 * DAY_IN_SECONDS );
$ics   = "BEGIN:VCALENDAR\nVERSION:2.0\nBEGIN:VEVENT\nUID:upgrade\nDTSTART:{$day}T120000Z\nSUMMARY:Practice\nLOCATION:Beach\nEND:VEVENT\nEND:VCALENDAR";
$email = 'member@example.org';
$hash  = hash( 'sha256', $email );
$old   = 'event-feed-calendar/event-feed-calendar.php';

if ( 'prepare' === $argv[1] ) {
	check_calendar_upgrade( is_plugin_active( $old ) && ! get_option( 'libreevents_settings' ) && ! get_option( 'efc_state' ), 'fresh 1.4.0 site' );
	$settings = Event_Feed_Calendar_Plugin::defaults();
	$settings['feeds_raw'] = $url;
	$settings['interval'] = 1800;
	$settings['events_slug'] = 'activities';
	update_option( 'efc_settings', $settings );
	Event_Feed_Calendar_Importer::import_content( $ics, $feed, '', $settings );
	$posts = get_option( 'efc_state' )[ $feed ]['posts'];
	$id = reset( $posts );
	wp_update_post( array( 'ID' => $id, 'post_title' => 'Local title' ) );
	update_post_meta( $id, '_efc_field_modes', array( 'post_title' => 'local', 'ef_venue' => 'local' ) );
	$row = array( 'email' => $email );
	add_option( 'efc_subscriber_' . $hash, $row );
	add_option( 'efc_guest_' . $id . '_' . $hash, $row );
	add_option( 'efc_waitlist_' . $id . '_' . $hash, $row );
	set_transient( 'efc_pending_' . $hash, $row, HOUR_IN_SECONDS );
	set_transient( 'efc_booking_wait_' . $id . '_' . $hash, $row, HOUR_IN_SECONDS );
	add_option( 'efc_unrelated', 'unchanged' );
	add_option( 'test_calendar_original_id', $id );
	deactivate_plugins( $old );
	exit;
}

$id = (int) get_option( 'test_calendar_original_id' );
check_calendar_upgrade( $id && ! is_plugin_active( $old ) && LIBREEVENTS_LEGACY_EVENTS, 'old site identified' );
check_calendar_upgrade( ! get_option( 'efc_settings' ) && 'unchanged' === get_option( 'efc_unrelated' ), 'only plugin settings moved' );
check_calendar_upgrade( 'activities' === LibreEvents_Calendar_Plugin::settings()['events_slug']
	&& 1800 === wp_get_scheduled_event( LibreEvents_Calendar_Plugin::CRON )->interval && ! wp_next_scheduled( 'efc_cron_import' ), 'archive slug and sync interval preserved' );
check_calendar_upgrade( shortcode_exists( 'libreevents_list' ) && shortcode_exists( 'event_calendar' ) && shortcode_exists( 'event_list' )
	&& shortcode_exists( 'eventlist' ) && has_action( 'admin_post_nopriv_efc_event_ics' ), 'old shortcodes and download links still work' );

LibreEvents_Calendar_Plugin::deactivate();
LibreEvents_Calendar_Plugin::activate();
check_calendar_upgrade( $url === LibreEvents_Calendar_Plugin::settings()['feeds_raw'], 'reactivation does not reset migrated settings' );

// Deleting the deactivated copy through WordPress must not remove migrated data.
uninstall_plugin( $old );
check_calendar_upgrade( $email === get_option( 'libreevents_subscriber_' . $hash )['email']
	&& array( $email ) === LibreEvents_Calendar_Hub::guests( $id )
	&& array( $email ) === LibreEvents_Calendar_Hub::guests( $id, true ), 'subscriber, guest and waiting list survived old uninstall' );
check_calendar_upgrade( $email === get_transient( 'libreevents_pending_' . $hash )['email']
	&& $email === get_transient( 'libreevents_booking_wait_' . $id . '_' . $hash )['email'], 'unexpired confirmations survive' );
$changed = str_replace( array( 'Practice', 'Beach' ), array( 'New title', 'Pier' ), $ics );
$result = LibreEvents_Calendar_Importer::import_content( $changed, $feed, '', LibreEvents_Calendar_Plugin::settings() );
check_calendar_upgrade( $result['ok'] && ! $result['created'] && in_array( $id, get_option( 'libreevents_state' )[ $feed ]['posts'], true )
	&& 'Local title' === get_the_title( $id ) && has_term( 'Beach', 'ef_venue', $id ), 'existing post, local fields and term assignments survived reimport' );
