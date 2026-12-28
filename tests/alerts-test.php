<?php
// Disposable WordPress only. Intercept every outbound message, including setup hooks.
if ( 'cli' !== PHP_SAPI || ! getenv( 'EFC_TEST_WP' ) ) {
	exit( 1 );
}
define( 'WPLANG', 'nb_NO' );
$messages = array();
$accept_mail = true;
$GLOBALS['wp_filter']['pre_wp_mail'][PHP_INT_MAX][] = array(
	'function' => function ( $result, $mail ) use ( &$messages, &$accept_mail ) {
		$messages[] = $mail;
		return $accept_mail;
	},
	'accepted_args' => 2,
);
require getenv( 'EFC_TEST_WP' ) . '/wp-load.php';
function check_alert( $ok, $message ) {
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $message . "\n";
	if ( ! $ok ) {
		exit( 1 );
	}
}
function mail_token( $mail, $action ) {
	preg_match( '/#efc-' . $action . '=([a-f0-9.]+)/', $mail['message'], $m );
	return $m[1] ?? '';
}
function test_post( $mode, $value, $nonce = true, $method = 'POST', $website = '' ) {
	$_POST = array(
		'libreevents_mode'    => $mode,
		'libreevents_website' => $website,
		'libreevents_email'   => $value,
		'libreevents_code'    => $value,
		'_libreevents_signup' => $nonce ? wp_create_nonce( 'libreevents_signup' ) : '',
	);
	if ( null === $website ) {
		unset( $_POST['libreevents_website'] );
	}
	$_REQUEST = $_POST;
	$_SERVER['REQUEST_METHOD'] = $method;
	try {
		do_action( 'admin_post_nopriv_libreevents_alerts' );
	} catch ( RuntimeException $redirect ) {
		$_POST = $_REQUEST = array();
		return $redirect->getMessage();
	}
	return '';
}
function set_alerts( $enabled ) {
	$_POST = array( 'libreevents_save_settings' => '1', '_libreevents_nonce' => wp_create_nonce( 'libreevents_settings' ) );
	if ( $enabled ) {
		$_POST['libreevents_email_alerts'] = '1';
	}
	$_REQUEST = $_POST;
	try {
		LibreEvents_Calendar_Admin::maybe_save_settings();
	} catch ( RuntimeException $redirect ) {
		$_POST = $_REQUEST = array();
	}
	return LibreEvents_Calendar_Plugin::settings()['email_alerts'];
}
function future_event( $extra = array() ) {
	return wp_insert_post( $extra + array(
		'post_type' => 'libreevents_event', 'post_title' => 'Public walk', 'post_status' => 'publish',
		'meta_input' => array( '_libreevents_start_ts' => time() + DAY_IN_SECONDS, '_libreevents_start_local' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ),
	) );
}
function run_alert( $id ) {
	$event = wp_get_scheduled_event( 'libreevents_notify', array( $id ) );
	if ( $event ) {
		wp_unschedule_event( $event->timestamp, 'libreevents_notify', $event->args );
		do_action( 'libreevents_notify', $id );
	}
}
add_filter( 'wp_redirect', function ( $url ) {
	throw new RuntimeException( $url );
} );
check_alert( has_action( 'admin_post_nopriv_libreevents_alerts' ), 'signup endpoint registered' );
$settings = LibreEvents_Calendar_Plugin::defaults();
update_option( LibreEvents_Calendar_Plugin::OPT_SETTINGS, $settings );
$address = 'subscriber@example.test';
wp_set_current_user( 1 );
$accept_mail = false;
check_alert( false !== strpos( sample_alert(), 'libreevents_test_mail=failed' ) && 1 === count( $messages )
	&& false !== strpos( $messages[0]['message'], get_post_type_archive_link( LibreEvents_Calendar_Post_Types::PTYPE ) ), 'empty calendar uses archive link and rejected mail is reported' );
