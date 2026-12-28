<?php
// EFC_TEST_WP=/path/to/disposable/wordpress php tests/calendar-edits-test.php (either edition).
if ( 'cli' !== PHP_SAPI || ! getenv( 'EFC_TEST_WP' ) ) {
	exit( 1 );
}
define( 'WP_ADMIN', true );
define( 'WPLANG', 'nb_NO' );
require getenv( 'EFC_TEST_WP' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';

function check_edit( $ok, $message ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $message . "\n";
	if ( ! $ok ) {
		$GLOBALS['failed'] = true;
	}
}

update_option( 'timezone_string', 'Europe/Oslo' );
$day = new DateTimeImmutable( '+7 days', wp_timezone() );
$d = $day->format( 'Ymd' );
$start = $day->format( 'Y-m-d' );
$end = $day->modify( '+3 days' )->format( 'Y-m-d' );
$settings = LibreEvents_Calendar_Plugin::defaults();
$ics = "BEGIN:VCALENDAR\nVERSION:2.0\nBEGIN:VEVENT\nUID:trip\nSUMMARY:Trip\nDESCRIPTION:Source\n"
	. "DTSTART;TZID=Europe/Oslo:{$d}T120015\nDTEND;TZID=Europe/Oslo:{$d}T150015\n"
	. "URL:https://example.org/\nLOCATION:Dock\nORGANIZER;CN=Club:mailto:club@example.org\nEND:VEVENT\nEND:VCALENDAR";
$changed = str_replace( array( '120015', '150015', 'Trip', 'Source', 'Dock', 'Club', 'https://example.org/' ),
	array( '130000', '160000', 'New title', 'Update', 'Pier', 'New organizer', 'https://example.org/new' ), $ics );
$import = static function ( $feed, $body, $category = 'Trips' ) use ( $settings ) {
	return LibreEvents_Calendar_Importer::import_content( $body, $feed, $category, $settings, 'manual' !== $feed );
};
$event = static function ( $feed ) {
	$posts = get_option( LibreEvents_Calendar_Importer::OPT_STATE )[ $feed ]['posts'];
	return 1 === count( $posts ) ? (int) reset( $posts ) : 0;
};
$save = static function ( $id, $values ) use ( $start, $end ) {
	$_POST = $values + array( '_libreevents_nonce' => wp_create_nonce( 'libreevents_event_details' ), 'libreevents_sd' => $start, 'libreevents_ed' => $end, 'libreevents_allday' => 'on' );
	LibreEvents_Calendar_Admin::save_meta_box( $id, get_post( $id ) );
	$_POST = array();
};
$box = static function ( $id ) {
	ob_start();
	LibreEvents_Calendar_Admin::render_meta_box( get_post( $id ) );
	return ob_get_clean();
};
$dates = static function ( $id ) {
	return array_map( static function ( $key ) use ( $id ) {
		return get_post_meta( $id, $key, true );
	}, LibreEvents_Calendar_Edits::DATES );
};

wp_set_current_user( 1 );
$import( 'main', $ics );
$id = $event( 'main' );
$original = $dates( $id );
$save( $id, array( 'libreevents_ed' => $start, 'libreevents_allday' => '', 'libreevents_st' => '12:00', 'libreevents_et' => '15:00' ) );
check_edit( $original === $dates( $id ) && ! in_array( 'local', LibreEvents_Calendar_Edits::modes( $id ), true ), 'no false locks or rounded seconds on an ordinary save' );
$save( $id, array( 'libreevents_url' => '', 'libreevents_keep' => array( 'post_title' => '1', 'bogus' => '1' ) ) );
$corrected = $dates( $id );
check_edit( '1' === get_post_meta( $id, '_libreevents_all_day', true ) && ! isset( LibreEvents_Calendar_Edits::modes( $id )['bogus'] ), 'date edit and explicit title pin only accept supported fields' );
$markup = $box( $id );
check_edit( false !== strpos( $markup, 'Behold lokale verdier' ) && preg_match( '/name="libreevents_keep\[dates\]" value="1"\s+checked/', $markup ), 'editor shows protected dates in Norwegian' );
$release = array( 'libreevents_kept' => array( 'dates' => '1' ) );
$save( $id, array( '_libreevents_nonce' => 'invalid' ) + $release );
check_edit( 'local' === LibreEvents_Calendar_Edits::modes( $id )['dates'], 'nonce required to release an override' );
wp_set_current_user( 0 );
$save( $id, $release );
check_edit( 'local' === LibreEvents_Calendar_Edits::modes( $id )['dates'] && false === strpos( $box( $id ), 'libreevents_keep[' ), 'no anonymous access to overrides' );
$summary = $import( 'main', $changed );
check_edit( 1 === $summary['updated'] && $event( 'main' ) === $id && $corrected === $dates( $id ), 'moved source keeps one post and all six local date values' );
check_edit( 'Trip' === get_the_title( $id ) && '' === get_post_meta( $id, '_libreevents_url', true ) && 'Update' === get_post_field( 'post_content', $id, 'raw' )
	&& has_term( 'Pier', 'libreevents_venue', $id ), 'pinned title and cleared website survive while description and venue update' );
check_edit( 1 === $import( 'main', $changed )['skipped'], 'same source revision skips the event' );
wp_set_current_user( 1 );
wp_update_post( array( 'ID' => $id, 'post_title' => 'Club trip', 'post_content' => '<iframe src="https://example.org/"></iframe>' ) );
$body = get_post_field( 'post_content', $id, 'raw' );
wp_set_object_terms( $id, 'Local venue', 'libreevents_venue' );
wp_set_object_terms( $id, array(), 'libreevents_organizer' );
wp_set_object_terms( $id, 'Local category', 'libreevents_event_cat' );
$save( $id, $release );
check_edit( 'restore' === LibreEvents_Calendar_Edits::modes( $id )['dates'] && $corrected === $dates( $id ), 'reset waits for the next import' );
wp_set_current_user( 0 );
check_edit( 1 === $import( 'main', $changed )['updated'] && "$start 13:00:00" === get_post_meta( $id, '_libreevents_start_local', true )
	&& 1 === $import( 'main', $changed )['skipped'], 'unchanged source restores dates exactly once' );
check_edit( 'Club trip' === get_the_title( $id ) && $body && $body === get_post_field( 'post_content', $id, 'raw' ), 'cron preserves raw local content and title' );
check_edit( has_term( 'Local venue', 'libreevents_venue', $id ) && ! has_term( '', 'libreevents_organizer', $id ) && ! has_term( 'Trips', 'libreevents_event_cat', $id ), 'separate taxonomy edits and intentional removals survive' );
$import( 'main', str_replace( 'END:VEVENT', "STATUS:CANCELLED\nEND:VEVENT", $changed ) );
check_edit( 'draft' === get_post_status( $id ), 'explicit cancellation still applies' );
$import( 'main', $ics );
check_edit( 'publish' === get_post_status( $id ) && $body === get_post_field( 'post_content', $id, 'raw' ) && $original === $dates( $id ), 'reappearance retains the correction and follows restored dates' );

wp_set_current_user( 1 );
foreach ( array( 'same', 'moved' ) as $feed ) {
	$import( $feed, $ics );
	$legacy = $event( $feed );
	$save( $legacy, array() );
	wp_update_post( array( 'ID' => $legacy, 'post_title' => 'Earlier correction' ) );
	delete_post_meta( $legacy, LibreEvents_Calendar_Edits::META ); // Model 1.3.3 before the first upgraded import.
	if ( 'same' === $feed ) {
		$import( $feed, $ics );
	}
	$import( $feed, $changed );
	check_edit( $event( $feed ) === $legacy && $corrected === $dates( $legacy )
		&& 'Update' === get_post_field( 'post_content', $legacy, 'raw' ), "pre-upgrade multi-day correction survives a $feed first revision" );
	if ( 'same' === $feed ) {
		check_edit( 'Earlier correction' === get_the_title( $legacy ), 'older text correction identified from unchanged revision' );
	}
}
$entities = str_replace( array( 'Trip', 'Dock' ), array( 'Dive & Swim', 'Pier & Dock' ), $ics );
wp_set_current_user( 0 );
$import( 'entities', $entities, 'Trips & dives' );
$entities_id = $event( 'entities' );
delete_post_meta( $entities_id, LibreEvents_Calendar_Edits::META );
$import( 'entities', $entities, 'Trips & dives' );
check_edit( ! in_array( 'local', LibreEvents_Calendar_Edits::modes( $entities_id ), true ), 'unchanged legacy event with escaped entities has no false locks' );
wp_set_current_user( 1 );
$recurring = str_replace( 'END:VEVENT', "RRULE:FREQ=DAILY;COUNT=2
END:VEVENT", $ics );
$import( 'series', $recurring );
$series = array_values( get_option( LibreEvents_Calendar_Importer::OPT_STATE )['series']['posts'] );
wp_update_post( array( 'ID' => $series[0], 'post_title' => 'One correction' ) );
$import( 'series', str_replace( 'Trip', 'New series', $recurring ) );
check_edit( 'One correction' === get_the_title( $series[0] ) && 'New series' === get_the_title( $series[1] ), 'an edit belongs to one occurrence, not the entire series' );
$save( $id, array( 'libreevents_kept' => array( 'libreevents_event_cat' => '1', 'libreevents_venue' => '1' ) ) );
$import( 'main', str_replace( 'LOCATION:Dock', '', $ics ) );
check_edit( ! has_term( '', 'libreevents_venue', $id ) && has_term( 'Trips', 'libreevents_event_cat', $id ) && ! has_term( 'Local category', 'libreevents_event_cat', $id )
	&& ! has_term( '', 'libreevents_organizer', $id ), 'selective reset restores the feed selection including an empty venue' );
$import( 'manual', $ics );
$file = $event( 'manual' );
wp_update_post( array( 'ID' => $file, 'post_title' => 'Local' ) );
$import( 'manual', $changed );
check_edit( 'Local' === get_the_title( $file ) && 'Update' === get_post_field( 'post_content', $file, 'raw' ), 'file re-import keeps the local title' );
$local = wp_insert_post( array( 'post_type' => 'libreevents_event', 'post_title' => 'No source' ) );
check_edit( false === strpos( $box( $local ), 'libreevents_keep[' ), 'local events have no source controls' );
exit( empty( $GLOBALS['failed'] ) ? 0 : 1 );
