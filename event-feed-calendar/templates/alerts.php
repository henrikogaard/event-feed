<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$efc_result = sanitize_key( $_GET['efc_alert'] ?? '' );
$efc_messages = array(
	'requested' => __( 'Check your inbox for a confirmation link. Already subscribed? No action needed.', 'event-feed-calendar' ),
	'confirmed' => __( 'You will now get email about new events.', 'event-feed-calendar' ),
	'removed'   => __( 'You have unsubscribed from event alerts.', 'event-feed-calendar' ),
	'invalid'   => __( 'Invalid or expired request. Please try again.', 'event-feed-calendar' ),
	'failed'    => __( 'Could not send confirmation. Please try again later.', 'event-feed-calendar' ),
);
?>
<div id="efc-alerts">
	<?php if ( isset( $efc_messages[ $efc_result ] ) ) : ?>
		<p role="status" class="efc-alert-result"><?php echo esc_html( $efc_messages[ $efc_result ] ); ?></p>
	<?php endif; ?>
	<?php if ( $efc_settings['email_alerts'] ) : ?>
		<details class="efc-alert-signup">
			<summary><?php esc_html_e( 'Email me about new events', 'event-feed-calendar' ); ?></summary>
			<form class="efc-alert-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="efc_alerts">
				<input type="hidden" name="efc_mode" value="signup">
				<?php wp_nonce_field( 'efc_signup', '_efc_signup', false ); ?>
				<label hidden aria-hidden="true" style="display:none">
					<?php esc_html_e( 'Leave this field empty', 'event-feed-calendar' ); ?>
					<input type="text" name="efc_website" value="" tabindex="-1" autocomplete="off">
				</label>
				<p id="efc-email-help"><?php esc_html_e( 'Confirm your address by email. Get one message per new event and unsubscribe whenever you like.', 'event-feed-calendar' ); ?></p>
				<div class="efc-copy">
					<input type="email" required name="efc_email" aria-label="<?php esc_attr_e( 'Email address', 'event-feed-calendar' ); ?>" aria-describedby="efc-email-help" placeholder="<?php esc_attr_e( 'Email address', 'event-feed-calendar' ); ?>" autocomplete="email">
					<button type="submit"><?php esc_html_e( 'Send confirmation', 'event-feed-calendar' ); ?></button>
				</div>
			</form>
		</details>
	<?php endif; ?>
	<form class="efc-alert-form efc-alert-manage" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" hidden>
		<input type="hidden" name="action" value="efc_alerts">
		<input type="hidden" name="efc_mode" value="">
		<input type="hidden" name="efc_code" value="">
		<button type="submit" data-confirm="<?php esc_attr_e( 'Confirm email alerts', 'event-feed-calendar' ); ?>" data-unsubscribe="<?php esc_attr_e( 'Unsubscribe', 'event-feed-calendar' ); ?>"></button>
	</form>
</div>
