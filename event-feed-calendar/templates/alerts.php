<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// This query parameter only selects a fixed status message after the form redirects.
$event_feed_calendar_result = sanitize_key( Event_Feed_Calendar::query_text( 'efc_alert' ) );
$event_feed_calendar_messages = array(
	'requested' => __( 'Check your inbox for a confirmation link. If already confirmed, no action is needed.', 'event-feed-calendar' ),
	'waitrequested' => __( 'Check your inbox for a waiting list link. If already confirmed, no action is needed.', 'event-feed-calendar' ),
	'waitlisted' => __( 'You are on the waiting list. You do not have a reserved place. Keep the email to leave the list.', 'event-feed-calendar' ),
	'unwaited' => __( 'You have left the waiting list.', 'event-feed-calendar' ),
	'attending' => __( 'Your attendance is confirmed. Keep your email to withdraw later.', 'event-feed-calendar' ),
	'left' => __( 'Your RSVP has been withdrawn.', 'event-feed-calendar' ),
	'confirmed' => __( 'Your email preferences have been confirmed.', 'event-feed-calendar' ),
	'removed'   => __( 'You have unsubscribed from event alerts.', 'event-feed-calendar' ),
	'invalid'   => __( 'Invalid or expired request. Please try again.', 'event-feed-calendar' ),
	'failed'    => __( 'Could not send confirmation. Please try again later.', 'event-feed-calendar' ),
);
?>
<div id="efc-alerts">
	<?php if ( isset( $event_feed_calendar_messages[ $event_feed_calendar_result ] ) ) : ?>
		<p role="status" class="efc-alert-result"><?php echo esc_html( $event_feed_calendar_messages[ $event_feed_calendar_result ] ); ?></p>
	<?php endif; ?>
	<form class="efc-alert-form efc-alert-manage" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" hidden>
		<input type="hidden" name="action" value="efc_alerts">
		<input type="hidden" name="efc_mode" value="">
		<input type="hidden" name="efc_code" value="">
		<button type="submit"
			data-wait="<?php esc_attr_e( 'Confirm waiting list signup', 'event-feed-calendar' ); ?>"
			data-unwait="<?php esc_attr_e( 'Leave the waiting list', 'event-feed-calendar' ); ?>"
			data-attend="<?php esc_attr_e( 'Confirm attendance', 'event-feed-calendar' ); ?>"
			data-leave="<?php esc_attr_e( 'Withdraw my RSVP', 'event-feed-calendar' ); ?>"
			data-confirm="<?php esc_attr_e( 'Confirm email alerts', 'event-feed-calendar' ); ?>"
			data-unsubscribe="<?php esc_attr_e( 'Unsubscribe', 'event-feed-calendar' ); ?>"></button>
	</form>
</div>
