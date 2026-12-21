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
	$_POST = $fields + array( 'efc_mode' => $mode, 'efc_website' => '', '_efc_signup' => wp_create_nonce( 'efc_signup' ) );
	try {
		do_action( 'admin_post_nopriv_efc_alerts' );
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
hub_check( class_exists( 'Event_Feed_Calendar_Hub' ), 'hub registered' );
$settings = Event_Feed_Calendar_Plugin::defaults();
$settings['email_alerts'] = 'enabled';
$settings['filters'] = "walk|Walking|walk\nswim|Swimming|swim";
update_option( Event_Feed_Calendar_Plugin::OPT_SETTINGS, $settings );
$start = time() + 86400;
$id = wp_insert_post( array( 'post_type' => 'ef_event', 'post_title' => 'Evening walk', 'post_status' => 'publish',
	'meta_input' => array( '_ef_start_ts' => $start, '_ef_end_ts' => $start + 3600,
	'_ef_start_local' => gmdate( 'Y-m-d H:i:s', $start ), '_ef_end_local' => gmdate( 'Y-m-d H:i:s', $start + 3600 ),
	'_efc_point' => '58.97,5.73' ),
) );
hub_check( Event_Feed_Calendar_Hub::point( $id ) === array( 58.97, 5.73 ), 'manual coordinates' );
hub_check( ! Event_Feed_Calendar_Hub::coordinates( '91,5' ) && ! Event_Feed_Calendar_Hub::coordinates( '58,??' ), 'invalid coordinates rejected' );
$requests = 0;
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $start, &$requests ) {
	$requests++;
	$body = false !== strpos( $url, 'api.met.no/' )
		? wp_json_encode( array( 'properties' => array( 'timeseries' => array( array( 'time' => gmdate( 'c', $start ), 'data' => array( 'instant' => array( 'details' => array( 'wind_speed' => 8, 'air_temperature' => 6 ) ) ) ) ) ) ) )
		: '<tide><data><waterlevel flag="high" time="' . gmdate( 'c', $start ) . '"/></data></tide>';
	return array( 'response' => array( 'code' => 200 ), 'body' => $body );
}, 10, 3 );
hub_check( ! Event_Feed_Calendar_Hub::conditions( $id ) && 0 === $requests, 'forecasts off by default' );
unset( $settings['enable_conditions'] );
$settings['disable_conditions'] = false;
update_option( Event_Feed_Calendar_Plugin::OPT_SETTINGS, $settings );
hub_check( ! Event_Feed_Calendar_Hub::conditions( $id ) && 0 === $requests, 'legacy defaults do not opt in to forecasts' );
$settings['enable_conditions'] = true;
update_option( Event_Feed_Calendar_Plugin::OPT_SETTINGS, $settings );
$lines = Event_Feed_Calendar_Hub::conditions( $id );
hub_check( 2 === count( $lines ) && false !== strpos( $lines['MET Norway'], '8 m/s' ) && false !== strpos( $lines['Kartverket'], 'Flo' ), 'forecast and tide at event time' );
hub_check( Event_Feed_Calendar_Hub::conditions( $id ) === $lines && 2 === $requests, 'provider responses cached' );
$settings['enable_conditions'] = false;
update_option( Event_Feed_Calendar_Plugin::OPT_SETTINGS, $settings );
hub_check( ! Event_Feed_Calendar_Hub::conditions( $id ) && 2 === $requests, 'opting out also hides cached forecasts' );
$settings['enable_conditions'] = true;
$settings['archive_view'] = 'list';
$settings['notice_title'] = 'Regular activities';
$settings['notice_times'] = "Wednesday|18.00\nSunday|11.00";
$settings['notice_text'] = 'Schedule subject to confirmation.';
$settings['notice_art'] = 'diving';
update_option( Event_Feed_Calendar_Plugin::OPT_SETTINGS, $settings );
function hub_render( $view ) {
	global $post;
	ob_start();
	require EVENT_FEED_CALENDAR_PATH . 'templates/' . $view . '.php';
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
foreach ( array( 'post_type' => 'ef_event', 'ef_event_cat' => 'open-water' ) as $key => $value ) {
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
$guest = array( 'event' => $id, 'efc_email' => 'visitor@example.test' );
$cache = wp_using_ext_object_cache( true );
hub_post( 'rsvp', $guest );
$confirm = token_for( 'attend' );
$leave = token_for( 'leave' );
hub_check( $confirm && $leave && ! Event_Feed_Calendar_Hub::guests( $id ), 'RSVP needs confirmation' );
$booking = $id . '_' . explode( '.', $confirm )[1];
hub_check( get_option( 'efc_booking_ref_' . $booking ), 'pending RSVP tracked for external cache cleanup' );
hub_post( 'attend', array( 'efc_code' => $confirm ) );
hub_check( ! get_option( 'efc_booking_ref_' . $booking ), 'confirmed RSVP clears pending reference' );
wp_using_ext_object_cache( $cache );
hub_post( 'attend', array( 'efc_code' => $confirm ) );
hub_check( count( Event_Feed_Calendar_Hub::guests( $id ) ) === 1, 'idempotent RSVP' );
$post = get_post( $id );
hub_check( false === strpos( hub_render( 'participate' ), $guest['efc_email'] ), 'guest address hidden after confirmation' );
ob_start();
Event_Feed_Calendar_Admin::render_meta_box( $post );
hub_check( false === strpos( ob_get_clean(), $guest['efc_email'] ), 'guest list hidden from non-admins' );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
ob_start();
Event_Feed_Calendar_Admin::render_meta_box( $post );
hub_check( false !== strpos( ob_get_clean(), $guest['efc_email'] ), 'admin sees confirmed guest' );
wp_set_current_user( 0 );
hub_post( 'leave', array( 'efc_code' => $leave ) );
hub_check( ! Event_Feed_Calendar_Hub::guests( $id ), 'private withdrawal' );
foreach ( array( 'instant' => 'walk', 'weekly' => 'walk', 'other' => 'swim' ) as $person => $kind ) {
	$_SERVER['REMOTE_ADDR'] = '192.0.2.' . count( $mail );
	hub_post( 'signup', array( 'efc_email' => $person . '@example.test', 'kinds' => array( $kind ),
		'frequency' => 'weekly' === $person ? 'weekly' : 'instant', 'changes' => 'instant' === $person, 'remind' => 'instant' === $person ) );
	hub_post( 'confirm', array( 'efc_code' => token_for( 'confirm' ) ) );
}
$mail = array();
Event_Feed_Calendar_Bulletins::tick();
Event_Feed_Calendar_Bulletins::tick();
hub_check( 1 === count( $mail ) && 'instant@example.test' === $mail[0]['to'] && token_for( 'unsubscribe' ), '24-hour reminder once for opted-in subscriber' );
$mail = array();
Event_Feed_Calendar_Bulletins::weekly();
hub_check( 1 === count( $mail ) && 'weekly@example.test' === $mail[0]['to'] && token_for( 'unsubscribe' ), 'weekly digest respects activity type' );
Event_Feed_Calendar_Bulletins::weekly();
hub_check( 1 === count( $mail ), 'no duplicate digest' );
$mail = array();
wp_update_post( array( 'ID' => $id, 'post_title' => 'Evening walk' ) );
Event_Feed_Calendar_Bulletins::changed( $id );
hub_check( ! $mail, 'unchanged event silent' );
wp_update_post( array( 'ID' => $id, 'post_title' => 'Evening walk updated' ) );
Event_Feed_Calendar_Bulletins::changed( $id );
hub_check( 1 === count( $mail ) && 'instant@example.test' === $mail[0]['to'], 'material change sent only to opted-in address' );
wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) );
Event_Feed_Calendar_Bulletins::changed( $id );
hub_check( 2 === count( $mail ) && token_for( 'unsubscribe' ), 'withdrawal notification' );
$cache = wp_using_ext_object_cache( true );
hub_post( 'rsvp', $guest );
hub_check( 2 === count( $mail ), 'no signup on unpublished event' );

