<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$libreevents_calendar_feed = LibreEvents_Calendar::subscription_url();
$libreevents_calendar_webcal = preg_replace( '#^https?://#i', 'webcal://', $libreevents_calendar_feed );
$libreevents_calendar_google = 'https://calendar.google.com/calendar/render?cid=' . rawurlencode( $libreevents_calendar_webcal );
$libreevents_calendar_outlook = 'https://outlook.live.com/calendar/0/addcalendar?url=' . rawurlencode( $libreevents_calendar_feed ) . '&name=' . rawurlencode( get_bloginfo( 'name' ) );
?>
<details class="efc-subscribe" id="efc-follow">
	<summary>
		<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M18 9a6 6 0 10-12 0c0 5-2.6 6-2.6 8h17.2C20.6 15 18 14 18 9ZM10 21h4M12 2v1"/></svg>
		<?php esc_html_e( 'Follow events', 'libreevents-calendar' ); ?>
	</summary>
	<div class="efc-follow">
	<?php if ( $efc_settings['email_alerts'] ) : ?>
		<div class="efc-channels" hidden>
			<button type="button" aria-pressed="true" aria-controls="efc-mail"><?php esc_html_e( 'Email', 'libreevents-calendar' ); ?></button>
			<button type="button" aria-pressed="false" aria-controls="efc-sync"><?php esc_html_e( 'Calendar subscription', 'libreevents-calendar' ); ?></button>
		</div>
		<section class="efc-alert-signup" id="efc-mail">
			<h2><?php esc_html_e( 'Email alerts', 'libreevents-calendar' ); ?></h2>
			<form class="efc-alert-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="libreevents_alerts">
				<input type="hidden" name="libreevents_mode" value="signup">
				<?php wp_nonce_field( 'libreevents_signup', '_libreevents_signup', false ); ?>
				<label hidden aria-hidden="true" style="display:none">
					<?php esc_html_e( 'Leave this field empty', 'libreevents-calendar' ); ?>
					<input type="text" name="libreevents_website" value="" tabindex="-1" autocomplete="off">
				</label>
				<p id="efc-email-help"><?php
					esc_html_e( 'Enter your address to subscribe or change preferences. Confirm by email and unsubscribe at any time.', 'libreevents-calendar' );
					the_privacy_policy_link( ' ' );
				?></p>
				<input type="hidden" name="libreevents_preferences" value="1">
				<details class="efc-preferences">
					<summary><?php esc_html_e( 'Choose activities and frequency', 'libreevents-calendar' ); ?></summary>
					<label><select name="frequency" aria-label="<?php esc_attr_e( 'Email frequency', 'libreevents-calendar' ); ?>">
						<option value="instant"><?php esc_html_e( 'Each new event', 'libreevents-calendar' ); ?></option>
						<option value="weekly"><?php esc_html_e( 'Weekly digest', 'libreevents-calendar' ); ?></option>
					</select></label>
					<?php if ( $efc_kinds ) : ?>
					<fieldset><legend><?php esc_html_e( 'Leave empty for all activities', 'libreevents-calendar' ); ?></legend>
						<?php foreach ( $efc_kinds as $libreevents_calendar_key => $libreevents_calendar_label ) : ?>
							<label><input type="checkbox" name="kinds[]" value="<?php echo esc_attr( $libreevents_calendar_key ); ?>"> <?php echo esc_html( $libreevents_calendar_label ); ?></label>
						<?php endforeach; ?>
					</fieldset>
					<?php endif; ?>
					<label><input type="checkbox" name="changes" value="1"> <?php esc_html_e( 'Changes and cancellations', 'libreevents-calendar' ); ?></label>
					<label><input type="checkbox" name="remind" value="1"> <?php esc_html_e( '24-hour reminders', 'libreevents-calendar' ); ?></label>
				</details>
				<div class="efc-copy">
					<input type="email" required name="libreevents_email" maxlength="254" aria-label="<?php esc_attr_e( 'Email address', 'libreevents-calendar' ); ?>" aria-describedby="efc-email-help" placeholder="<?php esc_attr_e( 'Email address', 'libreevents-calendar' ); ?>" autocomplete="email">
					<button type="submit"><?php esc_html_e( 'Send confirmation', 'libreevents-calendar' ); ?></button>
				</div>
			</form>
		</section>
	<?php endif; ?>
	<section class="efc-panel" id="efc-sync">
		<h2><?php esc_html_e( 'Subscribe to calendar', 'libreevents-calendar' ); ?></h2>
		<p><?php esc_html_e( 'New events and changes appear automatically when your calendar app refreshes. This can take several hours.', 'libreevents-calendar' ); ?></p>
		<div class="efc-links">
			<a href="<?php echo esc_url( $libreevents_calendar_webcal, array( 'webcal' ) ); ?>"><?php esc_html_e( 'Apple Calendar', 'libreevents-calendar' ); ?></a>
			<a href="<?php echo esc_url( $libreevents_calendar_google ); ?>"><?php esc_html_e( 'Google Calendar', 'libreevents-calendar' ); ?></a>
			<a href="<?php echo esc_url( $libreevents_calendar_outlook ); ?>">Outlook</a>
		</div>
		<p><?php esc_html_e( 'Or copy the link and subscribe by URL. In Google Calendar, use Other calendars → From URL on a computer.', 'libreevents-calendar' ); ?></p>
		<div class="efc-copy">
			<input readonly type="url" aria-label="<?php esc_attr_e( 'Calendar URL', 'libreevents-calendar' ); ?>" value="<?php echo esc_attr( $libreevents_calendar_feed ); ?>" />
			<button type="button" hidden data-done="<?php esc_attr_e( 'Copied', 'libreevents-calendar' ); ?>" data-manual="<?php esc_attr_e( 'Copy the selected link manually.', 'libreevents-calendar' ); ?>"><?php esc_html_e( 'Copy link', 'libreevents-calendar' ); ?></button>
		</div>
		<span role="status"></span>
	</section>
	</div>
</details>
