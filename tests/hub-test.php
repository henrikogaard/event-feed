<?php
// Run on a fresh disposable site. Route every message to memory before loading WordPress.
if ( 'cli' !== PHP_SAPI || ! getenv( 'EFC_TEST_WP' ) ) exit( 1 );
define( 'WPLANG', 'nb_NO' );
$_SERVER['SERVER_NAME'] = 'example.test';
$mail = array();
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array(
	'function' => function ( $result, $args ) use ( &$mail ) { $mail[] = $args; return true; },
	'accepted_args' => 2,
);
// Older WordPress versions fix STYLESHEETPATH while booting, before wp-load.php returns.
$GLOBALS['wp_filter']['stylesheet_directory'][10][] = array(
	'function' => static function () { return __DIR__ . '/fixtures'; },
	'accepted_args' => 0,
);
require getenv( 'EFC_TEST_WP' ) . '/wp-load.php';
function hub_check( $ok, $label ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
	if ( ! $ok ) exit( 1 );
}
function hub_post( $mode, $fields = array() ) {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST = $fields + array( 'libreevents_mode' => $mode, 'libreevents_website' => '', '_libreevents_signup' => wp_create_nonce( 'libreevents_signup' ) );
	try {
		do_action( 'admin_post_nopriv_libreevents_alerts' );
	} catch ( RuntimeException $e ) {
		return $e->getMessage();
	} finally {
		$_POST = array();
	}
}
function token_for( $action ) {
	global $mail;
	preg_match( '/#efc-' . $action . '=([a-f0-9.]+)/', end( $mail )['message'], $match );
	return $match[1] ?? '';
}
add_filter( 'wp_redirect', function ( $url ) { throw new RuntimeException( $url ); } );
hub_check( class_exists( 'LibreEvents_Calendar_Hub' ), 'hub registered' );
$settings = LibreEvents_Calendar_Plugin::defaults();
$settings['email_alerts'] = 'enabled';
$settings['filters'] = "walk|Walking|walk\nswim|Swimming|swim";
update_option( LibreEvents_Calendar_Plugin::OPT_SETTINGS, $settings );
$start = time() + 86400;
$id = wp_insert_post( array( 'post_type' => 'libreevents_event', 'post_title' => 'Evening walk', 'post_status' => 'publish',
	'meta_input' => array( '_libreevents_start_ts' => $start, '_libreevents_end_ts' => $start + 3600,
	'_libreevents_start_local' => gmdate( 'Y-m-d H:i:s', $start ), '_libreevents_end_local' => gmdate( 'Y-m-d H:i:s', $start + 3600 ),
	'_libreevents_point' => '58.97,5.73' ),
) );
hub_check( LibreEvents_Calendar_Hub::point( $id ) === array( 58.97, 5.73 ), 'manual coordinates' );
hub_check( ! LibreEvents_Calendar_Hub::coordinates( '91,5' ) && ! LibreEvents_Calendar_Hub::coordinates( '58,??' ), 'invalid coordinates rejected' );
$requests = 0;
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $start, &$requests ) {
	$requests++;
	$body = false !== strpos( $url, 'api.met.no/' )
		? wp_json_encode( array( 'properties' => array( 'timeseries' => array( array( 'time' => gmdate( 'c', $start ), 'data' => array( 'instant' => array( 'details' => array( 'wind_speed' => 8, 'air_temperature' => 6 ) ) ) ) ) ) ) )
		: '<tide><data><waterlevel flag="high" time="' . gmdate( 'c', $start ) . '"/></data></tide>';
	return array( 'response' => array( 'code' => 200 ), 'body' => $body );
}, 10, 3 );
hub_check( ! LibreEvents_Calendar_Hub::conditions( $id ) && 0 === $requests, 'forecasts off by default' );
unset( $settings['enable_conditions'] );
$settings['disable_conditions'] = false;
update_option( LibreEvents_Calendar_Plugin::OPT_SETTINGS, $settings );
hub_check( ! LibreEvents_Calendar_Hub::conditions( $id ) && 0 === $requests, 'legacy defaults do not opt in to forecasts' );
$settings['enable_conditions'] = true;
update_option( LibreEvents_Calendar_Plugin::OPT_SETTINGS, $settings );
$lines = LibreEvents_Calendar_Hub::conditions( $id );
hub_check( 2 === count( $lines ) && false !== strpos( $lines['MET Norway'], '8 m/s' ) && false !== strpos( $lines['Kartverket'], 'Flo' ), 'forecast and tide at event time' );
hub_check( LibreEvents_Calendar_Hub::conditions( $id ) === $lines && 2 === $requests, 'provider responses cached' );
$settings['enable_conditions'] = false;
update_option( LibreEvents_Calendar_Plugin::OPT_SETTINGS, $settings );
hub_check( ! LibreEvents_Calendar_Hub::conditions( $id ) && 2 === $requests, 'opting out also hides cached forecasts' );
$settings['enable_conditions'] = true;
$settings['archive_view'] = 'list';
$settings['notice_title'] = 'Regular activities';
$settings['notice_times'] = "Wednesday|18.00\nSunday|11.00";
$settings['notice_text'] = 'Schedule subject to confirmation.';
$settings['notice_art'] = 'diving';
update_option( LibreEvents_Calendar_Plugin::OPT_SETTINGS, $settings );
function hub_render( $view ) {
	global $post;
	ob_start();
	require LIBREEVENTS_CALENDAR_PATH . 'templates/' . $view . '.php';
	return ob_get_clean();
}
$post = get_post( $id );
$single = hub_render( 'participate' );
hub_check( false !== strpos( $single, 'efc-rsvp' ) && false !== strpos( $single, 'wa.me/' ) && false !== strpos( $single, 'fb-messenger://' ), 'upcoming participation and sharing' );
$archive = hub_render( 'archive' );
hub_check( false !== strpos( $archive, 'efc-feature' ) && false !== strpos( $archive, 'data-points=' ) && false !== strpos( $archive, 'Følg aktiviteter' ) && false !== strpos( $archive, 'name="frequency"' ), 'featured event, map and follow panel' );
hub_check( false === strpos( $archive . $single, 'visitor@example.test' ), 'private guest email kept out of public markup' );
hub_check( false !== strpos( $archive, 'efc-channels' ) && false !== strpos( $archive, '<select name="efkind"' ), 'compact follow menu and activity picker' );
// GET submissions discard the action's query, so both forms must carry the archive route.
foreach ( array( 'post_type' => 'libreevents_event', 'libreevents_event_cat' => 'open-water' ) as $key => $value ) {
	$route = static function () use ( $key, $value ) {
		return add_query_arg( $key, $value, home_url( '/' ) );
	};
	add_filter( 'post_type_archive_link', $route );
	$plain = hub_render( 'archive' );
	remove_filter( 'post_type_archive_link', $route );
	foreach ( array( 'efc-search', 'efc-kinds' ) as $form ) {
		preg_match( '~<form class="' . $form . '".*?</form>~s', $plain, $match );
		$field = 'type="hidden" name="' . $key . '" value="' . $value . '"';
		hub_check( 1 === substr_count( $match[0] ?? '', $field ), "$form preserves $key on plain permalinks" );
	}
}
$guest = array( 'event' => $id, 'libreevents_email' => 'visitor@example.test' );
$cache = wp_using_ext_object_cache( true );
hub_post( 'rsvp', $guest );
$confirm = token_for( 'attend' );
$leave = token_for( 'leave' );
hub_check( $confirm && $leave && ! LibreEvents_Calendar_Hub::guests( $id ), 'RSVP needs confirmation' );
$booking = $id . '_' . explode( '.', $confirm )[1];
hub_check( get_option( 'libreevents_booking_ref_' . $booking ), 'pending RSVP tracked for external cache cleanup' );
hub_post( 'attend', array( 'libreevents_code' => $confirm ) );
hub_check( ! get_option( 'libreevents_booking_ref_' . $booking ), 'confirmed RSVP clears pending reference' );
wp_using_ext_object_cache( $cache );
hub_post( 'attend', array( 'libreevents_code' => $confirm ) );
hub_check( count( LibreEvents_Calendar_Hub::guests( $id ) ) === 1, 'idempotent RSVP' );
$post = get_post( $id );
hub_check( false === strpos( hub_render( 'participate' ), $guest['libreevents_email'] ), 'guest address hidden after confirmation' );
ob_start();
LibreEvents_Calendar_Admin::render_meta_box( $post );
hub_check( false === strpos( ob_get_clean(), $guest['libreevents_email'] ), 'guest list hidden from non-admins' );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
ob_start();
LibreEvents_Calendar_Admin::render_meta_box( $post );
hub_check( false !== strpos( ob_get_clean(), $guest['libreevents_email'] ), 'admin sees confirmed guest' );
wp_set_current_user( 0 );
hub_post( 'leave', array( 'libreevents_code' => $leave ) );
hub_check( ! LibreEvents_Calendar_Hub::guests( $id ), 'private withdrawal' );
foreach ( array( 'instant' => 'walk', 'weekly' => 'walk', 'other' => 'swim' ) as $person => $kind ) {
	$_SERVER['REMOTE_ADDR'] = '192.0.2.' . count( $mail );
	hub_post( 'signup', array( 'libreevents_email' => $person . '@example.test', 'kinds' => array( $kind ),
		'frequency' => 'weekly' === $person ? 'weekly' : 'instant', 'changes' => 'instant' === $person, 'remind' => 'instant' === $person ) );
	hub_post( 'confirm', array( 'libreevents_code' => token_for( 'confirm' ) ) );
}
$mail = array();
LibreEvents_Calendar_Bulletins::tick();
LibreEvents_Calendar_Bulletins::tick();
hub_check( 1 === count( $mail ) && 'instant@example.test' === $mail[0]['to'] && token_for( 'unsubscribe' ), '24-hour reminder once for opted-in subscriber' );
$mail = array();
LibreEvents_Calendar_Bulletins::weekly();
hub_check( 1 === count( $mail ) && 'weekly@example.test' === $mail[0]['to'] && token_for( 'unsubscribe' ), 'weekly digest respects activity type' );
LibreEvents_Calendar_Bulletins::weekly();
hub_check( 1 === count( $mail ), 'no duplicate digest' );
$mail = array();
wp_update_post( array( 'ID' => $id, 'post_title' => 'Evening walk' ) );
LibreEvents_Calendar_Bulletins::changed( $id );
hub_check( ! $mail, 'unchanged event silent' );
wp_update_post( array( 'ID' => $id, 'post_title' => 'Evening walk updated' ) );
LibreEvents_Calendar_Bulletins::changed( $id );
hub_check( 1 === count( $mail ) && 'instant@example.test' === $mail[0]['to'], 'material change sent only to opted-in address' );
wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
LibreEvents_Calendar_Bulletins::changed( $id );
hub_check( 2 === count( $mail ) && token_for( 'unsubscribe' ), 'withdrawal notification' );
$cache = wp_using_ext_object_cache( true );
hub_post( 'rsvp', $guest );
hub_check( 2 === count( $mail ), 'no signup on unpublished event' );