$archive = hub_render( 'archive' );
hub_check( false !== strpos( $archive, 'efc-diving' ) && false === strpos( $archive, 'efc-feature' ) && false === strpos( $archive, 'data-points=' ), 'schedule when empty with no unpublished map entries' );
hub_check( false !== strpos( $archive, 'efc-notify' ), 'notification action in empty list' );
$past = wp_insert_post( array( 'post_type' => 'ef_event', 'post_status' => 'publish', 'post_title' => 'Past walk',
	'meta_input' => array( '_ef_start_ts' => time() - 1800, '_ef_end_ts' => time() - 1200 ) ) );
$image = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => 'Walk photo', 'post_status' => 'inherit' ), 'walk.jpg', $past );
update_post_meta( $past, '_efc_gallery', $image );
$post = get_post( $past );
$single = hub_render( 'participate' );
hub_check( false !== strpos( $single, 'walk.jpg' ) && false === strpos( $single, 'efc-rsvp' ), 'completed event gallery replaces RSVP' );
$future = wp_insert_post( array( 'post_type' => 'ef_event', 'post_status' => 'publish', 'post_title' => 'New walk',
	'meta_input' => array( '_ef_start_ts' => $start, '_ef_end_ts' => $start + 600 ) ) );
$mail = array();
Event_Feed_Calendar_Alerts::deliver( $future );
hub_check( 1 === count( $mail ) && 'instant@example.test' === $mail[0]['to'], 'weekly and unrelated subscribers skipped on publication' );
$mail = array();
wp_update_post( array( 'ID' => $future, 'meta_input' => array( '_ef_start_ts' => time() - 60 ) ) );
Event_Feed_Calendar_Bulletins::changed( $future );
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
	return Event_Feed_Calendar_Importer::import_content( $calendar( $names, $revision, $partial ), $feed, '', $settings );
};
$import( array( 'old', 'current', 'other' ), 1 );
$ids = get_option( Event_Feed_Calendar_Importer::OPT_STATE )[ $feed ]['posts'];
foreach ( $ids as $entry ) {
	Event_Feed_Calendar_Alerts::deliver( $entry );
	$by_name[ get_the_title( $entry ) ] = $entry;
}
$old_event = $by_name['Walk old'];
$current = $by_name['Walk current'];
$mail = array();
foreach ( array( 2, 3 ) as $revision ) $import( array( 'other' ), $revision, true );
Event_Feed_Calendar_Bulletins::changed( $current );
hub_check( 'publish' === get_post_status( $current ) && ! $mail, 'partial feeds never withdraw or send false cancellations' );
$import( array( 'other' ), 4 );
$import( array( 'other' ), 4 );
hub_check( 'publish' === get_post_status( $current ), 'same cached snapshot is one omission' );
$import( array( 'other', 'current' ), 5 );
$import( array( 'other' ), 6 );
hub_check( 'publish' === get_post_status( $current ), 'reappearance resets absence' );
$import( array( 'other' ), 7 );
Event_Feed_Calendar_Bulletins::changed( $current );
hub_check( 'draft' === get_post_status( $current ) && 1 === count( $mail ), 'two distinct complete omissions cause one withdrawal notice' );
hub_check( 'publish' === get_post_status( $old_event ), 'completed history survives repeated omissions' );
$cancelled = str_replace( 'SUMMARY:Walk old', "STATUS:CANCELLED\nSUMMARY:Walk old", $calendar( array( 'old', 'other' ), 8 ) );
Event_Feed_Calendar_Importer::import_content( $cancelled, $feed, '', $settings );
hub_check( 'draft' === get_post_status( $old_event ), 'explicit cancellation of retained occurrence respected' );
$hash = hash_hmac( 'sha256', 'instant@example.test', get_option( 'efc_alert_key' ) );
delete_transient( 'efc_cooldown_' . $hash );
hub_post( 'signup', array( 'efc_email' => 'instant@example.test', 'efc_preferences' => '1', 'frequency' => 'weekly' ) );
hub_check( token_for( 'confirm' ) && 'instant' === get_option( Event_Feed_Calendar_Alerts::PREFIX . $hash )['prefs']['frequency'], 'pending preference change does not affect delivery' );
hub_post( 'confirm', array( 'efc_code' => token_for( 'confirm' ) ) );
hub_check( 'weekly' === get_option( Event_Feed_Calendar_Alerts::PREFIX . $hash )['prefs']['frequency'], 'verified preference change applies' );

