<?php
if ( ! defined( 'ABSPATH' ) ) exit;
$event_feed_calendar_id = get_the_ID();
$event_feed_calendar_url = get_permalink( $event_feed_calendar_id );
$event_feed_calendar_mode = Event_Feed_Calendar_Hub::registration_mode( $event_feed_calendar_id );
?>
<div class="efc-share efc-links" data-url="<?php echo esc_url( $event_feed_calendar_url ); ?>">
	<a href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( $event_feed_calendar_url ) ); ?>">WhatsApp</a>
	<a data-messenger data-paste="<?php esc_attr_e( 'Paste the copied link in Messenger.', 'event-feed-calendar' ); ?>" href="<?php echo esc_url( 'fb-messenger://share/?link=' . rawurlencode( $event_feed_calendar_url ), array( 'fb-messenger' ) ); ?>">Messenger</a>
	<button type="button" hidden data-share><?php esc_html_e( 'Share', 'event-feed-calendar' ); ?></button>
	<button type="button" hidden data-copy data-done="<?php esc_attr_e( 'Copied', 'event-feed-calendar' ); ?>"><?php esc_html_e( 'Copy link', 'event-feed-calendar' ); ?></button>
	<span role="status"></span>
</div>
<?php if ( $event_feed_calendar_mode ) : ?>
	<form id="efc-rsvp" class="efc-alert-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<h2><?php echo 'waitlist' === $event_feed_calendar_mode ? esc_html__( 'Join the waiting list', 'event-feed-calendar' ) : esc_html__( 'RSVP', 'event-feed-calendar' ); ?></h2>
		<input type="hidden" name="action" value="efc_alerts">
		<input type="hidden" name="efc_mode" value="<?php echo esc_attr( $event_feed_calendar_mode ); ?>">
		<input type="hidden" name="event" value="<?php echo (int) $event_feed_calendar_id; ?>">
		<?php wp_nonce_field( 'efc_signup', '_efc_signup', false ); ?>
		<label hidden aria-hidden="true" style="display:none"><?php esc_html_e( 'Leave this field empty', 'event-feed-calendar' ); ?><input type="text" name="efc_website" value="" tabindex="-1" autocomplete="off"></label>
		<p id="efc-rsvp-help"><?php
			if ( 'waitlist' === $event_feed_calendar_mode ) {
				esc_html_e( 'The event is full. Confirming adds you to the waiting list only. It does not reserve a place.', 'event-feed-calendar' );
				echo ' ';
				esc_html_e( 'Use your email link to leave the list. Only site administrators can see your address. This does not subscribe you to alerts.', 'event-feed-calendar' );
			} else {
				esc_html_e( 'Confirm or withdraw by email. Only site administrators can see your address. This does not subscribe you to alerts.', 'event-feed-calendar' );
			}
			the_privacy_policy_link( ' ' );
		?></p>
		<div class="efc-copy">
			<input type="email" required name="efc_email" maxlength="254" aria-describedby="efc-rsvp-help" aria-label="<?php esc_attr_e( 'Email address', 'event-feed-calendar' ); ?>" placeholder="<?php esc_attr_e( 'Email address', 'event-feed-calendar' ); ?>" autocomplete="email">
			<button type="submit"><?php esc_html_e( 'Send confirmation', 'event-feed-calendar' ); ?></button>
		</div>
	</form>
<?php elseif ( Event_Feed_Calendar_Hub::open( $event_feed_calendar_id ) && Event_Feed_Calendar_Hub::is_facebook_event( $event_feed_calendar_id ) ) : ?>
	<p class="efc-external-registration"><?php esc_html_e( 'Contact the event organizer about registration.', 'event-feed-calendar' ); ?></p>
<?php endif;
$event_feed_calendar_conditions = Event_Feed_Calendar_Hub::conditions( $event_feed_calendar_id );
if ( $event_feed_calendar_conditions ) :
	$event_feed_calendar_sources = array( 'MET Norway' => 'https://www.met.no/', 'Kartverket' => 'https://www.kartverket.no/til-sjos/se-havniva' ); ?>
	<section class="efc-conditions">
		<h2><?php esc_html_e( 'Forecast near the meeting point', 'event-feed-calendar' ); ?></h2>
		<?php foreach ( $event_feed_calendar_conditions as $event_feed_calendar_source => $event_feed_calendar_line ) : ?>
			<p><a href="<?php echo esc_url( $event_feed_calendar_sources[ $event_feed_calendar_source ] ); ?>"><?php echo esc_html( 'Kartverket' === $event_feed_calendar_source ? 'Kartverket, Norwegian Hydrographic Service' : $event_feed_calendar_source ); ?></a> · <?php echo esc_html( $event_feed_calendar_line ); ?></p>
		<?php endforeach; ?>
		<small><?php echo esc_html( wp_timezone_string() ); ?> · <a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a></small>
	</section>
<?php endif;
$event_feed_calendar_end = (int) get_post_meta( $event_feed_calendar_id, '_ef_end_ts', true );
if ( $event_feed_calendar_end && $event_feed_calendar_end < time() ) :
	$event_feed_calendar_gallery = wp_parse_id_list( get_post_meta( $event_feed_calendar_id, '_efc_gallery', true ) );
	?>
	<div class="efc-gallery">
		<?php foreach ( $event_feed_calendar_gallery as $event_feed_calendar_image ) :
			if ( ! $event_feed_calendar_image || ! wp_attachment_is_image( $event_feed_calendar_image ) || 'publish' !== get_post_status( $event_feed_calendar_image ) ) continue;
			$event_feed_calendar_parent = wp_get_post_parent_id( $event_feed_calendar_image );
			if ( $event_feed_calendar_parent && ( ! is_post_publicly_viewable( $event_feed_calendar_parent ) || get_post_field( 'post_password', $event_feed_calendar_parent ) ) ) continue;
			?>
			<a href="<?php echo esc_url( wp_get_attachment_url( $event_feed_calendar_image ) ); ?>" aria-label="<?php echo esc_attr( get_the_title( $event_feed_calendar_image ) ?: __( 'Open photo', 'event-feed-calendar' ) ); ?>"><?php echo wp_get_attachment_image( $event_feed_calendar_image, 'medium' ); ?></a>
		<?php endforeach; ?>
	</div>
<?php endif; ?>