$messages = array();
$accept_mail = true;
wp_set_current_user( 0 );
test_post( 'signup', $address );
$previous = future_event();
check_alert( ! $messages && ! wp_next_scheduled( 'libreevents_notify', array( $previous ) ), 'default off prevents signup and publication mail' );
add_filter( 'wp_die_handler', function () {
	return function () {
		throw new RuntimeException( 'denied' );
	};
} );
function sample_alert( $method = 'POST', $valid = true ) {
	$_SERVER['REQUEST_METHOD'] = $method;
	$_POST = array(
		'_libreevents_test_nonce' => $valid ? wp_create_nonce( 'libreevents_test_alert' ) : '',
		'email'           => 'other@example.test',
	);
	$_REQUEST = $_POST;
	try {
		do_action( 'admin_post_libreevents_test_alert' );
	} catch ( RuntimeException $response ) {
		return $response->getMessage();
	} finally {
		$_POST = $_REQUEST = array();
	}
	return '';
}
check_alert( has_action( 'admin_post_libreevents_test_alert' ) && ! has_action( 'admin_post_nopriv_libreevents_test_alert' ), 'test action registered for signed-in users only' );
check_alert( 'denied' === sample_alert() && ! $messages, 'non-admin cannot send a sample' );
wp_set_current_user( 1 );
check_alert( 'denied' === sample_alert( 'GET' ) && 'denied' === sample_alert( 'POST', false ) && ! $messages, 'sample requires POST and its own nonce' );
future_event( array( 'post_password' => 'protected', 'post_title' => 'Secret walk' ) );
check_alert( false !== strpos( sample_alert(), 'libreevents_test_mail=accepted' ) && 1 === count( $messages )
	&& wp_get_current_user()->user_email === $messages[0]['to'], 'exactly one test goes to the current admin despite posted recipient' );
check_alert( 0 === strpos( $messages[0]['subject'], '[TEST] ' ) && false !== strpos( $messages[0]['subject'], 'Public walk' )
	&& false !== strpos( $messages[0]['message'], get_permalink( $previous ) )
	&& false === strpos( $messages[0]['message'], '#efc-' ), 'clearly labelled public event sample without subscription links' );
