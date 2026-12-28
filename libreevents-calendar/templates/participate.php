<?php
if ( ! defined( 'ABSPATH' ) ) exit;
$libreevents_calendar_id = get_the_ID();
$libreevents_calendar_url = get_permalink( $libreevents_calendar_id );
$libreevents_calendar_mode = LibreEvents_Calendar_Hub::registration_mode( $libreevents_calendar_id );
?>
<div class="efc-share efc-links" data-url="<?php echo esc_url( $libreevents_calendar_url ); ?>">
	<a href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( $libreevents_calendar_url ) ); ?>">WhatsApp</a>
	<a data-messenger data-paste="<?php esc_attr_e( 'Paste the copied link in Messenger.', 'libreevents-calendar' ); ?>" href="<?php echo esc_url( 'fb-messenger://share/?link=' . rawurlencode( $libreevents_calendar_url ), array( 'fb-messenger' ) ); ?>">Messenger</a>
	<button type="button" hidden data-share><?php esc_html_e( 'Share', 'libreevents-calendar' ); ?></button>
	<button type="button" hidden data-copy data-done="<?php esc_attr_e( 'Copied', 'libreevents-calendar' ); ?>"><?php esc_html_e( 'Copy link', 'libreevents-calendar' ); ?></button>
	<span role="status"></span>
</div>
<?php if ( $libreevents_calendar_mode ) : ?>
	<form id="efc-rsvp" class="efc-alert-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<h2><?php echo 'waitlist' === $libreevents_calendar_mode ? esc_html__( 'Join the waiting list', 'libreevents-calendar' ) : esc_html__( 'RSVP', 'libreevents-calendar' ); ?></h2>
		<input type="hidden" name="action" value="libreevents_alerts">
		<input type="hidden" name="libreevents_mode" value="<?php echo esc_attr( $libreevents_calendar_mode ); ?>">
		<input type="hidden" name="event" value="<?php echo (int) $libreevents_calendar_id; ?>">
		<?php wp_nonce_field( 'libreevents_signup', '_libreevents_signup', false ); ?>
		<label hidden aria-hidden="true" style="display:none"><?php esc_html_e( 'Leave this field empty', 'libreevents-calendar' ); ?><input type="text" name="libreevents_website" value="" tabindex="-1" autocomplete="off"></label>
		<p id="efc-rsvp-help"><?php
			if ( 'waitlist' === $libreevents_calendar_mode ) {
				esc_html_e( 'The event is full. Confirming adds you to the waiting list only. It does not reserve a place.', 'libreevents-calendar' );
				echo ' ';
				esc_html_e( 'Use your email link to leave the list. Only site administrators can see your address. This does not subscribe you to alerts.', 'libreevents-calendar' );
			} else {
				esc_html_e( 'Confirm or withdraw by email. Only site administrators can see your address. This does not subscribe you to alerts.', 'libreevents-calendar' );
			}
			the_privacy_policy_link( ' ' );
		?></p>
		<div class="efc-copy">
			<input type="email" required name="libreevents_email" maxlength="254" aria-describedby="efc-rsvp-help" aria-label="<?php esc_attr_e( 'Email address', 'libreevents-calendar' ); ?>" placeholder="<?php esc_attr_e( 'Email address', 'libreevents-calendar' ); ?>" autocomplete="email">
			<button type="submit"><?php esc_html_e( 'Send confirmation', 'libreevents-calendar' ); ?></button>
		</div>
	</form>
<?php elseif ( LibreEvents_Calendar_Hub::open( $libreevents_calendar_id ) && LibreEvents_Calendar_Hub::is_facebook_event( $libreevents_calendar_id ) ) : ?>
	<p class="efc-external-registration"><?php esc_html_e( 'Contact the event organizer about registration.', 'libreevents-calendar' ); ?></p>
<?php endif;
$libreevents_calendar_conditions = LibreEvents_Calendar_Hub::conditions( $libreevents_calendar_id );
if ( $libreevents_calendar_conditions ) :
	$libreevents_calendar_sources = array( 'MET Norway' => 'https://www.met.no/', 'Kartverket' => 'https://www.kartverket.no/til-sjos/se-havniva' ); ?>
	<section class="efc-conditions">
		<h2><?php esc_html_e( 'Forecast near the meeting point', 'libreevents-calendar' ); ?></h2>
		<?php foreach ( $libreevents_calendar_conditions as $libreevents_calendar_source => $libreevents_calendar_line ) : ?>
			<p><a href="<?php echo esc_url( $libreevents_calendar_sources[ $libreevents_calendar_source ] ); ?>"><?php echo esc_html( 'Kartverket' === $libreevents_calendar_source ? 'Kartverket, Norwegian Hydrographic Service' : $libreevents_calendar_source ); ?></a> · <?php echo esc_html( $libreevents_calendar_line ); ?></p>
		<?php endforeach; ?>
		<small><?php echo esc_html( wp_timezone_string() ); ?> · <a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a></small>
	</section>
<?php endif;
$libreevents_calendar_end = (int) get_post_meta( $libreevents_calendar_id, LibreEvents_Storage::META . 'end_ts', true );
if ( $libreevents_calendar_end && $libreevents_calendar_end < time() ) :
	$libreevents_calendar_gallery = wp_parse_id_list( get_post_meta( $libreevents_calendar_id, LibreEvents_Storage::EXTRA . 'gallery', true ) );
	?>
	<div class="efc-gallery">
		<?php foreach ( $libreevents_calendar_gallery as $libreevents_calendar_image ) :
			if ( ! $libreevents_calendar_image || ! wp_attachment_is_image( $libreevents_calendar_image ) || 'publish' !== get_post_status( $libreevents_calendar_image ) ) continue;
			$libreevents_calendar_parent = wp_get_post_parent_id( $libreevents_calendar_image );
			if ( $libreevents_calendar_parent && ( ! is_post_publicly_viewable( $libreevents_calendar_parent ) || get_post_field( 'post_password', $libreevents_calendar_parent ) ) ) continue;
			?>
			<a href="<?php echo esc_url( wp_get_attachment_url( $libreevents_calendar_image ) ); ?>" aria-label="<?php echo esc_attr( get_the_title( $libreevents_calendar_image ) ?: __( 'Open photo', 'libreevents-calendar' ) ); ?>"><?php echo wp_get_attachment_image( $libreevents_calendar_image, 'medium' ); ?></a>
		<?php endforeach; ?>
	</div>
<?php endif; ?>
