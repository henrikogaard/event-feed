<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$efc_feed = EFC_Calendar::subscription_url();
$efc_webcal = preg_replace( '#^https?://#i', 'webcal://', $efc_feed );
$efc_google = 'https://calendar.google.com/calendar/render?cid=' . rawurlencode( $efc_webcal );
$efc_outlook = 'https://outlook.live.com/calendar/0/addcalendar?url=' . rawurlencode( $efc_feed ) . '&name=' . rawurlencode( get_bloginfo( 'name' ) );
?>
<details class="efc-subscribe">
	<summary>
		<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18m-9 3v5m-2.5-2.5h5"/></svg>
		<?php esc_html_e( 'Subscribe to calendar', 'event-feed-calendar' ); ?>
	</summary>
	<div class="efc-panel">
		<p><?php esc_html_e( 'New events and changes appear automatically when your calendar app refreshes. This can take several hours.', 'event-feed-calendar' ); ?></p>
		<div class="efc-links">
			<a href="<?php echo esc_url( $efc_webcal, array( 'webcal' ) ); ?>"><?php esc_html_e( 'Apple Calendar', 'event-feed-calendar' ); ?></a>
			<a href="<?php echo esc_url( $efc_google ); ?>"><?php esc_html_e( 'Google Calendar', 'event-feed-calendar' ); ?></a>
			<a href="<?php echo esc_url( $efc_outlook ); ?>">Outlook</a>
		</div>
		<p><?php esc_html_e( 'Or copy the link and subscribe by URL. In Google Calendar, use Other calendars → From URL on a computer.', 'event-feed-calendar' ); ?></p>
		<div class="efc-copy">
			<input readonly type="url" aria-label="<?php esc_attr_e( 'Calendar URL', 'event-feed-calendar' ); ?>" value="<?php echo esc_attr( $efc_feed ); ?>" />
			<button type="button" hidden data-done="<?php esc_attr_e( 'Copied', 'event-feed-calendar' ); ?>" data-manual="<?php esc_attr_e( 'Copy the selected link manually.', 'event-feed-calendar' ); ?>"><?php esc_html_e( 'Copy link', 'event-feed-calendar' ); ?></button>
		</div>
		<span role="status"></span>
	</div>
</details>