$archive = hub_render( 'archive' );
hub_check( false !== strpos( $archive, 'efc-diving' ) && false === strpos( $archive, 'efc-feature' ) && false === strpos( $archive, 'data-points=' ), 'schedule when empty with no unpublished map entries' );
hub_check( false !== strpos( $archive, 'efc-notify' ), 'notification action in empty list' );
$past = wp_insert_post( array( 'post_type' => 'libreevents_event', 'post_status' => 'publish', 'post_title' => 'Past walk',
	'meta_input' => array( '_libreevents_start_ts' => time() - 1800, '_libreevents_end_ts' => time() - 1200 ) ) );
$image = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'Walk photo', 'post_status' => 'inherit' ), 'walk.jpg', $past );
update_post_meta( $past, '_libreevents_gallery', $image );
$post = get_post( $past );
$single = hub_render( 'participate' );
hub_check( false !== strpos( $single, 'walk.jpg' ) && false === strpos( $single, 'efc-rsvp' ), 'completed event gallery replaces RSVP' );
$future = wp_insert_post( array( 'post_type' => 'libreevents_event', 'post_status' => 'publish', 'post_title' => 'New walk',
	'meta_input' => array( '_libreevents_start_ts' => $start, '_libreevents_end_ts' => $start + 600 ) ) );