check_alert( ! get_option( 'libreevents_alert_key' ) && ! LibreEvents_Calendar_Plugin::settings()['email_alerts'] && ! wp_next_scheduled( 'libreevents_notify', array( $previous ) ), 'sample leaves subscriptions, settings and queue alone' );
$messages = array();
wp_set_current_user( 0 );
check_alert( ! set_alerts( true ), 'anonymous users cannot enable delivery' );
wp_set_current_user( 1 );
$generation = set_alerts( true );
check_alert( $generation && $generation === set_alerts( true ), 'admin setting persists through unrelated saves' );
wp_set_current_user( 0 );
$settings = LibreEvents_Calendar_Plugin::settings();
// Honeypot submissions return the same response as a normal request, without sending.
$blocked = test_post( 'signup', 'trap@example.test', true, 'POST', 'https://example.test' );
check_alert( ! $messages && false !== strpos( $blocked, 'libreevents_alert=requested' ), 'filled bot trap suppresses confirmation mail' );
$stale = test_post( 'signup', 'cached-form@example.test', true, 'POST', null );
check_alert( ! $messages && false !== strpos( $stale, 'libreevents_alert=invalid' ), 'stale signup form cannot falsely report confirmation mail sent' );
$limited = 'limit@example.test';
for ( $i = 1; $i <= 3; $i++ ) {
	$_SERVER['REMOTE_ADDR'] = '192.0.2.' . ( 220 + $i );
	test_post( 'signup', $limited );
	$latest = mail_token( end( $messages ), 'confirm' );
	$limited_id = substr( $latest, 0, 64 );
	// Simulate the 15-minute cooldown elapsing between requests.
	delete_transient( 'libreevents_cooldown_' . $limited_id );
}
check_alert( 3 === count( $messages ), 'up to three confirmation messages allowed' );
$_SERVER['REMOTE_ADDR'] = '192.0.2.229';
test_post( 'signup', strtoupper( $limited ) );
wp_set_current_user( 1 );
manage_subscriber( 'invite', $limited );
wp_set_current_user( 0 );
check_alert( 3 === count( $messages ), 'rolling limit shared across IPs, address case and admin invitations' );
check_alert( false !== strpos( test_post( 'confirm', $latest ), 'libreevents_alert=confirmed' ), 'blocked requests leave latest verification link usable' );
delete_option( LibreEvents_Calendar_Alerts::PREFIX . $limited_id );
$times = get_transient( 'libreevents_daily_' . $limited_id );
$times[0] = time() - DAY_IN_SECONDS - 1;
set_transient( 'libreevents_daily_' . $limited_id, $times, DAY_IN_SECONDS );
test_post( 'signup', $limited );
delete_transient( 'libreevents_cooldown_' . $limited_id );
test_post( 'signup', $limited );
check_alert( 4 === count( $messages ), 'rolling window releases only the expired slot' );
LibreEvents_Calendar_Alerts::forget_pending( $limited_id );
$messages = array();
unset( $_SERVER['REMOTE_ADDR'] );
test_post( 'signup', 'bad-email' );
test_post( 'signup', 'invalid address@example.test' );
test_post( 'signup', $address, false );
check_alert( ! $messages, 'invalid addresses and missing nonces rejected' );
test_post( 'signup', $address );
test_post( 'signup', $address );
check_alert( count( $messages ) === 1 && $address === $messages[0]['to'], 'one private confirmation despite duplicate submissions' );
$token = mail_token( $messages[0], 'confirm' );
check_alert( $token && false === strpos( $messages[0]['message'], $address ), 'confirmation link without email address' );
test_post( 'confirm', $token, true, 'GET' );
test_post( 'confirm', substr( $token, 0, 65 ) . str_repeat( '0', 64 ) );
run_alert( future_event() );
check_alert( count( $messages ) === 1, 'no delivery to pending or invalid signups' );
test_post( 'confirm', $token );
test_post( 'confirm', $token );
foreach ( array(
	array( 'post_status' => 'draft' ), array( 'post_password' => 'test' ),
	array( 'meta_input' => array( '_libreevents_start_ts' => time() - 100 ) ),
	array( 'meta_input' => array( '_libreevents_migrated_from' => 3, '_libreevents_start_ts' => time() + 86400 ) ),
) as $args ) {
	run_alert( future_event( $args ) );
}
$withdrawn = future_event();
wp_update_post( array( 'ID' => $withdrawn, 'post_status' => 'draft' ) );
run_alert( $withdrawn );
wp_update_post( array( 'ID' => $previous, 'post_title' => 'Old event' ) );
run_alert( $previous );
check_alert( count( $messages ) === 1, 'skip drafts, protected, past, migrated, withdrawn and edited events' );
$id = future_event();
run_alert( $id );
do_action( 'libreevents_notify', $id );
wp_update_post( array( 'ID' => $id, 'post_title' => 'Changed' ) );
run_alert( $id );
check_alert( count( $messages ) === 2 && $messages[1]['to'] === $address && false !== strpos( $messages[1]['message'], get_permalink( $id ) ), 'one event message with a WordPress link after edit and cron replay' );
$unsubscribe = mail_token( $messages[1], 'unsubscribe' );
check_alert( $unsubscribe && false !== strpos( $messages[1]['message'], get_post_type_archive_link( 'libreevents_event' ) . '#efc-unsubscribe=' . $unsubscribe ), 'event mail includes an absolute unsubscribe link' );
test_post( 'unsubscribe', $unsubscribe, false, 'GET' );
check_alert( (bool) get_option( LibreEvents_Calendar_Alerts::PREFIX . substr( $unsubscribe, 0, 64 ) ), 'opening an unsubscribe link alone does not cancel alerts' );
$feed = uniqid();
$ics = "BEGIN:VCALENDAR\nVERSION:2.0\nBEGIN:VEVENT\nUID:$feed\nSUMMARY:Feed walk\nDTSTART:" . gmdate( 'Ymd', time() + DAY_IN_SECONDS ) . "T120000Z\nEND:VEVENT\nEND:VCALENDAR";
LibreEvents_Calendar_Importer::import_content( $ics, $feed, '', $settings );
$state = get_option( LibreEvents_Calendar_Importer::OPT_STATE );
$imported = reset( $state[ $feed ]['posts'] );
run_alert( $imported );
LibreEvents_Calendar_Importer::import_content( $ics, $feed, '', $settings );
run_alert( $imported );
check_alert( count( $messages ) === 3 && false !== strpos( $messages[2]['subject'], 'Feed walk' ), 'one alert after import metadata is saved' );
// An event already published before alerts were installed has no publication marker.
wp_update_post( array( 'ID' => $imported, 'post_status' => 'draft' ) );
delete_post_meta( $imported, '_libreevents_seen_publication' );
update_post_meta( $imported, '_libreevents_removed_status', 'publish' );
LibreEvents_Calendar_Importer::import_content( $ics, $feed, '', $settings );
check_alert( 'publish' === get_post_status( $imported ) && ! wp_next_scheduled( 'libreevents_notify', array( $imported ) ), 'restoring a legacy feed event does not send another alert' );
delete_post_meta( $previous, '_libreevents_seen_publication' );
wp_update_post( array( 'ID' => $previous, 'post_status' => 'draft' ) );
wp_update_post( array( 'ID' => $previous, 'post_status' => 'publish' ) );
check_alert( ! wp_next_scheduled( 'libreevents_notify', array( $previous ) ), 'republishing a pre-upgrade event stays silent' );
$draft = future_event( array( 'post_status' => 'draft' ) );
wp_update_post( array( 'ID' => $draft, 'post_status' => 'publish' ) );
check_alert( (bool) wp_next_scheduled( 'libreevents_notify', array( $draft ) ), 'a genuinely new draft still schedules on first publication' );
$queued = future_event();
wp_set_current_user( 1 );
$disabled = set_alerts( false );
wp_set_current_user( 0 );
check_alert( ! $disabled, 'admin can turn off signups and delivery' );
run_alert( $queued );
check_alert( count( $messages ) === 3, 'switching off cancels pending delivery' );
check_alert( false !== strpos( test_post( 'unsubscribe', $unsubscribe, false ), 'libreevents_alert=removed' ), 'signed-out unsubscribe works without a signup nonce' );
wp_set_current_user( 1 );
check_alert( set_alerts( true ) !== $generation, 're-enabling uses a new queue generation' );
wp_set_current_user( 0 );
run_alert( future_event() );
check_alert( count( $messages ) === 3, 'unsubscribe still works while delivery is disabled' );

