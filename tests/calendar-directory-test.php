<?php
// Run on a disposable WordPress site with the Calendar directory ZIP active.
if ( 'cli' !== PHP_SAPI || ! getenv( 'EFC_TEST_WP' ) ) {
	exit( 1 );
}
define( 'WP_ADMIN', true );
require getenv( 'EFC_TEST_WP' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

function check_directory_calendar( $ok, $message ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $message . "\n";
	if ( ! $ok ) {
		exit( 1 );
	}
}

check_directory_calendar( ! LibreEvents_Calendar_Plugin::supports_scraping() && ! class_exists( 'LibreEvents_Calendar_Web_Sources', false ),
	'directory build has no website importer' );
wp_set_current_user( 0 );
$run = uniqid( 'directory-' );
$date = gmdate( 'Ymd', time() + 3 * DAY_IN_SECONDS );
$calendar = static function ( $name, $revision, $extra = '' ) use ( $run, $date ) {
	return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nX-EFC-SNAPSHOT:$revision\r\n$extra"
		. "BEGIN:VEVENT\r\nUID:$name-$run\r\nDTSTART:{$date}T120000Z\r\nSUMMARY:$name\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
};
$url = "https://calendar.example.org/private-$run/feed.ics?subscription=example%2Bvalue";
$body = $calendar( 'Practice', 1 );
$requests = array();
$mock = static function ( $response, $args, $request_url ) use ( &$requests, &$body ) {
	$requests[] = $request_url;
	if ( empty( $args['reject_unsafe_urls'] ) || 5 * MB_IN_BYTES + 1 !== $args['limit_response_size'] ) {
		check_directory_calendar( false, 'source requests must use WordPress URL validation and a size limit' );
	}
	return is_wp_error( $body ) ? $body : array( 'response' => array( 'code' => 200 ), 'body' => $body );
};
add_filter( 'pre_http_request', $mock, 10, 3 );

// Model an upgrade from a full installation with an already-imported web event.
$web = "https://club.example.org/$run";
$web_id = substr( md5( 'html|' . $web ), 0, 12 );
$inactive = "Club :: html $web {\"item\":\".entry\"}\nfb https://www.facebook.com/example\nhttps://www.facebook.com/example/events";
$mixed = "$inactive\n# https://disabled.example.org/feed.ics\nTraining :: ics $url";
update_option( 'libreevents_settings', array( 'feeds_raw' => $mixed, 'interval' => 1800 ) );
wp_set_current_user( 1 );
set_current_screen( 'libreevents_event_page_libreevents-settings' );
ob_start();
LibreEvents_Calendar_Admin::import_notice();
$notice = ob_get_clean();
check_directory_calendar( false !== strpos( $notice, 'are paused' ), 'settings page warns administrators about paused sources' );
$redirect = static function () { throw new RuntimeException( 'saved' ); };
add_filter( 'wp_redirect', $redirect );
$_POST = wp_slash( array(
	'libreevents_save_settings' => '1', '_libreevents_nonce' => wp_create_nonce( 'libreevents_settings' ),
	'libreevents_feeds' => $mixed, 'libreevents_interval' => 1800, 'libreevents_enable_conditions' => '1',
) );
$_REQUEST = $_POST;
try {
	LibreEvents_Calendar_Admin::maybe_save_settings();
} catch ( RuntimeException $e ) {
	check_directory_calendar( 'saved' === $e->getMessage(), 'settings form redirected' );
}
remove_filter( 'wp_redirect', $redirect );
$_REQUEST = array();
$_POST = array();
wp_set_current_user( 0 );
check_directory_calendar( LibreEvents_Calendar_Plugin::settings()['enable_conditions'], 'forecast choice persisted' );
LibreEvents_Calendar_Importer::import_content( $body, $web_id, 'Club', LibreEvents_Calendar_Plugin::settings() );
$prior = get_option( LibreEvents_Calendar_Importer::OPT_STATE )[ $web_id ];
$web_post = reset( $prior['posts'] );
$feeds = LibreEvents_Calendar_Plugin::get_feeds();
$saved = LibreEvents_Calendar_Plugin::get_feeds( true );
check_directory_calendar( $mixed === LibreEvents_Calendar_Plugin::settings()['feeds_raw'] && 1 === count( $feeds )
	&& 4 === count( $saved ) && $web_id === $saved[0]['id'] && '.entry' === $saved[0]['config']['item']
	&& 'ics' === $feeds[0]['type'] && $url === $feeds[0]['url'] && 'Training' === $feeds[0]['category'],
	'mixed settings survive the upgrade and only enabled iCalendar sources run' );
$feed = $feeds[0]['id'];
foreach ( array_slice( $saved, 0, 3 ) as $paused ) {
	$warnings = array();
	$preview = LibreEvents_Calendar_Importer::source_occurrences( $paused, $warnings, true );
	check_directory_calendar( $preview['error'] && ! $requests, $paused['type'] . ' preview stops before any HTTP request' );
}

LibreEvents_Calendar_Plugin::reschedule();
$scheduled = wp_get_scheduled_event( LibreEvents_Calendar_Plugin::CRON );
check_directory_calendar( $scheduled && 1800 === $scheduled->interval, 'active feed schedules the configured interval' );
do_action( LibreEvents_Calendar_Plugin::CRON );
$state = get_option( LibreEvents_Calendar_Importer::OPT_STATE );
check_directory_calendar( array( $url ) === $requests && 1 === ( $state[ $feed ]['last']['created'] ?? 0 ),
	'cron fetches just the active feed and imports a post even when another source shares its UID' );
$post = reset( $state[ $feed ]['posts'] );
$key = key( $state[ $feed ]['posts'] );
check_directory_calendar( $post !== $web_post && 'publish' === get_post_status( $post ), 'active source owns a distinct published post' );

// Break two otherwise consecutive omissions with a partial download or failed import.
$revision = 2;
foreach ( array( 'partial', 'malformed', 'oversized', 'limit', 'transport' ) as $case ) {
	$body = $calendar( 'Other', $revision++ );
	$reports = LibreEvents_Calendar_Importer::run_feeds();
	$state = get_option( LibreEvents_Calendar_Importer::OPT_STATE );
	check_directory_calendar( 1 === count( $reports ) && ( 'calendar.example.org / ' . $feed ) === $reports[0]['label']
		&& ! isset( $reports[0]['url'] ) && isset( $state[ $feed ]['missing'][ $key ] ) && 'publish' === get_post_status( $post ),
		"one complete omission before $case import keeps the original event" );
	if ( 'partial' === $case ) {
		$body = $calendar( 'Other', $revision++, "X-EFC-PARTIAL:TR\r\n UE\r\n" );
	} elseif ( 'malformed' === $case ) {
		$body = $calendar( 'Other', $revision++, "BEGIN:VEVENT\r\nUID:$url\r\nEND:VEVENT\r\n" );
	} elseif ( 'limit' === $case ) {
		// A cancellation at the start must not apply if the rest of the feed exceeds the limit.
		$events = '';
		for ( $n = 0; $n < 16; ++$n ) {
			$events .= "BEGIN:VEVENT\r\nUID:daily-$n\r\nDTSTART:{$date}T120000Z\r\nRRULE:FREQ=DAILY\r\nEND:VEVENT\r\n";
		}
		$body = str_replace(
			array( 'SUMMARY:Practice', 'END:VCALENDAR' ),
			array( "STATUS:CANCELLED\r\nSUMMARY:Practice", $events . 'END:VCALENDAR' ),
			$calendar( 'Practice', $revision++ )
		);
		$preview = LibreEvents_Calendar_Importer::source_occurrences( $feeds[0], $warnings, true );
		$upload = LibreEvents_Calendar_Importer::import_content( $body, $feed, '', LibreEvents_Calendar_Plugin::settings(), false );
		check_directory_calendar( false !== strpos( $preview['error'], 'processing limits' ) && ! $preview['occurrences']
			&& ! $upload['ok'] && ! $upload['created'] && ! $upload['removed'] && $preview['error'] === $upload['error'],
			'preview and upload reject an over-limit calendar without returning partial results' );
	} elseif ( 'oversized' === $case ) {
		$body = str_pad( $calendar( 'Other', $revision++ ), 5 * MB_IN_BYTES + 1 );
	} else {
		$body = new WP_Error( 'http_request_failed', 'Failed to download ' . $url );
	}
	$reports = LibreEvents_Calendar_Importer::run_feeds();
	$state = get_option( LibreEvents_Calendar_Importer::OPT_STATE );
	$accepted = in_array( $case, array( 'partial', 'malformed' ), true );
	check_directory_calendar( $accepted === (bool) $reports[0]['summary']['ok'] && empty( $state[ $feed ]['missing'] )
		&& $post === $state[ $feed ]['posts'][ $key ] && 'publish' === get_post_status( $post ),
		"$case import resets pending withdrawals and preserves the post and registry" );
	$history = wp_json_encode( array( $reports, $state, get_option( LibreEvents_Calendar_Importer::OPT_LOG ) ), JSON_UNESCAPED_SLASHES );
	check_directory_calendar( false === strpos( $history, "private-$run" ) && false === strpos( $history, 'subscription=example' ),
		"$case import keeps subscription details out of reports, logs and status" );
}

update_option( LibreEvents_Calendar_Plugin::OPT_SETTINGS, array( 'feeds_raw' => $inactive ) );
LibreEvents_Calendar_Plugin::ensure_schedule();
$count = count( $requests );
do_action( LibreEvents_Calendar_Plugin::CRON );
check_directory_calendar( ! LibreEvents_Calendar_Plugin::get_feeds() && ! wp_next_scheduled( LibreEvents_Calendar_Plugin::CRON )
	&& $count === count( $requests ) && array( $url ) === array_unique( $requests ), 'inactive sources alone clear cron and never trigger requests' );
check_directory_calendar( $inactive === LibreEvents_Calendar_Plugin::settings()['feeds_raw'] && $prior === get_option( LibreEvents_Calendar_Importer::OPT_STATE )[ $web_id ]
	&& 'publish' === get_post_status( $web_post ), 'paused source configuration, import history and posts stay intact' );
remove_filter( 'pre_http_request', $mock, 10 );