$mail = array();
LibreEvents_Calendar_Alerts::deliver( $future );
hub_check( 1 === count( $mail ) && 'instant@example.test' === $mail[0]['to'], 'weekly and unrelated subscribers skipped on publication' );
$mail = array();
wp_update_post( array( 'ID' => $future, 'meta_input' => array( '_libreevents_start_ts' => time() - 60 ) ) );
LibreEvents_Calendar_Bulletins::changed( $future );
hub_check( 1 === count( $mail ), 'event moved earlier still sends change after revised start' );

$feed = uniqid();
$calendar = static function ( $names, $revision, $partial = false ) use ( $feed ) {
	$ics = "BEGIN:VCALENDAR\nVERSION:2.0\nX-EFC-SNAPSHOT:$revision\n";
	if ( $partial ) $ics .= "X-EFC-PARTIAL:TRUE\n";
	foreach ( $names as $name ) {
		$when = gmdate( 'Ymd', time() + ( 'old' === $name ? -2 : 2 ) * DAY_IN_SECONDS );
		$ics .= "BEGIN:VEVENT\nUID:$feed-$name\nDTSTART:{$when}T120000Z\nSUMMARY:Walk $name\nEND:VEVENT\n";
	}
	return $ics . 'END:VCALENDAR';
};
$import = static function ( $names, $revision, $partial = false ) use ( $feed, $calendar, $settings ) {
	return LibreEvents_Calendar_Importer::import_content( $calendar( $names, $revision, $partial ), $feed, '', $settings );
};
$import( array( 'old', 'current', 'other' ), 1 );
$ids = get_option( LibreEvents_Calendar_Importer::OPT_STATE )[ $feed ]['posts'];
foreach ( $ids as $entry ) {
	LibreEvents_Calendar_Alerts::deliver( $entry );
	$by_name[ get_the_title( $entry ) ] = $entry;
}
$old_event = $by_name['Walk old'];
$current = $by_name['Walk current'];
$mail = array();
foreach ( array( 2, 3 ) as $revision ) $import( array( 'other' ), $revision, true );
LibreEvents_Calendar_Bulletins::changed( $current );
hub_check( 'publish' === get_post_status( $current ) && ! $mail, 'partial feeds never withdraw or send false cancellations' );
$import( array( 'other' ), 4 );
$import( array( 'other' ), 4 );
hub_check( 'publish' === get_post_status( $current ), 'same cached snapshot is one omission' );
$import( array( 'other', 'current' ), 5 );
$import( array( 'other' ), 6 );
hub_check( 'publish' === get_post_status( $current ), 'reappearance resets absence' );
$import( array( 'other' ), 7 );
LibreEvents_Calendar_Bulletins::changed( $current );
hub_check( 'draft' === get_post_status( $current ) && 1 === count( $mail ), 'two distinct complete omissions cause one withdrawal notice' );
hub_check( 'publish' === get_post_status( $old_event ), 'completed history survives repeated omissions' );
$cancelled = str_replace( 'SUMMARY:Walk old', "STATUS:CANCELLED\nSUMMARY:Walk old", $calendar( array( 'old', 'other' ), 8 ) );
LibreEvents_Calendar_Importer::import_content( $cancelled, $feed, '', $settings );
hub_check( 'draft' === get_post_status( $old_event ), 'explicit cancellation of retained occurrence respected' );
$hash = hash_hmac( 'sha256', 'instant@example.test', get_option( 'libreevents_alert_key' ) );
delete_transient( 'libreevents_cooldown_' . $hash );
hub_post( 'signup', array( 'libreevents_email' => 'instant@example.test', 'libreevents_preferences' => '1', 'frequency' => 'weekly' ) );
hub_check( token_for( 'confirm' ) && 'instant' === get_option( LibreEvents_Calendar_Alerts::PREFIX . $hash )['prefs']['frequency'], 'pending preference change does not affect delivery' );
hub_post( 'confirm', array( 'libreevents_code' => token_for( 'confirm' ) ) );
hub_check( 'weekly' === get_option( LibreEvents_Calendar_Alerts::PREFIX . $hash )['prefs']['frequency'], 'verified preference change applies' );