test_post( 'signup', 'expired@example.test' );
$expired = mail_token( end( $messages ), 'confirm' );
delete_transient( 'libreevents_pending_' . substr( $expired, 0, 64 ) );
check_alert( false !== strpos( test_post( 'confirm', $expired ), 'libreevents_alert=invalid' ), 'expired confirmation refused' );
for ( $i = 1; $i <= 21; $i++ ) {
	$_SERVER['REMOTE_ADDR'] = '192.0.2.' . $i;
	test_post( 'signup', "subscriber$i@example.test" );
	test_post( 'confirm', mail_token( end( $messages ), 'confirm' ) );
}
$batch = future_event();
test_post( 'signup', 'late@example.test' );
test_post( 'confirm', mail_token( end( $messages ), 'confirm' ) );
$messages = array();
run_alert( $batch );
check_alert( 20 === count( $messages ), 'first delivery batch limited to 20 recipients' );
run_alert( $batch );
$links = array_map( static function ( $mail ) {
	return mail_token( $mail, 'unsubscribe' );
}, $messages );
check_alert( 21 === count( array_unique( array_filter( $links ) ) ), 'each batched recipient gets a personal unsubscribe link' );
$recipients = array_column( $messages, 'to' );
check_alert( count( $messages ) === 21 && count( array_unique( $recipients ) ) === 21
	&& ! in_array( 'late@example.test', $recipients, true ), 'remaining recipients included once and no retroactive delivery' );
check_alert( class_exists( 'LibreEvents_Calendar_Subscribers' ), 'subscriber management available' );

