<?php
if ( ! defined( 'ABSPATH' ) ) exit;
$efc_id = get_the_ID();
$efc_url = get_permalink( $efc_id );
?>
<div class="efc-share efc-links" data-url="<?php echo esc_url( $efc_url ); ?>">
	<a href="<?php echo esc_url( 'https://wa.me/?text=' . rawurlencode( $efc_url ) ); ?>">WhatsApp</a>
	<a data-messenger data-paste="<?php esc_attr_e( 'Paste the copied link in Messenger.', 'event-feed-calendar' ); ?>" href="<?php echo esc_url( 'fb-messenger://share/?link=' . rawurlencode( $efc_url ), array( 'fb-messenger' ) ); ?>">Messenger</a>
	<button type="button" hidden data-share><?php esc_html_e( 'Share', 'event-feed-calendar' ); ?></button>
	<button type="button" hidden data-copy data-done="<?php esc_attr_e( 'Copied', 'event-feed-calendar' ); ?>"><?php esc_html_e( 'Copy link', 'event-feed-calendar' ); ?></button>
	<span role="status"></span>
</div>
<?php if ( Event_Feed_Calendar_Hub::can_join( $efc_id ) ) : ?>
	<form id="efc-rsvp" class="efc-alert-form" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<h2><?php esc_html_e( 'RSVP', 'event-feed-calendar' ); ?></h2>
		<input type="hidden" name="action" value="efc_alerts">
		<input type="hidden" name="efc_mode" value="rsvp">
		<input type="hidden" name="event" value="<?php echo (int) $efc_id; ?>">
		<?php wp_nonce_field( 'efc_signup', '_efc_signup', false ); ?>
		<label hidden aria-hidden="true" style="display:none"><?php esc_html_e( 'Leave this field empty', 'event-feed-calendar' ); ?><input type="text" name="efc_website" value="" tabindex="-1" autocomplete="off"></label>
		<p id="efc-rsvp-help"><?php
			esc_html_e( 'Confirm or withdraw by email. Only site administrators can see your address. This does not subscribe you to alerts.', 'event-feed-calendar' );
			the_privacy_policy_link( ' ' );
		?></p>
		<div class="efc-copy">
			<input type="email" required name="efc_email" maxlength="254" aria-describedby="efc-rsvp-help" aria-label="<?php esc_attr_e( 'Email address', 'event-feed-calendar' ); ?>" placeholder="<?php esc_attr_e( 'Email address', 'event-feed-calendar' ); ?>" autocomplete="email">
			<button type="submit"><?php esc_html_e( 'Send confirmation', 'event-feed-calendar' ); ?></button>
		</div>
	</form>
<?php endif;
$efc_conditions = Event_Feed_Calendar_Hub::conditions( $efc_id );
if ( $efc_conditions ) :
	$efc_sources = array( 'MET Norway' => 'https://www.met.no/', 'Kartverket' => 'https://www.kartverket.no/til-sjos/se-havniva' ); ?>
	<section class="efc-conditions">
		<h2><?php esc_html_e( 'Forecast near the meeting point', 'event-feed-calendar' ); ?></h2>
		<?php foreach ( $efc_conditions as $efc_source => $efc_line ) : ?>
			<p><a href="<?php echo esc_url( $efc_sources[ $efc_source ] ); ?>"><?php echo esc_html( 'Kartverket' === $efc_source ? 'Kartverket, Norwegian Hydrographic Service' : $efc_source ); ?></a> · <?php echo esc_html( $efc_line ); ?></p>
		<?php endforeach; ?>
		<small><?php echo esc_html( wp_timezone_string() ); ?> · <a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a></small>
	</section>
<?php endif;
$efc_end = (int) get_post_meta( $efc_id, '_ef_end_ts', true );
if ( $efc_end && $efc_end < time() ) :
	$efc_gallery = wp_parse_id_list( get_post_meta( $efc_id, '_efc_gallery', true ) );
	?>
	<div class="efc-gallery">
		<?php foreach ( $efc_gallery as $efc_image ) :
			if ( ! $efc_image || ! wp_attachment_is_image( $efc_image ) || 'publish' !== get_post_status( $efc_image ) ) continue;
			$efc_parent = wp_get_post_parent_id( $efc_image );
			if ( $efc_parent && ( ! is_post_publicly_viewable( $efc_parent ) || get_post_field( 'post_password', $efc_parent ) ) ) continue;
			?>
			<a href="<?php echo esc_url( wp_get_attachment_url( $efc_image ) ); ?>" aria-label="<?php echo esc_attr( get_the_title( $efc_image ) ?: __( 'Open photo', 'event-feed-calendar' ) ); ?>"><?php echo wp_get_attachment_image( $efc_image, 'medium' ); ?></a>
		<?php endforeach; ?>
	</div>
<?php endif; ?>