// Only an explicit editor choice on an event created in this calendar can open a waiting list.
$admin_id = get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID;
$editor = static function ( $id ) {
	ob_start();
	LibreEvents_Calendar_Admin::render_meta_box( get_post( $id ) );
	return ob_get_clean();
};
$save_waitlist = static function ( $id, $value, $extra = array() ) use ( $start ) {
	$_POST = $extra + array( '_libreevents_nonce' => wp_create_nonce( 'libreevents_event_details' ), 'libreevents_waitlist' => $value,
		'libreevents_sd' => gmdate( 'Y-m-d', $start ), 'libreevents_st' => gmdate( 'H:i', $start ) );
	LibreEvents_Calendar_Admin::save_meta_box( $id, get_post( $id ) );
	$_POST = array();
};
wp_set_current_user( $admin_id );
$imported = $by_name['Walk other'];
hub_check( LibreEvents_Calendar_Hub::can_join( $imported ) && false === strpos( $editor( $imported ), 'name="libreevents_waitlist"' ),
	'ordinary imported events retain RSVPs without a waiting list control' );
$save_waitlist( $imported, '1' );
hub_check( LibreEvents_Calendar_Hub::can_join( $imported ) && '1' !== get_post_meta( $imported, '_libreevents_waitlist', true ),
	'a forced checkbox cannot opt an import in' );