// An import can close or reopen an event after a visitor saw the form or requested an email.
$_SERVER['REMOTE_ADDR'] = '192.0.2.123';
$trip = wp_insert_post( array( 'post_type' => 'ef_event', 'post_title' => 'Tur – ikke fullbooket', 'post_status' => 'publish',
	'meta_input' => array( '_ef_start_ts' => $start, '_ef_end_ts' => $start + 3600,
		'_ef_start_local' => gmdate( 'Y-m-d H:i:s', $start ), '_ef_end_local' => gmdate( 'Y-m-d H:i:s', $start + 3600 ) ),
) );
$attendee = array( 'event' => $trip, 'efc_email' => 'attendee@example.test' );
$first = array( 'event' => $trip, 'efc_email' => 'first@example.test' );
$second = array( 'event' => $trip, 'efc_email' => 'second@example.test' );
hub_check( Event_Feed_Calendar_Hub::can_join( $trip ), 'a negated marker keeps ordinary RSVP open' );
hub_post( 'rsvp', $attendee );
$withdraw = token_for( 'leave' );
hub_post( 'attend', array( 'efc_code' => token_for( 'attend' ) ) );
hub_post( 'rsvp', array( 'event' => $trip, 'efc_email' => 'pending@example.test' ) );
$old_link = token_for( 'attend' );
wp_update_post( array( 'ID' => $trip, 'post_title' => 'Tur FULLBOOKET' ) );
$post = get_post( $trip );
$single = hub_render( 'participate' );
$archive = hub_render( 'archive' );
hub_check( 'waitlist' === Event_Feed_Calendar_Hub::registration_mode( $trip ) && ! Event_Feed_Calendar_Hub::can_join( $trip )
	&& false !== strpos( $archive, 'Sett deg på venteliste' ) && false !== strpos( $single, 'Du får ikke reservert plass' )
	&& false !== strpos( $single, 'name="efc_mode" value="waitlist"' ) && false === strpos( $single, 'value="rsvp"' ), 'full list and single offer only the waiting list' );
