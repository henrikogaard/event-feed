<?php if ( ! defined( 'ABSPATH' ) ) exit; ?>
<section class="efc-schedule<?php echo 'diving' === $efc_settings['notice_art'] ? ' efc-diving' : ''; ?>">
	<h2><?php echo esc_html( $efc_settings['notice_title'] ); ?></h2>
	<?php foreach ( array_filter( explode( "\n", $efc_settings['notice_times'] ) ) as $event_feed_calendar_slot ) :
		$event_feed_calendar_parts = array_map( 'trim', explode( '|', $event_feed_calendar_slot, 2 ) );
		?>
		<div><strong><?php echo esc_html( $event_feed_calendar_parts[0] ); ?></strong> <?php echo esc_html( $event_feed_calendar_parts[1] ?? '' ); ?></div>
	<?php endforeach; ?>
	<?php echo wp_kses_post( wpautop( $efc_settings['notice_text'] ) ); ?>
</section>
