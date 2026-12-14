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
function test_post( $mode, $value, $nonce = true, $method = 'POST' ) {
	$_POST = array( 'efc_mode' => $mode, 'efc_email' => $value, 'efc_code' => $value, '_efc_signup' => $nonce ? wp_create_nonce( 'efc_signup' ) : '' );
	$_REQUEST = $_POST;
	$_SERVER['REQUEST_METHOD'] = $method;
	try {
		do_action( 'admin_post_nopriv_efc_alerts' );
	} catch ( RuntimeException $redirect ) {
		$_POST = $_REQUEST = array();
		return $redirect->getMessage();
	}
	return '';
}
function set_alerts( $enabled ) {
	$_POST = array( 'efc_save_settings' => '1', '_efc_nonce' => wp_create_nonce( 'efc_settings' ) );
	if ( $enabled ) {
		$_POST['efc_email_alerts'] = '1';
	}
	$_REQUEST = $_POST;
	try {
		EFC_Admin::maybe_save_settings();
	} catch ( RuntimeException $redirect ) {
		$_POST = $_REQUEST = array();
	}
	return EFC_Plugin::settings()['email_alerts'];
}
function future_event( $extra = array() ) {
	return wp_insert_post( $extra + array(
		'post_type' => 'ef_event', 'post_title' => 'Public walk', 'post_status' => 'publish',
		'meta_input' => array( '_ef_start_ts' => time() + DAY_IN_SECONDS, '_ef_start_local' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ),
	) );
}
function run_alert( $id ) {
	$event = wp_get_scheduled_event( 'efc_notify', array( $id ) );
	if ( $event ) {
		wp_unschedule_event( $event->timestamp, 'efc_notify', $event->args );
		do_action( 'efc_notify', $id );
	}
}
add_filter( 'wp_redirect', function ( $url ) {
	throw new RuntimeException( $url );
} );
check_alert( has_action( 'admin_post_nopriv_efc_alerts' ), 'signup endpoint registered' );
$settings = EFC_Plugin::defaults();
update_option( EFC_Plugin::OPT_SETTINGS, $settings );
$address = 'subscriber@example.test';
wp_set_current_user( 1 );
$accept_mail = false;
check_alert( false !== strpos( sample_alert(), 'efc_test_mail=failed' ) && 1 === count( $messages )
	&& false !== strpos( $messages[0]['message'], get_post_type_archive_link( EFC_Post_Types::PTYPE ) ), 'empty calendar uses archive link and rejected mail is reported' );
$messages = array();
$accept_mail = true;
wp_set_current_user( 0 );
test_post( 'signup', $address );
$previous = future_event();
check_alert( ! $messages && ! wp_next_scheduled( 'efc_notify', array( $previous ) ), 'default off prevents signup and publication mail' );
add_filter( 'wp_die_handler', function () {
	return function () {
		throw new RuntimeException( 'denied' );
	};
} );
function sample_alert( $method = 'POST', $valid = true ) {
	$_SERVER['REQUEST_METHOD'] = $method;
	$_POST = array(
		'_efc_test_nonce' => $valid ? wp_create_nonce( 'efc_test_alert' ) : '',
		'email'           => 'other@example.test',
	);
	$_REQUEST = $_POST;
	try {
		do_action( 'admin_post_efc_test_alert' );
	} catch ( RuntimeException $response ) {
		return $response->getMessage();
	} finally {
		$_POST = $_REQUEST = array();
	}
	return '';
}
check_alert( has_action( 'admin_post_efc_test_alert' ) && ! has_action( 'admin_post_nopriv_efc_test_alert' ), 'test action registered for signed-in users only' );
check_alert( 'denied' === sample_alert() && ! $messages, 'non-admin cannot send a sample' );
wp_set_current_user( 1 );
check_alert( 'denied' === sample_alert( 'GET' ) && 'denied' === sample_alert( 'POST', false ) && ! $messages, 'sample requires POST and its own nonce' );
future_event( array( 'post_password' => 'protected', 'post_title' => 'Secret walk' ) );
check_alert( false !== strpos( sample_alert(), 'efc_test_mail=accepted' ) && 1 === count( $messages )
	&& wp_get_current_user()->user_email === $messages[0]['to'], 'exactly one test goes to the current admin despite posted recipient' );