hub_check( false !== strpos( $archive, 'data-wait="Bekreft at du vil stå på ventelisten"' )
	&& false !== strpos( $archive, 'data-unwait="Fjern meg fra ventelisten"' ), 'mail links have separate confirmation and withdrawal buttons' );
$mail = array();
hub_post( 'attend', array( 'efc_code' => $old_link ) );
hub_post( 'rsvp', $first );
hub_post( 'waitlist', $first + array( '_efc_signup' => 'bad' ) );
hub_post( 'waitlist', $first + array( 'efc_website' => 'bot' ) );
hub_post( 'waitlist', $attendee );
hub_check( ! $mail && array( $attendee['efc_email'] ) === Event_Feed_Calendar_Hub::guests( $trip )
	&& ! Event_Feed_Calendar_Hub::guests( $trip, true ), 'stale attendance links, forged requests, bots and existing attendees cannot join a full event' );
$result = hub_post( 'waitlist', $first );
$join = token_for( 'wait' );
$withdraw_first = token_for( 'unwait' );
hub_check( $join && $withdraw_first && false !== strpos( $result, 'efc_alert=waitrequested' ) && ! token_for( 'attend' )
	&& false !== strpos( end( $mail )['subject'], 'Bekreft at du vil stå på ventelisten' )
	&& false !== strpos( end( $mail )['message'], 'Du får ikke reservert plass' ) && ! Event_Feed_Calendar_Hub::guests( $trip, true ), 'waiting list requires its own email confirmation and withdrawal links' );
$key = $trip . '_' . explode( '.', $join )[1];
hub_check( get_option( 'efc_booking_ref_wait_' . $key ), 'waiting list requests tracked with external caching' );
$settings['disable_rsvp'] = true;
update_option( Event_Feed_Calendar_Plugin::OPT_SETTINGS, $settings );
hub_post( 'wait', array( 'efc_code' => $join ) );
hub_check( ! Event_Feed_Calendar_Hub::registration_mode( $trip ) && ! Event_Feed_Calendar_Hub::guests( $trip, true ), 'disabling RSVPs also disables waiting confirmations' );
$settings['disable_rsvp'] = false;
update_option( Event_Feed_Calendar_Plugin::OPT_SETTINGS, $settings );
hub_post( 'attend', array( 'efc_code' => $join ) );
hub_check( ! Event_Feed_Calendar_Hub::guests( $trip, true ) && 1 === count( Event_Feed_Calendar_Hub::guests( $trip ) ), 'waiting link cannot confirm attendance' );
$result = hub_post( 'wait', array( 'efc_code' => $join ) );
hub_post( 'wait', array( 'efc_code' => $join ) );
hub_check( false !== strpos( $result, 'efc_alert=waitlisted' ) && ! get_option( 'efc_booking_ref_wait_' . $key )
	&& array( $first['efc_email'] ) === Event_Feed_Calendar_Hub::guests( $trip, true )
	&& ! get_option( Event_Feed_Calendar_Alerts::PREFIX . explode( '.', $join )[1] ), 'one confirmed waiting entry, no email subscription' );