wp_update_post( array( 'ID' => $imported, 'post_title' => 'Walk other FULLBOOKET' ) );
hub_check( '' === LibreEvents_Calendar_Hub::registration_mode( $imported ), 'full imported events cannot take local bookings' );
foreach ( array( '_libreevents_feed' => 'manual', '_libreevents_migrated_from' => 12, '_libreevents_key' => 'legacy|abc' ) as $key => $value ) {
	$external = wp_insert_post( array( 'post_type' => 'libreevents_event', 'post_title' => 'Trip FULLBOOKET', 'post_status' => 'publish',
		'meta_input' => array( '_libreevents_start_ts' => $start, $key => $value, '_libreevents_waitlist' => '1' ) ) );
	hub_check( '' === LibreEvents_Calendar_Hub::registration_mode( $external ) && ! LibreEvents_Calendar_Hub::can_enable_waitlist( $external ),
		"$key prevents even a stored waiting list flag from taking effect" );
}
wp_set_current_user( 0 );
$_SERVER['REMOTE_ADDR'] = '192.0.2.123';
$trip = wp_insert_post( array( 'post_type' => 'libreevents_event', 'post_title' => 'Tur – ikke fullbooket', 'post_status' => 'publish',
	'meta_input' => array( '_libreevents_start_ts' => $start, '_libreevents_end_ts' => $start + 3600,
		'_libreevents_start_local' => gmdate( 'Y-m-d H:i:s', $start ), '_libreevents_end_local' => gmdate( 'Y-m-d H:i:s', $start + 3600 ) ),
) );
$attendee = array( 'event' => $trip, 'libreevents_email' => 'attendee@example.test' );
$first = array( 'event' => $trip, 'libreevents_email' => 'first@example.test' );
$second = array( 'event' => $trip, 'libreevents_email' => 'second@example.test' );
hub_check( LibreEvents_Calendar_Hub::can_join( $trip ), 'a negated marker keeps ordinary RSVP open' );
hub_post( 'rsvp', $attendee );
$withdraw = token_for( 'leave' );
hub_post( 'attend', array( 'libreevents_code' => token_for( 'attend' ) ) );
hub_post( 'rsvp', array( 'event' => $trip, 'libreevents_email' => 'pending@example.test' ) );
$old_link = token_for( 'attend' );
wp_update_post( array( 'ID' => $trip, 'post_title' => 'Tur FULLBOOKET' ) );
$post = get_post( $trip );
hub_check( '' === LibreEvents_Calendar_Hub::registration_mode( $trip ) && false === strpos( hub_render( 'participate' ), 'id="efc-rsvp"' ),
	'FULLBOOKET alone closes registration without a waiting list' );
$save_waitlist( $trip, '1' );
hub_check( '' === LibreEvents_Calendar_Hub::registration_mode( $trip ), 'visitors cannot change availability' );
wp_set_current_user( $admin_id );
$box = $editor( $trip );
hub_check( false !== strpos( $box, 'for="libreevents_waitlist">Venteliste' ) && ! preg_match( '/name="libreevents_waitlist" value="1"\s+checked/', $box ),
	'local editor has an unchecked Venteliste option by default' );
$save_waitlist( $trip, '1', array( '_libreevents_nonce' => 'invalid' ) );
hub_check( '' === LibreEvents_Calendar_Hub::registration_mode( $trip ), 'saving a waiting list requires a valid editor nonce' );
$save_waitlist( $trip, '1' );
hub_check( preg_match( '/name="libreevents_waitlist" value="1"\s+checked/', $editor( $trip ) ), 'authorized waiting list opt-in persists' );
wp_set_current_user( 0 );
$single = hub_render( 'participate' );
$archive = hub_render( 'archive' );
hub_check( 'waitlist' === LibreEvents_Calendar_Hub::registration_mode( $trip ) && ! LibreEvents_Calendar_Hub::can_join( $trip )
	&& false !== strpos( $archive, 'Sett deg på venteliste' ) && false !== strpos( $single, 'Du får ikke reservert plass' )
	&& false !== strpos( $single, 'name="libreevents_mode" value="waitlist"' ) && false === strpos( $single, 'value="rsvp"' ), 'full list and single offer only the waiting list' );
hub_check( false !== strpos( $archive, 'data-wait="Bekreft at du vil stå på ventelisten"' )
	&& false !== strpos( $archive, 'data-unwait="Fjern meg fra ventelisten"' ), 'mail links have separate confirmation and withdrawal buttons' );
$mail = array();
hub_post( 'attend', array( 'libreevents_code' => $old_link ) );
hub_post( 'rsvp', $first );
hub_post( 'waitlist', $first + array( '_libreevents_signup' => 'bad' ) );
hub_post( 'waitlist', $first + array( 'libreevents_website' => 'bot' ) );
hub_post( 'waitlist', $attendee );
hub_check( ! $mail && array( $attendee['libreevents_email'] ) === LibreEvents_Calendar_Hub::guests( $trip )
	&& ! LibreEvents_Calendar_Hub::guests( $trip, true ), 'stale attendance links, forged requests, bots and existing attendees cannot join a full event' );
