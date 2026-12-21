<?php
/**
 * Single event template.
 * Available for theme overrides at yourtheme/event-feed-calendar/single-event.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

wp_enqueue_script( 'efc-subscribe', plugins_url( 'assets/subscribe.js', EVENT_FEED_CALENDAR_PLUGIN_FILE ), array(), filemtime( EVENT_FEED_CALENDAR_PATH . 'assets/subscribe.js' ), true );
get_header();
while ( have_posts() ) :
	the_post();
	$event_feed_calendar_details = Event_Feed_Calendar::event_details( get_the_ID() );
	?>
	<article <?php post_class( 'efc-single' ); ?>>
		<?php
		$event_feed_calendar_schema = Event_Feed_Calendar::event_schema( get_the_ID() );
		if ( $event_feed_calendar_schema ) {
			echo '<script type="application/ld+json">' . wp_json_encode( $event_feed_calendar_schema ) . '</script>';
		}
		?>
		<header class="efc-single-header">
			<h1 class="efc-single-title"><?php the_title(); ?></h1>
			<?php $event_feed_calendar_photo = Event_Feed_Calendar::photo( get_the_ID(), 'large' ); ?>
			<?php if ( $event_feed_calendar_photo && ! post_password_required() ) : ?>
				<img class="efc-single-cover" src="<?php echo esc_url( $event_feed_calendar_photo ); ?>" alt="" referrerpolicy="no-referrer" />
			<?php endif; ?>
			<?php Event_Feed_Calendar::details_markup( $event_feed_calendar_details ); ?>
		</header>
		<?php if ( ! post_password_required() && 'publish' === get_post_status() ) require EVENT_FEED_CALENDAR_PATH . 'templates/participate.php'; ?>
		<div class="efc-single-content">
			<?php the_content(); ?>
		</div>
		<?php
		if ( comments_open() || get_comments_number() ) {
			comments_template();
		}
		?>
		<p class="efc-back"><a href="<?php echo esc_url( get_post_type_archive_link( Event_Feed_Calendar_Post_Types::PTYPE ) ); ?>">&laquo; <?php esc_html_e( 'Back to the calendar', 'event-feed-calendar' ); ?></a></p>
	</article>
	<?php
endwhile;
get_footer();
