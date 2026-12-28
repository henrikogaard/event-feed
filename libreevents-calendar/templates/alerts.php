<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// This query parameter only selects a fixed status message after the form redirects.
$libreevents_calendar_result = sanitize_key( LibreEvents_Calendar::query_text( 'libreevents_alert' ) );
$libreevents_calendar_messages = array(
	'requested' => __( 'Check your inbox for a confirmation link. If already confirmed, no action is needed.', 'libreevents-calendar' ),
	'waitrequested' => __( 'Check your inbox for a waiting list link. If already confirmed, no action is needed.', 'libreevents-calendar' ),
	'waitlisted' => __( 'You are on the waiting list. You do not have a reserved place. Keep the email to leave the list.', 'libreevents-calendar' ),
	'unwaited' => __( 'You have left the waiting list.', 'libreevents-calendar' ),
	'attending' => __( 'Your attendance is confirmed. Keep your email to withdraw later.', 'libreevents-calendar' ),
	'left' => __( 'Your RSVP has been withdrawn.', 'libreevents-calendar' ),
	'confirmed' => __( 'Your email preferences have been confirmed.', 'libreevents-calendar' ),
	'removed'   => __( 'You have unsubscribed from event alerts.', 'libreevents-calendar' ),
	'invalid'   => __( 'Invalid or expired request. Please try again.', 'libreevents-calendar' ),
	'failed'    => __( 'Could not send confirmation. Please try again later.', 'libreevents-calendar' ),
);
?>
<div id="efc-alerts">
	<?php if ( isset( $libreevents_calendar_messages[ $libreevents_calendar_result ] ) ) : ?>
		<p role="status" class="efc-alert-result"><?php echo esc_html( $libreevents_calendar_messages[ $libreevents_calendar_result ] ); ?></p>
	<?php endif; ?>
	<form class="efc-alert-form efc-alert-manage" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" hidden>
		<input type="hidden" name="action" value="libreevents_alerts">
		<input type="hidden" name="libreevents_mode" value="">
		<input type="hidden" name="libreevents_code" value="">
		<button type="submit"
			data-wait="<?php esc_attr_e( 'Confirm waiting list signup', 'libreevents-calendar' ); ?>"
			data-unwait="<?php esc_attr_e( 'Leave the waiting list', 'libreevents-calendar' ); ?>"
			data-attend="<?php esc_attr_e( 'Confirm attendance', 'libreevents-calendar' ); ?>"
			data-leave="<?php esc_attr_e( 'Withdraw my RSVP', 'libreevents-calendar' ); ?>"
			data-confirm="<?php esc_attr_e( 'Confirm email alerts', 'libreevents-calendar' ); ?>"
			data-unsubscribe="<?php esc_attr_e( 'Unsubscribe', 'libreevents-calendar' ); ?>"></button>
	</form>
</div>