$result = hub_post( 'waitlist', $first );
$join = token_for( 'wait' );
$withdraw_first = token_for( 'unwait' );
hub_check( $join && $withdraw_first && false !== strpos( $result, 'libreevents_alert=waitrequested' ) && ! token_for( 'attend' )
	&& false !== strpos( end( $mail )['subject'], 'Bekreft at du vil stå på ventelisten' )
	&& false !== strpos( end( $mail )['message'], 'Du får ikke reservert plass' ) && ! LibreEvents_Calendar_Hub::guests( $trip, true ), 'waiting list requires its own email confirmation and withdrawal links' );
$key = $trip . '_' . explode( '.', $join )[1];
hub_check( get_option( 'libreevents_booking_ref_wait_' . $key ), 'waiting list requests tracked with external caching' );
$settings['disable_rsvp'] = true;
update_option( LibreEvents_Calendar_Plugin::OPT_SETTINGS, $settings );
hub_post( 'wait', array( 'libreevents_code' => $join ) );
hub_check( ! LibreEvents_Calendar_Hub::registration_mode( $trip ) && ! LibreEvents_Calendar_Hub::guests( $trip, true ), 'disabling RSVPs also disables waiting confirmations' );
$settings['disable_rsvp'] = false;
update_option( LibreEvents_Calendar_Plugin::OPT_SETTINGS, $settings );
hub_post( 'attend', array( 'libreevents_code' => $join ) );
hub_check( ! LibreEvents_Calendar_Hub::guests( $trip, true ) && 1 === count( LibreEvents_Calendar_Hub::guests( $trip ) ), 'waiting link cannot confirm attendance' );
$result = hub_post( 'wait', array( 'libreevents_code' => $join ) );
hub_post( 'wait', array( 'libreevents_code' => $join ) );
hub_check( false !== strpos( $result, 'libreevents_alert=waitlisted' ) && ! get_option( 'libreevents_booking_ref_wait_' . $key )
	&& array( $first['libreevents_email'] ) === LibreEvents_Calendar_Hub::guests( $trip, true )
	&& ! get_option( LibreEvents_Calendar_Alerts::PREFIX . explode( '.', $join )[1] ), 'one confirmed waiting entry, no email subscription' );
$_GET['libreevents_alert'] = 'waitlisted';
hub_check( false !== strpos( hub_render( 'alerts' ), 'Du har ikke fått plass på aktiviteten.' ), 'confirmation explicitly states no place is reserved' );
unset( $_GET['libreevents_alert'] );
$_SERVER['REMOTE_ADDR'] = '192.0.2.124';
hub_post( 'waitlist', $second );
$join_second = token_for( 'wait' );
hub_post( 'wait', array( 'libreevents_code' => $join_second ) );
hub_check( array( $first['libreevents_email'], $second['libreevents_email'] ) === LibreEvents_Calendar_Hub::guests( $trip, true ), 'waiting list follows confirmation order' );
ob_start();
LibreEvents_Calendar_Admin::render_meta_box( $post );
$public = ob_get_clean() . hub_render( 'participate' ) . hub_render( 'archive' );
hub_check( false === strpos( $public, $first['libreevents_email'] ) && false === strpos( $public, $attendee['libreevents_email'] ), 'participant lists are private' );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
ob_start();
LibreEvents_Calendar_Admin::render_meta_box( $post );
$admin = ob_get_clean();
wp_set_current_user( 0 );
hub_check( false !== strpos( $admin, 'Venteliste (2)' ) && false !== strpos( $admin, 'Bekreftede deltakere (1)' )
	&& false !== strpos( $admin, $first['libreevents_email'] ), 'administrator sees distinct lists and counts' );
hub_post( 'leave', array( 'libreevents_code' => $withdraw ) );
hub_check( ! LibreEvents_Calendar_Hub::guests( $trip ) && 2 === count( LibreEvents_Calendar_Hub::guests( $trip, true ) ), 'old RSVP withdrawal remains valid without automatically filling the vacancy' );
hub_post( 'waitlist', array( 'event' => $trip, 'libreevents_email' => 'late@example.test' ) );
$stale_wait = token_for( 'wait' );
wp_update_post( array( 'ID' => $trip, 'post_title' => 'Tur' ) );
hub_check( 'waitlist' === LibreEvents_Calendar_Hub::registration_mode( $trip ) && ! LibreEvents_Calendar_Hub::can_join( $trip ),
	'an explicit waiting list replaces regular RSVPs even without a title marker' );
