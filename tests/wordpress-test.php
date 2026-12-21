<?php
// Run with PHP CLI on a disposable site with Event Feed Calendar active.
if ( 'cli' !== PHP_SAPI || ! getenv( 'EFC_TEST_WP' ) ) {
	exit( 1 );
}
define( 'WPLANG', 'nb_NO' );
require getenv( 'EFC_TEST_WP' ) . '/wp-load.php';
function verify_calendar( $ok, $message ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $message . "\n";
	if ( ! $ok ) {
		$GLOBALS['failed'] = true;
	}
}

verify_calendar( 'Aktiviteter' === get_post_type_object( 'ef_event' )->label, 'Bokmål translation loaded' );
update_option( 'timezone_string', 'Europe/Oslo' );
$settings = Event_Feed_Calendar_Plugin::defaults();
update_option( Event_Feed_Calendar_Plugin::OPT_SETTINGS, array( 'feeds_raw' => 'https://example.test/feed.ics', 'interval' => 1800 ) );
wp_clear_scheduled_hook( Event_Feed_Calendar_Plugin::CRON );
do_action( 'wp_loaded' );
$next = wp_get_scheduled_event( Event_Feed_Calendar_Plugin::CRON );
verify_calendar( $next && 1800 === $next->interval, 'recover missing scheduled import' );
update_option( Event_Feed_Calendar_Plugin::OPT_SETTINGS, $settings );
Event_Feed_Calendar_Plugin::reschedule();
verify_calendar( ! wp_next_scheduled( Event_Feed_Calendar_Plugin::CRON ), 'no schedule without sources' );
register_post_type( 'tribe_events', array( 'public' => true ) );
// Exercise the importer against the migration fixture. Real dependency and
// activation behavior is tested separately in importer-test.php.
require_once __DIR__ . '/../event-feed-importer/includes/class-ics-parser.php';
require_once __DIR__ . '/../event-feed-importer/includes/class-importer.php';
foreach ( array( 'Event_Feed_Calendar_Importer', 'Event_Feed_Importer' ) as $class ) {
	$id = uniqid();
	$start = gmdate( 'Ymd', time() + DAY_IN_SECONDS );
	$ics = "BEGIN:VCALENDAR\nVERSION:2.0\nBEGIN:VEVENT\nUID:$id\nDTSTART:{$start}T120000Z\nSUMMARY:Original\nEND:VEVENT\nEND:VCALENDAR";
	$summary = $class::import_content( $ics, $id, '', $settings );
	$state = get_option( $class::OPT_STATE );
	$post_id = reset( $state[ $id ]['posts'] );
	verify_calendar( 1 === $summary['created'] && 'publish' === get_post_status( $post_id ), "$class first publication" );
	$class::import_content( str_replace( 'Original', 'Edited', $ics ), $id, '', $settings );
	verify_calendar( 'publish' === get_post_status( $post_id ) && 'Edited' === get_the_title( $post_id ), "$class update stays public" );
	$class::import_content( str_replace( '120000Z', '130000Z', $ics ), $id, '', $settings );
	verify_calendar( 'publish' === get_post_status( $post_id ), "$class moved event survives sweep" );
	$summary = $class::import_content( '<html>Service unavailable</html>', $id, '', $settings );
	verify_calendar( ! $summary['ok'] && 'publish' === get_post_status( $post_id ), "$class malformed feed preserves posts" );
	$empty = "BEGIN:VCALENDAR\nVERSION:2.0\nEND:VCALENDAR";
	$class::import_content( $empty, $id, '', $settings );
	if ( 'Event_Feed_Calendar_Importer' === $class ) {
		verify_calendar( 'publish' === get_post_status( $post_id ), 'empty calendar cannot withdraw an event' );
		$other = str_replace( "UID:$id", "UID:other-$id", $ics );
		$class::import_content( $other, $id, '', $settings );
		verify_calendar( 'publish' === get_post_status( $post_id ), 'first successful omission held' );
		$class::import_content( $other, $id, '', $settings );
	}
	verify_calendar( 'draft' === get_post_status( $post_id ), "$class valid deletion" );
	$class::import_content( str_replace( '120000Z', '130000Z', $ics ), $id, '', $settings );
	verify_calendar( 'publish' === get_post_status( $post_id ), "$class reappearance restores visibility" );
	wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
	$class::import_content( str_replace( 'Original', 'Another edit', $ics ), $id, '', $settings );
	verify_calendar( 'draft' === get_post_status( $post_id ), "$class editor draft stays private" );
}
$day = Event_Feed_Calendar::day_range_ts( '2026-10-25' );
verify_calendar( 25 * HOUR_IN_SECONDS === $day[1] - $day[0] + 1, 'Oslo autumn time change' );
$_GET['efm'] = '2026-04';
verify_calendar( false !== strpos( do_shortcode( '[event_calendar month="2026-02"]' ), '2026-05' ), 'shortcode month navigation' );
verify_calendar( shortcode_exists( 'eventlist' ), 'old event list shortcode' );
// Simulate the admin redirect chain, including a second pass over the same records.
wp_set_current_user( 1 );
register_taxonomy( 'tribe_events_cat', 'tribe_events' );
$originals = array();
for ( $i = 0; $i < 51; $i++ ) {
	$originals[] = wp_insert_post( array(
		'post_type' => 'tribe_events', 'post_status' => 'publish',
		'post_title' => 'Sunday dive', 'post_name' => uniqid( 'dive-' ),
		'meta_input' => array(
			'_EventStartDate' => gmdate( 'Y-m-d', time() - WEEK_IN_SECONDS ) . ' 11:00:00', '_EventEndDate' => gmdate( 'Y-m-d', time() - WEEK_IN_SECONDS ) . ' 14:00:00',
			'_EventTimezone' => 'Europe/Oslo',
		),
	) );
}
add_filter( 'wp_redirect', function ( $url ) {
	throw new RuntimeException( $url );
} );
for ( $pass = 0; $pass < 2; $pass++ ) {
	$_GET = array( 'page' => Event_Feed_Calendar_Admin::SLUG, 'efc_migrate' => 1, '_wpnonce' => wp_create_nonce( 'efc_migrate' ) );
	for ( $batch = 0; $batch < 20 && isset( $_GET['efc_migrate'] ); $batch++ ) {
		$_REQUEST = $_GET;
		try {
			Event_Feed_Calendar_Admin::maybe_migrate_batch();
		} catch ( RuntimeException $redirect ) {
			parse_str( wp_parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $_GET );
		}
	}
	$map = get_option( 'efc_tec_migrated' );
	verify_calendar( ! empty( $map[ $originals[50] ] ) && $batch >= 3, 'migration continues past first batch' );
	if ( $pass ) {
		verify_calendar( $initial === $map, 'migration is repeatable' );
	}
	$initial = $map;
}
$copy = $map[ $originals[50] ];
verify_calendar( get_post_field( 'post_name', $copy ) === get_post_field( 'post_name', $originals[50] ), 'event slug preserved' );
$recent = Event_Feed_Calendar::list_data( array( 'show_recent' => true, 'search' => 'Sunday dive' ) );
verify_calendar( 3 === count( $recent['rows'] ), 'three recent results when no upcoming matches' );
$archive = Event_Feed_Calendar::list_data( array( 'mode' => 'past', 'per_page' => 3, 'search' => 'Sunday dive' ) );
verify_calendar( 3 === count( $archive['rows'] ) && $archive['found'] >= 51 && $archive['pagination'], 'past events have independent navigation' );
$label = uniqid( 'club' );
$ics = "BEGIN:VCALENDAR\nVERSION:2.0\nBEGIN:VEVENT\nUID:$label\nDTSTART:{$start}T120000Z\nDTEND:{$start}T140000Z\nSUMMARY:Weekend hike $label\nX-EFC-CREATED-BY:Example Creator\nX-EFC-SHARED-BY:Example Group\nLOCATION:Park\nIMAGE;VALUE=URI:https://example.org/dive.jpg\nURL:https://www.facebook.com/events/1234/\nEND:VEVENT\nEND:VCALENDAR";
Event_Feed_Calendar_Importer::import_content( $ics, $label, '', $settings );
$state = get_option( Event_Feed_Calendar_Importer::OPT_STATE );
$event = reset( $state[ $label ]['posts'] );
verify_calendar( 'https://example.org/dive.jpg' === get_post_meta( $event, '_ef_image', true ), 'ICS cover saved' );
if ( ! method_exists( 'Event_Feed_Calendar', 'calendar_ics' ) ) {
	verify_calendar( false, 'public subscription' );
	exit( 1 );
}
$first = Event_Feed_Calendar::calendar_ics( $event );
preg_match( '/^UID:(.+)$/m', $first, $uid );
preg_match( '/SEQUENCE:(\d+)/', $first, $sequence );
Event_Feed_Calendar_Importer::import_content( str_replace( '120000Z', '130000Z', $ics ), $label, '', $settings );
$updated = Event_Feed_Calendar::calendar_ics( $event );
preg_match( '/SEQUENCE:(\d+)/', $updated, $revision );
verify_calendar( isset( $uid[0] ) && false !== strpos( $updated, $uid[0] ) && false !== strpos( $updated, 'T130000Z' ) && $revision[1] > $sequence[1], 'reschedule keeps UID and advances revision' );
verify_calendar( '' === Event_Feed_Calendar_Plugin::defaults()['filters'] && '' === Event_Feed_Calendar_Plugin::defaults()['notice_title'], 'no site-specific defaults' );
$settings['filters'] = "walks | Walking | hike, walk\ncourses | Classes | course";
update_option( Event_Feed_Calendar_Plugin::OPT_SETTINGS, $settings );
$matches = Event_Feed_Calendar::list_data( array( 'search' => $label, 'kind' => 'walks' ) );
$miss = Event_Feed_Calendar::list_data( array( 'search' => $label, 'kind' => 'courses' ) );
verify_calendar( 1 === $matches['found'] && ! $miss['found'], 'configured filters work with unclassified legacy titles' );
ob_start();
Event_Feed_Calendar::list_markup( $matches );
$markup = ob_get_clean();
foreach ( array( 'google.com/maps', 'facebook.com/events/1234', 'efc_event_ics', 'dive.jpg', 'Opprettet av Example Creator', 'Delt av Example Group' ) as $needle ) {
	verify_calendar( false !== strpos( $markup, $needle ), "card includes $needle" );
}
verify_calendar( false !== strpos( $markup, wp_date( 'j M Y', strtotime( $start . 'T130000Z' ) ) ), 'ordinary cards include day, month and year together' );
$display = static function ( $details, $post_id ) use ( $event ) {
	if ( (int) $event === $post_id ) {
		$details['attribution'] = 'Guest <group>';
		$details['cats'] = '';
	}
	return $details;
};
wp_set_object_terms( $event, 'Source group', 'ef_event_cat' );
add_filter( 'event_feed_calendar_event_details', $display, 10, 2 );
$row = Event_Feed_Calendar::event_row( $event );
verify_calendar( '' === $row['cats'] && 'Guest <group>' === $row['links']['attribution'], 'cards use the filtered categories and attribution' );
ob_start();
Event_Feed_Calendar::list_markup( array( 'rows' => array( $row ), 'pagination' => '' ) );
$card = ob_get_clean();
ob_start();
Event_Feed_Calendar::details_markup( $row['links'] );
$single = ob_get_clean();
remove_filter( 'event_feed_calendar_event_details', $display, 10 );
foreach ( array( $single, $card ) as $view ) {
	verify_calendar( false !== strpos( $view, 'Guest &lt;group&gt;' ) && false === strpos( $view, 'Source group' ), 'escaped attribution replaces source categories' );
}
verify_calendar( false !== strpos( Event_Feed_Calendar::event_details( $event )['cats'], 'Source group' ), 'display filter leaves event categories intact' );
verify_calendar( false !== strpos( $single, '>Park</a>' ) && false === strpos( $single, 'efc-address' ), 'duplicate address omitted while retaining the venue link' );
$row['links']['venue']['address'] = '1 Main Street';
ob_start();
Event_Feed_Calendar::details_markup( $row['links'] );
verify_calendar( false !== strpos( ob_get_clean(), '1 Main Street' ), 'distinct venue address preserved' );
update_post_meta( $event, '_ef_credit_override', 'Local editor' );
$details = Event_Feed_Calendar::event_details( $event );
verify_calendar( array( 'Local editor' ) === $details['credits'], 'manual credit replaces imported names' );
verify_calendar( ! Event_Feed_Calendar_Importer::allowed_cover( 'https://notexample.org/pic', 'example.org' ) && Event_Feed_Calendar_Importer::allowed_cover( 'https://images.example.org/pic', 'example.org' ), 'only configured cover hosts allowed' );
$downloads = 0;
$mock_cover = function ( $result, $args, $url ) use ( &$downloads ) {
	if ( 'https://example.org/dive.jpg' !== $url ) {
		return $result;
	}
	$downloads++;
	return array(
		'response' => array( 'code' => 200 ),
		'body' => base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=' ),
	);
};
add_filter( 'pre_http_request', $mock_cover, 10, 3 );
$history = array( array( 'url' => 'https://www.facebook.com/events/1234/', 'cancelled' => false, 'image' => 'https://example.org/dive.jpg', 'start' => new DateTimeImmutable( $start . 'T130000Z' ) ) );
Event_Feed_Calendar_Importer::backfill_covers( $history, 'example.org' );
Event_Feed_Calendar_Importer::backfill_covers( $history, 'example.org' );
$cover = get_post_meta( $event, '_ef_cover_id', true );
verify_calendar( $cover && 1 === $downloads && wp_attachment_is_image( $cover ), 'matching historical event gets a single local attachment' );
remove_filter( 'pre_http_request', $mock_cover, 10 );
$manual = wp_insert_post( array(
	'post_type' => 'ef_event', 'post_status' => 'publish', 'post_title' => $label . str_repeat( 'ø', 85 ),
	'meta_input' => array( '_ef_start_local' => '2027-01-15 00:00:00', '_ef_end_local' => '2027-01-16 23:59:59', '_ef_all_day' => '1' ),
) );
$full = Event_Feed_Calendar::calendar_ics();
verify_calendar( false !== strpos( $full, 'DTEND;VALUE=DATE:20270117' ) && false !== strpos( $full, $uid[0] ), 'manual all-day event with exclusive end alongside import' );
verify_calendar( max( array_map( 'strlen', explode( "\r\n", $full ) ) ) <= 75 && preg_match( '//u', $full ) && "END:VCALENDAR\r\n" === substr( $full, -15 ), 'UTF-8 folding and final CRLF' );
wp_update_post( array( 'ID' => $manual, 'post_password' => 'test' ) );
$withdrawal = str_replace( array( '120000Z', 'END:VEVENT' ), array( '130000Z', "STATUS:CANCELLED\nEND:VEVENT" ), $ics );
Event_Feed_Calendar_Importer::import_content( $withdrawal, $label, '', $settings );
verify_calendar( '' === Event_Feed_Calendar::calendar_ics( $manual ) && '' === Event_Feed_Calendar::calendar_ics( $event ) && false === strpos( Event_Feed_Calendar::calendar_ics(), $label ), 'removed and protected events disappear from both exports' );
verify_calendar( Event_Feed_Calendar_Admin::import_problem( array( 'ok' => false ), 1800 ) && Event_Feed_Calendar_Admin::import_problem( array( 'ok' => true, 't' => time() - 7200 ), 1800 ) && ! Event_Feed_Calendar_Admin::import_problem( array( 'ok' => true, 't' => time() ), 1800 ), 'warn only for failed or overdue runs' );
exit( empty( $GLOBALS['failed'] ) ? 0 : 1 );