$_GET['efc_alert'] = 'waitlisted';
hub_check( false !== strpos( hub_render( 'alerts' ), 'Du har ikke fått plass på aktiviteten.' ), 'confirmation explicitly states no place is reserved' );
unset( $_GET['efc_alert'] );
$_SERVER['REMOTE_ADDR'] = '192.0.2.124';
hub_post( 'waitlist', $second );
$join_second = token_for( 'wait' );
hub_post( 'wait', array( 'efc_code' => $join_second ) );
hub_check( array( $first['efc_email'], $second['efc_email'] ) === Event_Feed_Calendar_Hub::guests( $trip, true ), 'waiting list follows confirmation order' );
ob_start();
Event_Feed_Calendar_Admin::render_meta_box( $post );
$public = ob_get_clean() . hub_render( 'participate' ) . hub_render( 'archive' );
hub_check( false === strpos( $public, $first['efc_email'] ) && false === strpos( $public, $attendee['efc_email'] ), 'participant lists are private' );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
ob_start();
Event_Feed_Calendar_Admin::render_meta_box( $post );
$admin = ob_get_clean();
wp_set_current_user( 0 );
hub_check( false !== strpos( $admin, 'Venteliste (2)' ) && false !== strpos( $admin, 'Bekreftede deltakere (1)' )
	&& false !== strpos( $admin, $first['efc_email'] ), 'administrator sees distinct lists and counts' );
hub_post( 'leave', array( 'efc_code' => $withdraw ) );
hub_check( ! Event_Feed_Calendar_Hub::guests( $trip ) && 2 === count( Event_Feed_Calendar_Hub::guests( $trip, true ) ), 'old RSVP withdrawal remains valid without automatically filling the vacancy' );
hub_post( 'waitlist', array( 'event' => $trip, 'efc_email' => 'late@example.test' ) );
$stale_wait = token_for( 'wait' );
wp_update_post( array( 'ID' => $trip, 'post_title' => 'Tur' ) );
hub_post( 'wait', array( 'efc_code' => $stale_wait ) );
hub_post( 'attend', array( 'efc_code' => $stale_wait ) );
hub_check( ! Event_Feed_Calendar_Hub::guests( $trip ) && 2 === count( Event_Feed_Calendar_Hub::guests( $trip, true ) ), 'reopening neither promotes nor accepts stale waiting confirmations' );
$settings['disable_rsvp'] = true;
update_option( Event_Feed_Calendar_Plugin::OPT_SETTINGS, $settings );
$result = hub_post( 'unwait', array( 'efc_code' => $withdraw_first ) );
hub_check( ! Event_Feed_Calendar_Hub::registration_mode( $trip ) && false !== strpos( $result, 'efc_alert=unwaited' )
	&& array( $second['efc_email'] ) === Event_Feed_Calendar_Hub::guests( $trip, true ), 'withdrawal works after reopening and disabling signups' );
$settings['disable_rsvp'] = false;
update_option( Event_Feed_Calendar_Plugin::OPT_SETTINGS, $settings );
delete_transient( 'efc_cooldown_' . explode( '.', $join_second )[1] . '_' . $trip );
hub_post( 'rsvp', $second );
hub_post( 'attend', array( 'efc_code' => token_for( 'attend' ) ) );
hub_check( ! Event_Feed_Calendar_Hub::guests( $trip, true ) && array( $second['efc_email'] ) === Event_Feed_Calendar_Hub::guests( $trip ), 'only a fresh explicit RSVP replaces a waiting entry' );
wp_update_post( array( 'ID' => $trip, 'post_title' => 'Tur fullbooket!' ) );
hub_post( 'waitlist', array( 'event' => $trip, 'efc_email' => 'cleanup@example.test' ) );
hub_post( 'wait', array( 'efc_code' => token_for( 'wait' ) ) );
hub_check( 1 === count( Event_Feed_Calendar_Hub::guests( $trip, true ) ), 'case and punctuation variations work' );
update_post_meta( $trip, '_ef_end_ts', time() - 31 * DAY_IN_SECONDS );
Event_Feed_Calendar_Hub::cleanup();
hub_check( ! Event_Feed_Calendar_Hub::guests( $trip ) && ! Event_Feed_Calendar_Hub::guests( $trip, true ), 'scheduled privacy cleanup removes both lists' );
Event_Feed_Calendar_Alerts::uninstall();
$stale_key = 'wait_' . $trip . '_' . explode( '.', $stale_wait )[1];
hub_check( ! get_option( 'efc_booking_ref_' . $stale_key ) && ! get_transient( 'efc_booking_' . $stale_key ), 'uninstall forgets outstanding waiting confirmations in external caches' );
wp_using_ext_object_cache( $cache );