wp_set_current_user( $admin_id );
$save_waitlist( $trip, '0' );
wp_set_current_user( 0 );
hub_check( LibreEvents_Calendar_Hub::can_join( $trip ), 'clearing the checkbox on an open event restores ordinary RSVP' );
hub_post( 'wait', array( 'libreevents_code' => $stale_wait ) );
hub_post( 'attend', array( 'libreevents_code' => $stale_wait ) );
hub_check( ! LibreEvents_Calendar_Hub::guests( $trip ) && 2 === count( LibreEvents_Calendar_Hub::guests( $trip, true ) ), 'reopening neither promotes nor accepts stale waiting confirmations' );
$settings['disable_rsvp'] = true;
update_option( LibreEvents_Calendar_Plugin::OPT_SETTINGS, $settings );
$result = hub_post( 'unwait', array( 'libreevents_code' => $withdraw_first ) );
hub_check( ! LibreEvents_Calendar_Hub::registration_mode( $trip ) && false !== strpos( $result, 'libreevents_alert=unwaited' )
	&& array( $second['libreevents_email'] ) === LibreEvents_Calendar_Hub::guests( $trip, true ), 'withdrawal works after reopening and disabling signups' );
$settings['disable_rsvp'] = false;
update_option( LibreEvents_Calendar_Plugin::OPT_SETTINGS, $settings );
delete_transient( 'libreevents_cooldown_' . explode( '.', $join_second )[1] . '_' . $trip );
hub_post( 'rsvp', $second );
hub_post( 'attend', array( 'libreevents_code' => token_for( 'attend' ) ) );
hub_check( ! LibreEvents_Calendar_Hub::guests( $trip, true ) && array( $second['libreevents_email'] ) === LibreEvents_Calendar_Hub::guests( $trip ), 'only a fresh explicit RSVP replaces a waiting entry' );
wp_update_post( array( 'ID' => $trip, 'post_title' => 'Tur fullbooket!' ) );
hub_check( '' === LibreEvents_Calendar_Hub::registration_mode( $trip ), 'case and punctuation variations also close regular RSVPs' );
wp_set_current_user( $admin_id );
$save_waitlist( $trip, '1' );
wp_set_current_user( 0 );
hub_post( 'waitlist', array( 'event' => $trip, 'libreevents_email' => 'cleanup@example.test' ) );
hub_post( 'wait', array( 'libreevents_code' => token_for( 'wait' ) ) );
hub_check( 1 === count( LibreEvents_Calendar_Hub::guests( $trip, true ) ), 'an authorized editor can reopen the waiting list' );
update_post_meta( $trip, '_libreevents_end_ts', time() - 31 * DAY_IN_SECONDS );
LibreEvents_Calendar_Hub::cleanup();
hub_check( ! LibreEvents_Calendar_Hub::guests( $trip ) && ! LibreEvents_Calendar_Hub::guests( $trip, true ), 'scheduled privacy cleanup removes both lists' );

// A Facebook event link takes precedence over a stored setting and any old signup emails.
$_SERVER['REMOTE_ADDR'] = '192.0.2.126';
$facebook = wp_insert_post( array( 'post_type' => 'libreevents_event', 'post_title' => 'External event', 'post_status' => 'publish',
	'post_content' => 'News in https://www.facebook.com/groups/example/', 'meta_input' => array( '_libreevents_start_ts' => $start ) ) );
hub_check( LibreEvents_Calendar_Hub::can_join( $facebook ) && LibreEvents_Calendar_Hub::can_enable_waitlist( $facebook ),
	'a Facebook group in the description is not an event link' );
hub_post( 'rsvp', array( 'event' => $facebook, 'libreevents_email' => 'old-attendee@example.test' ) );
$leave_guest = token_for( 'leave' );
hub_post( 'attend', array( 'libreevents_code' => token_for( 'attend' ) ) );
hub_post( 'rsvp', array( 'event' => $facebook, 'libreevents_email' => 'pending-attendee@example.test' ) );
$pending_guest = token_for( 'attend' );
wp_set_current_user( $admin_id );
$save_waitlist( $facebook, '1' );
wp_set_current_user( 0 );
hub_post( 'waitlist', array( 'event' => $facebook, 'libreevents_email' => 'old-waiter@example.test' ) );
$leave_waiter = token_for( 'unwait' );
hub_post( 'wait', array( 'libreevents_code' => token_for( 'wait' ) ) );
hub_post( 'waitlist', array( 'event' => $facebook, 'libreevents_email' => 'pending-waiter@example.test' ) );
$pending_waiter = token_for( 'wait' );
hub_check( $leave_guest && $leave_waiter && $pending_guest && $pending_waiter, 'both types of legacy links prepared' );
wp_set_current_user( $admin_id );
$save_waitlist( $facebook, '1', array( 'libreevents_url' => 'https://m.facebook.com/events/venue/12345/?ref=example' ) );
hub_check( '1' !== get_post_meta( $facebook, '_libreevents_waitlist', true ) && false === strpos( $editor( $facebook ), 'name="libreevents_waitlist"' ),
	'adding a Facebook URL in the same edit prevents opt-in and hides the control' );
