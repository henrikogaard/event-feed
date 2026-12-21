<?php
// Fresh disposable site with The Events Calendar and Event Feed Importer active.
// Run via EFC_TEST_WP=/path/to/wordpress php tests/importer-test.php.
if ( 'cli' !== PHP_SAPI || ! getenv( 'EFC_TEST_WP' ) ) {
	exit( 1 );
}
require getenv( 'EFC_TEST_WP' ) . '/wp-load.php';

function check_importer( $ok, $message ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $message . "\n";
	if ( ! $ok ) {
		exit( 1 );
	}
}

check_importer( class_exists( 'Event_Feed_Plugin' ) && post_type_exists( 'tribe_events' )
	&& function_exists( 'tribe_get_start_date' ) && function_exists( 'tribe_get_end_date' ), 'both plugins loaded' );
check_importer( Event_Feed_Plugin::defaults() === Event_Feed_Plugin::get_settings()
	&& ! get_option( Event_Feed_Importer::OPT_STATE ) && ! get_option( Event_Feed_Importer::OPT_LOG ),
	'fresh importer with no existing settings, history or events to manage' );

wp_set_current_user( 0 );
$deny = static function () {
	return static function () {
		throw new RuntimeException( 'denied' );
	};
};
add_filter( 'wp_die_handler', $deny, PHP_INT_MAX );
$denied = false;
try {
	Event_Feed_Plugin::render_page();
} catch ( RuntimeException $error ) {
	$denied = 'denied' === $error->getMessage();
}
remove_filter( 'wp_die_handler', $deny, PHP_INT_MAX );
check_importer( $denied, 'anonymous users cannot read feed settings' );

$url = 'https://example.org/calendar.ics';
$day = gmdate( 'Y-m-d', time() + 2 * DAY_IN_SECONDS );
$date = str_replace( '-', '', $day );
$body = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\nUID:importer-test@example.org\r\n"
	. "DTSTART:{$date}T120000Z\r\nDTEND:{$date}T130000Z\r\nSUMMARY:Practice\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$mock = static function ( $response, $args, $request_url ) use ( $url, &$body ) {
	if ( $request_url !== $url ) {
		return $response;
	}
	if ( is_wp_error( $body ) ) {
		return $body;
	}
	check_importer( ! empty( $args['reject_unsafe_urls'] ) && 5 * MB_IN_BYTES + 1 === $args['limit_response_size'],
		'WordPress validates feed destinations and limits the download' );
	return array( 'response' => array( 'code' => 200 ), 'body' => $body );
};
add_filter( 'pre_http_request', $mock, 10, 3 );

// Use the pre-directory option name so upgrades must preserve the saved feed.
update_option( 'efi_settings', array( 'feeds_raw' => $url, 'interval' => 1800 ) );
Event_Feed_Plugin::ensure_schedule();
$job = wp_get_scheduled_event( Event_Feed_Plugin::CRON );
check_importer( $job && 1800 === $job->interval, 'saved feed schedules a half-hourly import' );
do_action( Event_Feed_Plugin::CRON );
$feed = Event_Feed_Plugin::get_feeds()[0]['id'];
$state = get_option( Event_Feed_Importer::OPT_STATE );
check_importer( 1 === ( $state[ $feed ]['last']['created'] ?? 0 ), 'cron imports the feed without a logged-in user' );
$event = reset( $state[ $feed ]['posts'] );
check_importer( 'publish' === get_post_status( $event ) && 'tribe_events' === get_post_type( $event ),
	'cron creates a published calendar event' );
// TEC caches date helpers for the whole request. Read them after the final edit.
check_importer( "$day 12:00:00" === get_post_meta( $event, '_EventStartDateUTC', true )
	&& "$day 13:00:00" === get_post_meta( $event, '_EventEndDateUTC', true ), 'cron stores UTC start and end' );

wp_set_current_user( 1 );
check_importer( current_user_can( 'manage_options' ), 'administrator available for manual imports' );
$report = Event_Feed_Importer::run_feeds()[0]['summary'];
check_importer( 1 === $report['skipped'] && 0 === $report['created'], 'unchanged events are skipped' );
$body = str_replace( array( '120000Z', '130000Z', 'Practice' ), array( '140000Z', '150000Z', 'Moved' ), $body );
$report = Event_Feed_Importer::run_feeds()[0]['summary'];
check_importer( 1 === $report['updated'] && 0 === $report['created'] && 'Moved' === get_the_title( $event )
	&& "$day 14:00:00" === tribe_get_start_date( $event, true, 'Y-m-d H:i:s', 'UTC' )
	&& "$day 15:00:00" === tribe_get_end_date( $event, true, 'Y-m-d H:i:s', 'UTC' ),
	'a time change updates the same calendar event' );