function subscribers_page( $view, $search = '', $page = 1 ) {
	$_GET = array( 'view' => $view );
	$_POST = array( '_libreevents_list_nonce' => wp_create_nonce( 'libreevents_list_subscribers' ), 'libreevents_search' => $search, 'libreevents_page' => $page );
	ob_start();
	try {
		LibreEvents_Calendar_Subscribers::render();
		return ob_get_contents();
	} finally {
		ob_end_clean();
		$_GET = $_POST = array();
	}
}
function manage_subscriber( $op, $email = '', $id = '', $nonce = null, $method = 'POST' ) {
	$_SERVER['REQUEST_METHOD'] = $method;
	$_POST = array(
		'operation' => $op, 'email' => $email, 'subscriber' => $id,
		'_libreevents_nonce' => $nonce ?? wp_create_nonce( 'libreevents_' . $op ),
	);
	try {
		do_action( 'admin_post_libreevents_manage_subscribers' );
	} catch ( RuntimeException $result ) {
		return $result->getMessage();
	} finally {
		$_POST = array();
	}
	return '';
}
function removal_nonce( $html ) {
	preg_match( '/name="subscriber"[^>]+>\s*<input type="hidden" name="_libreevents_nonce" value="([^"]+)"/', $html, $match );
	return $match[1] ?? '';
}
$history = get_option( 'libreevents_history_' . $batch );
check_alert( 21 === $history['accepted'] && 0 === $history['failed'] && $history['last'] && false === strpos( serialize( $history ), '@' ), 'history aggregates both batches without storing addresses' );
$accept_mail = false;
$rejected = future_event( array( 'post_title' => 'Cancelled mail' ) );
run_alert( $rejected );
$failed = get_option( 'libreevents_history_' . $rejected );
check_alert( 0 === $failed['accepted'] && 20 === $failed['failed'], 'failed attempts counted separately' );
$accept_mail = true;
run_alert( $rejected );
do_action( 'libreevents_notify', $rejected );
$failed = get_option( 'libreevents_history_' . $rejected );
check_alert( 2 === $failed['accepted'] && 20 === $failed['failed'], 'mixed results survive the next batch and replay' );
$messages = array();
wp_set_current_user( 0 );
try {
	subscribers_page( 'confirmed' );
	check_alert( false, 'visitor unexpectedly reached list' );
} catch ( RuntimeException $error ) {
	check_alert( 'denied' === $error->getMessage(), 'subscriber page restricted' );
}
check_alert( ! has_action( 'admin_post_nopriv_libreevents_manage_subscribers' ) && 'denied' === manage_subscriber( 'export' ), 'anonymous CSV access denied' );
wp_set_current_user( 1 );
check_alert( 'denied' === manage_subscriber( 'invite', $address, '', 'bad' ) && 'denied' === manage_subscriber( 'invite', $address, '', null, 'GET' ) && ! $messages, 'management requires POST and nonce' );
$invite = 'invite@example.test';
$_SERVER['REMOTE_ADDR'] = '192.0.2.199';
manage_subscriber( 'invite', $invite );
manage_subscriber( 'invite', $invite );
$code = mail_token( end( $messages ), 'confirm' );
$id = substr( $code, 0, 64 );
$pending = subscribers_page( 'pending', 'invite@' );
check_alert( 1 === count( $messages ) && $code && false !== strpos( $pending, $invite ) && false !== strpos( $pending, 'Utløper' ) && false === strpos( subscribers_page( 'confirmed' ), $invite ), 'manual invitation rate limited, pending only and expiry visible' );
$nonce = removal_nonce( $pending );
check_alert( $nonce && 'denied' === manage_subscriber( 'cancel', '', $id, 'bad' ), 'cancel requires a record-specific nonce' );
manage_subscriber( 'cancel', '', $id, $nonce );
check_alert( false !== strpos( test_post( 'confirm', $code ), 'libreevents_alert=invalid' ) && false === strpos( subscribers_page( 'pending' ), $invite ), 'cancel invalidates the confirmation link' );
$invite = 'new@example.test';
manage_subscriber( 'invite', $invite );
$code = mail_token( end( $messages ), 'confirm' );
test_post( 'confirm', $code );
$id = substr( $code, 0, 64 );
$confirmed = subscribers_page( 'confirmed', 'NEW@' );
check_alert( false !== strpos( $confirmed, $invite ) && false === strpos( $confirmed, 'late@example.test' ) && false === strpos( subscribers_page( 'pending' ), $invite ), 'confirmed address searchable without unrelated matches' );
manage_subscriber( 'invite', 'stillpending@example.test' );
$stream = fopen( 'php://temp', 'w+' );
LibreEvents_Calendar_Subscribers::write_csv( $stream );
rewind( $stream );
$csv = stream_get_contents( $stream );
fclose( $stream );
check_alert( 24 === substr_count( $csv, "\n" ) && false !== strpos( $csv, $invite ) && false === strpos( $csv, 'stillpending' ) && false === strpos( $csv, $id ), 'full CSV contains confirmed addresses and dates only' );
check_alert( false !== strpos( subscribers_page( 'history' ), 'Cancelled mail' ) && false === strpos( subscribers_page( 'history' ), '@example.test' ), 'event history visible without subscriber details' );
check_alert( 'denied' === manage_subscriber( 'remove', '', $id, 'bad' ), 'invalid removal denied' );
manage_subscriber( 'remove', '', $id, removal_nonce( $confirmed ) );
check_alert( ! get_option( LibreEvents_Calendar_Alerts::PREFIX . $id ) && false === strpos( subscribers_page( 'confirmed' ), $invite ), 'admin unsubscribe removes confirmed record' );
// Emulate a pending request created before the admin page was installed.
$pending_id = substr( mail_token( end( $messages ), 'confirm' ), 0, 64 );
$legacy = get_transient( 'libreevents_pending_' . $pending_id );
unset( $legacy['expires'] );
set_transient( 'libreevents_pending_' . $pending_id, $legacy, HOUR_IN_SECONDS );
check_alert( false !== strpos( subscribers_page( 'pending' ), 'stillpending@example.test' ), 'legacy pending confirmation reads its existing timeout' );
$old_id = hash_hmac( 'sha256', 'late@example.test', get_option( 'libreevents_alert_key' ) );
check_alert( false !== strpos( subscribers_page( 'confirmed' ), 'late@example.test' ) && get_option( LibreEvents_Calendar_Alerts::PREFIX . $old_id ), 'prior subscriber stays confirmed' );
$_SERVER['REMOTE_ADDR'] = '192.0.2.201';
foreach ( array( '+test', 'next1', 'next2', 'next3' ) as $name ) {
	manage_subscriber( 'invite', $name . '@example.test' );
	test_post( 'confirm', mail_token( end( $messages ), 'confirm' ) );
}
$first_page = subscribers_page( 'confirmed', 'example.test' );
$second_page = subscribers_page( 'confirmed', 'example.test', 2 );
check_alert( 25 === substr_count( $first_page, 'name="subscriber"' ) && 1 === substr_count( $second_page, 'name="subscriber"' )
	&& false === strpos( $first_page, 'subscriber1@example.test' ) && false !== strpos( $second_page, 'subscriber1@example.test' ), 'pagination retains the filter and has no overlapping rows' );