wp_set_current_user( 0 );
$post = get_post( $facebook );
$single = hub_render( 'participate' );
$archive = hub_render( 'archive' );
hub_check( '' === LibreEvents_Calendar_Hub::registration_mode( $facebook ) && false === strpos( $single, 'id="efc-rsvp"' )
	&& false !== strpos( $single, 'Kontakt arrangøren for påmelding.' ) && false !== strpos( $archive, 'https://www.facebook.com/events/12345/' )
	&& false === strpos( $archive, get_permalink( $facebook ) . '#efc-rsvp' ), 'Facebook directs visitors to the organizer in place of local forms' );
$mail = array();
foreach ( array( 'rsvp', 'waitlist' ) as $mode ) {
	$result = hub_post( $mode, array( 'event' => $facebook, 'libreevents_email' => 'stale-form@example.test' ) );
	hub_check( false !== strpos( $result, 'libreevents_alert=invalid' ) && ! $mail, "Facebook rejects stale $mode forms before sending email" );
}
hub_post( 'attend', array( 'libreevents_code' => $pending_guest ) );
hub_post( 'wait', array( 'libreevents_code' => $pending_waiter ) );
hub_check( array( 'old-attendee@example.test' ) === LibreEvents_Calendar_Hub::guests( $facebook )
	&& array( 'old-waiter@example.test' ) === LibreEvents_Calendar_Hub::guests( $facebook, true ), 'Facebook preserves existing records but rejects outstanding confirmations' );
hub_post( 'leave', array( 'libreevents_code' => $leave_guest ) );
hub_post( 'unwait', array( 'libreevents_code' => $leave_waiter ) );
hub_check( ! LibreEvents_Calendar_Hub::guests( $facebook ) && ! LibreEvents_Calendar_Hub::guests( $facebook, true ) && ! $mail,
	'old Facebook withdrawals work without promotions or mail' );
update_post_meta( $facebook, '_libreevents_url', 'https://club.example.test/' );
update_post_meta( $facebook, '_libreevents_waitlist', '1' );
foreach ( array( 'https://www.facebook.com/events/12345/', 'https://facebook.com/share/e/Abc123/', 'https://fb.me/e/Abc123' ) as $link ) {
	wp_update_post( array( 'ID' => $facebook, 'post_title' => 'Full trip FULLBOOKET', 'post_content' => '<a href="' . $link . '">Organizer</a>' ) );
	hub_check( '' === LibreEvents_Calendar_Hub::registration_mode( $facebook ) && LibreEvents_Calendar_Hub::facebook_url( $facebook ),
		"Facebook event link overrides stored opt-in: $link" );
}
wp_update_post( array( 'ID' => $facebook, 'post_title' => 'Imported event', 'post_content' => '' ) );
update_post_meta( $facebook, '_libreevents_waitlist', '0' );
update_post_meta( $facebook, '_libreevents_series', 'fbev-12345' );
hub_check( ! LibreEvents_Calendar_Hub::can_join( $facebook ) && 'https://www.facebook.com/events/12345/' === LibreEvents_Calendar_Hub::facebook_url( $facebook ),
	'Facebook import without an event URL is recognized by its source ID' );
update_post_meta( $facebook, '_libreevents_series', 'e12345@facebook.com' );
hub_check( ! LibreEvents_Calendar_Hub::can_join( $facebook ), 'Facebook calendar UIDs disable regular registration' );
$settings['feeds_raw'] = 'fb https://www.facebook.com/example';
update_option( LibreEvents_Calendar_Plugin::OPT_SETTINGS, $settings );
update_post_meta( $facebook, '_libreevents_series', 'other' );
update_post_meta( $facebook, '_libreevents_feed', LibreEvents_Calendar_Plugin::get_feeds( true )[0]['id'] );
hub_check( ! LibreEvents_Calendar_Hub::can_join( $facebook ) && ! LibreEvents_Calendar_Hub::facebook_url( $facebook ),
	'a Facebook feed blocks local signup without exposing its private source URL' );
LibreEvents_Calendar_Alerts::uninstall();
$stale_key = 'wait_' . $trip . '_' . explode( '.', $stale_wait )[1];
hub_check( ! get_option( 'libreevents_booking_ref_' . $stale_key ) && ! get_transient( 'libreevents_booking_' . $stale_key ), 'uninstall forgets outstanding waiting confirmations in external caches' );
wp_using_ext_object_cache( $cache );