check_alert( 0 === strpos( $messages[0]['subject'], '[TEST] ' ) && false !== strpos( $messages[0]['subject'], 'Public walk' )
	&& false !== strpos( $messages[0]['message'], get_permalink( $previous ) )
	&& false === strpos( $messages[0]['message'], '#efc-' ), 'clearly labelled public event sample without subscription links' );
check_alert( ! get_option( 'efc_alert_key' ) && ! EFC_Plugin::settings()['email_alerts'] && ! wp_next_scheduled( 'efc_notify', array( $previous ) ), 'sample leaves subscriptions, settings and queue alone' );
$messages = array();
wp_set_current_user( 0 );
check_alert( ! set_alerts( true ), 'anonymous users cannot enable delivery' );
wp_set_current_user( 1 );
$generation = set_alerts( true );
check_alert( $generation && $generation === set_alerts( true ), 'admin setting persists through unrelated saves' );
wp_set_current_user( 0 );
$settings = EFC_Plugin::settings();
test_post( 'signup', 'bad-email' );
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
	array( 'meta_input' => array( '_ef_start_ts' => time() - 100 ) ),
	array( 'meta_input' => array( '_ef_migrated_from' => 3, '_ef_start_ts' => time() + 86400 ) ),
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
do_action( 'efc_notify', $id );
wp_update_post( array( 'ID' => $id, 'post_title' => 'Changed' ) );
run_alert( $id );
check_alert( count( $messages ) === 2 && $messages[1]['to'] === $address && false !== strpos( $messages[1]['message'], get_permalink( $id ) ), 'one event message with a WordPress link after edit and cron replay' );
$unsubscribe = mail_token( $messages[1], 'unsubscribe' );
check_alert( (bool) $unsubscribe, 'unsubscribe link supplied' );
$feed = uniqid();
$ics = "BEGIN:VCALENDAR\nVERSION:2.0\nBEGIN:VEVENT\nUID:$feed\nSUMMARY:Feed walk\nDTSTART:" . gmdate( 'Ymd', time() + DAY_IN_SECONDS ) . "T120000Z\nEND:VEVENT\nEND:VCALENDAR";
EFC_Importer::import_content( $ics, $feed, '', $settings );
$state = get_option( EFC_Importer::OPT_STATE );
$imported = reset( $state[ $feed ]['posts'] );
run_alert( $imported );
EFC_Importer::import_content( $ics, $feed, '', $settings );
run_alert( $imported );
check_alert( count( $messages ) === 3 && false !== strpos( $messages[2]['subject'], 'Feed walk' ), 'one alert after import metadata is saved' );
$queued = future_event();
wp_set_current_user( 1 );
$disabled = set_alerts( false );
wp_set_current_user( 0 );
check_alert( ! $disabled, 'admin can turn off signups and delivery' );
run_alert( $queued );
check_alert( count( $messages ) === 3, 'switching off cancels pending delivery' );
test_post( 'unsubscribe', $unsubscribe );
wp_set_current_user( 1 );
check_alert( set_alerts( true ) !== $generation, 're-enabling uses a new queue generation' );
wp_set_current_user( 0 );
run_alert( future_event() );
check_alert( count( $messages ) === 3, 'unsubscribe still works while delivery is disabled' );

test_post( 'signup', 'expired@example.test' );
$expired = mail_token( end( $messages ), 'confirm' );
delete_transient( 'efc_pending_' . substr( $expired, 0, 64 ) );
check_alert( false !== strpos( test_post( 'confirm', $expired ), 'efc_alert=invalid' ), 'expired confirmation refused' );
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
$recipients = array_column( $messages, 'to' );
check_alert( count( $messages ) === 21 && count( array_unique( $recipients ) ) === 21
	&& ! in_array( 'late@example.test', $recipients, true ), 'remaining recipients included once and no retroactive delivery' );
EFC_Alerts::uninstall();
check_alert( ! get_option( 'efc_alert_key' ) && ! get_option( EFC_Alerts::PREFIX . substr( mail_token( end( $messages ), 'unsubscribe' ), 0, 64 ) ), 'uninstall removes subscriber records' );
