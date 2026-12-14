<?php
// Run with PHP CLI against a disposable WordPress site with both plugins active.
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
$settings = EFC_Plugin::defaults();
update_option( EFC_Plugin::OPT_SETTINGS, array( 'feeds_raw' => 'https://example.test/feed.ics', 'interval' => 1800 ) );
wp_clear_scheduled_hook( EFC_Plugin::CRON );
do_action( 'wp_loaded' );
$next = wp_get_scheduled_event( EFC_Plugin::CRON );
verify_calendar( $next && 1800 === $next->interval, 'recover missing scheduled import' );
update_option( EFC_Plugin::OPT_SETTINGS, $settings );
EFC_Plugin::reschedule();
verify_calendar( ! wp_next_scheduled( EFC_Plugin::CRON ), 'no schedule without sources' );
register_post_type( 'tribe_events', array( 'public' => true ) );
foreach ( array( 'EFC_Importer', 'EFI_Importer' ) as $class ) {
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
	$class::import_content( "BEGIN:VCALENDAR\nVERSION:2.0\nEND:VCALENDAR", $id, '', $settings );
	verify_calendar( 'draft' === get_post_status( $post_id ), "$class valid deletion" );
	$class::import_content( str_replace( '120000Z', '130000Z', $ics ), $id, '', $settings );
	verify_calendar( 'publish' === get_post_status( $post_id ), "$class reappearance restores visibility" );
	wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
	$class::import_content( str_replace( 'Original', 'Another edit', $ics ), $id, '', $settings );
	verify_calendar( 'draft' === get_post_status( $post_id ), "$class editor draft stays private" );
}
$day = EFC_Calendar::day_range_ts( '2026-10-25' );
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
	$_GET = array( 'page' => EFC_Admin::SLUG, 'efc_migrate' => 1, '_wpnonce' => wp_create_nonce( 'efc_migrate' ) );
	for ( $batch = 0; $batch < 20 && isset( $_GET['efc_migrate'] ); $batch++ ) {
		$_REQUEST = $_GET;
		try {
			EFC_Admin::maybe_migrate_batch();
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
$recent = EFC_Calendar::list_data( array( 'show_recent' => true, 'search' => 'Sunday dive' ) );
verify_calendar( 3 === count( $recent['rows'] ), 'three recent results when no upcoming matches' );
exit( empty( $GLOBALS['failed'] ) ? 0 : 1 );