$partial = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nX-EFC-PARTIAL:TRUE\r\nEND:VCALENDAR\r\n";
$report = Event_Feed_Importer::import_content( $partial, $feed, '', Event_Feed_Plugin::get_settings() );
check_importer( ! $report['removed'] && 'publish' === get_post_status( $event ), 'partial snapshot keeps missing events' );
$complete = str_replace( "X-EFC-PARTIAL:TRUE\r\n", '', $partial );
Event_Feed_Importer::import_content( $complete, $feed, '', Event_Feed_Plugin::get_settings() );
check_importer( 'draft' === get_post_status( $event ), 'complete empty calendar applies the removal policy' );
$report = Event_Feed_Importer::run_feeds()[0]['summary'];
check_importer( 1 === $report['updated'] && 'publish' === get_post_status( $event ), 'returning events reuse their original post' );

update_option( 'timezone_string', 'Europe/Oslo' );
$all_day = "BEGIN:VCALENDAR\nVERSION:2.0\nBEGIN:VEVENT\nUID:all-day\nDTSTART;VALUE=DATE:$date\nSUMMARY:All day\nEND:VEVENT\nEND:VCALENDAR";
Event_Feed_Importer::import_content( $all_day, 'manual', '', Event_Feed_Plugin::get_settings(), false );
$manual = get_option( Event_Feed_Importer::OPT_STATE )['manual']['posts'];
$post   = reset( $manual );
$start  = new DateTimeImmutable( $day, wp_timezone() );
check_importer( gmdate( 'Y-m-d H:i:s', $start->getTimestamp() ) === get_post_meta( $post, '_EventStartDateUTC', true )
	&& "$day 23:59:59" === get_post_meta( $post, '_EventEndDate', true ), 'all-day event uses local midnight and inclusive end' );

// Simulate a missing dependency for this call only, without modifying installed plugins.
$type = $GLOBALS['wp_post_types']['tribe_events'];
unset( $GLOBALS['wp_post_types']['tribe_events'] );
try {
	$report = Event_Feed_Importer::import_content( $body, $feed, '', Event_Feed_Plugin::get_settings() );
} finally {
	$GLOBALS['wp_post_types']['tribe_events'] = $type;
}
check_importer( ! $report['ok'] && $report['error'], 'missing calendar dependency stops imports' );

$body = str_repeat( 'x', 5 * MB_IN_BYTES + 1 );
check_importer( is_wp_error( Event_Feed_Importer::fetch( $url ) ), 'a truncated download cannot be parsed as an empty feed' );
$body = new WP_Error( 'http_request_failed', 'Failed to download ' . $url );
$report = Event_Feed_Importer::run_feeds()[0]['summary'];
remove_filter( 'pre_http_request', $mock, 10 );
$state = get_option( Event_Feed_Importer::OPT_STATE );
check_importer( ! $report['ok'] && in_array( $event, $state[ $feed ]['posts'], true )
	&& 'publish' === get_post_status( $event ), 'a transport failure preserves the event and its registry entry' );
check_importer( false === strpos( wp_json_encode( array( $state, get_option( Event_Feed_Importer::OPT_LOG ) ), JSON_UNESCAPED_SLASHES ), $url ),
	'transport errors keep private feed URLs out of run history and logs' );

// Exercise the actual settings form, stopping at the redirect.
$redirect = static function () {
	throw new RuntimeException( 'redirect' );
};
add_filter( 'wp_redirect', $redirect );
$encoded = 'https://example.org/test%40calendar.ics?key=a%2Bb&date=1';
$lines   = "Åpent :: $encoded\n# $encoded";
$_POST   = array(
	'efi_save_settings' => '1',
	'efi_feeds'         => $lines,
	'_efi_nonce'        => wp_create_nonce( 'efi_settings' ),
);
$_REQUEST = $_POST;
try {
	Event_Feed_Plugin::maybe_save_settings();
} catch ( RuntimeException $error ) {
	check_importer( 'redirect' === $error->getMessage(), 'settings saved' );
}
remove_filter( 'wp_redirect', $redirect );
$_POST = $_REQUEST = array();
$feeds = Event_Feed_Plugin::get_feeds();
check_importer( $lines === Event_Feed_Plugin::get_settings()['feeds_raw'] && 1 === count( $feeds )
	&& 'Åpent' === $feeds[0]['category'] && $encoded === $feeds[0]['url'], 'category, disabled feed and encoded URL survive save' );

Event_Feed_Plugin::deactivate();
check_importer( ! wp_next_scheduled( Event_Feed_Plugin::CRON ) && $lines === Event_Feed_Plugin::get_settings()['feeds_raw']
	&& get_option( Event_Feed_Importer::OPT_STATE )[ $feed ]['posts'], 'deactivation stops cron and preserves the feed registry' );
Event_Feed_Plugin::activate();
check_importer( wp_next_scheduled( Event_Feed_Plugin::CRON ), 'reactivation restores the scheduled import' );
Event_Feed_Plugin::deactivate();
require_once ABSPATH . 'wp-admin/includes/plugin.php';
uninstall_plugin( plugin_basename( EVENT_FEED_IMPORTER_FILE ) );
foreach ( array( Event_Feed_Plugin::OPT_SETTINGS, Event_Feed_Importer::OPT_STATE, Event_Feed_Importer::OPT_LOG ) as $option ) {
	check_importer( false === get_option( $option ), "uninstall removes $option" );
}
check_importer( 'publish' === get_post_status( $event ), 'uninstall preserves imported events' );