$stream = fopen( 'php://temp', 'w+' );
LibreEvents_Calendar_Subscribers::write_csv( $stream );
rewind( $stream );
$all = stream_get_contents( $stream );
fclose( $stream );
check_alert( 27 === substr_count( $all, "\n" ) && false !== strpos( $all, "'+test@example.test" ), 'export includes all pages and escapes formula prefixes' );
wp_using_ext_object_cache( true );
$_SERVER['REMOTE_ADDR'] = '192.0.2.202';
manage_subscriber( 'invite', 'cached@example.test' );
$cached_code = mail_token( end( $messages ), 'confirm' );
$cached_id = substr( $cached_code, 0, 64 );
check_alert( false !== strpos( subscribers_page( 'pending' ), 'cached@example.test' ), 'pending requests are visible with external caching enabled' );
test_post( 'confirm', $cached_code );
check_alert( ! get_option( 'libreevents_pending_ref_' . $cached_id ) && get_option( LibreEvents_Calendar_Alerts::PREFIX . $cached_id ), 'confirmation removes pending cache reference' );
wp_using_ext_object_cache( false );
$before = count( $messages );
set_alerts( false );
manage_subscriber( 'invite', 'disabled@example.test' );
check_alert( $before === count( $messages ) && false === strpos( subscribers_page( 'pending' ), 'stillpending' ), 'disabled delivery blocks new invites and hides invalidated requests' );
LibreEvents_Calendar_Alerts::uninstall();
check_alert( ! get_option( 'libreevents_alert_key' ) && ! get_option( LibreEvents_Calendar_Alerts::PREFIX . $old_id )
	&& ! get_option( 'libreevents_history_' . $batch ) && ! get_transient( 'libreevents_pending_' . $pending_id ), 'uninstall removes subscriber records and history' );
