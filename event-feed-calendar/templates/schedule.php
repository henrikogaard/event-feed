<?php if ( ! defined( 'ABSPATH' ) ) exit; ?>
<section class="efc-schedule<?php echo 'diving' === $efc_settings['notice_art'] ? ' efc-diving' : ''; ?>">
	<?php if ( ! $efc_data['rows'] ) : ?><small><?php esc_html_e( 'No upcoming events.', 'event-feed-calendar' ); ?></small><?php endif; ?>
	<h2><?php echo esc_html( $efc_settings['notice_title'] ); ?></h2>
	<?php foreach ( array_filter( explode( "\n", $efc_settings['notice_times'] ) ) as $efc_slot ) :
		$efc_parts = array_map( 'trim', explode( '|', $efc_slot, 2 ) );
		?>
		<div><strong><?php echo esc_html( $efc_parts[0] ); ?></strong> <?php echo esc_html( $efc_parts[1] ?? '' ); ?></div>
	<?php endforeach; ?>
	<?php echo wp_kses_post( wpautop( $efc_settings['notice_text'] ) ); ?>
</section>
