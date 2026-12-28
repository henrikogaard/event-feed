<?php
/**
 * Single event template.
 * Available for theme overrides at yourtheme/libreevents-calendar/single-event.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

wp_enqueue_script( 'libreevents-subscribe', plugins_url( 'assets/subscribe.js', LIBREEVENTS_CALENDAR_PLUGIN_FILE ), array(), filemtime( LIBREEVENTS_CALENDAR_PATH . 'assets/subscribe.js' ), true );
get_header();
while ( have_posts() ) :
	the_post();
	$libreevents_calendar_details = LibreEvents_Calendar::event_details( get_the_ID() );
	?>
	<article <?php post_class( 'efc-single' ); ?>>
		<?php
		$libreevents_calendar_schema = LibreEvents_Calendar::event_schema( get_the_ID() );
		if ( $libreevents_calendar_schema ) {
			echo '<script type="application/ld+json">' . wp_json_encode( $libreevents_calendar_schema ) . '</script>';
		}
		?>
		<header class="efc-single-header">
			<h1 class="efc-single-title"><?php the_title(); ?></h1>
			<?php $libreevents_calendar_photo = LibreEvents_Calendar::photo( get_the_ID(), 'large' ); ?>
			<?php if ( $libreevents_calendar_photo && ! post_password_required() ) : ?>
				<img class="efc-single-cover" src="<?php echo esc_url( $libreevents_calendar_photo ); ?>" alt="" referrerpolicy="no-referrer" />
			<?php endif; ?>
			<?php LibreEvents_Calendar::details_markup( $libreevents_calendar_details ); ?>
		</header>
		<?php if ( ! post_password_required() && 'publish' === get_post_status() ) require LIBREEVENTS_CALENDAR_PATH . 'templates/participate.php'; ?>
		<div class="efc-single-content">
			<?php the_content(); ?>
		</div>
		<?php
		if ( comments_open() || get_comments_number() ) {
			comments_template();
		}
		?>
		<p class="efc-back"><a href="<?php echo esc_url( get_post_type_archive_link( LibreEvents_Calendar_Post_Types::PTYPE ) ); ?>">&laquo; <?php esc_html_e( 'Back to the calendar', 'libreevents-calendar' ); ?></a></p>
	</article>
	<?php
endwhile;
get_footer();
