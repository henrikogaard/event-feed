<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="efc-list">
	<?php if ( ! empty( $data['title'] ) ) : ?>
		<h2 class="efc-list-title"><?php echo esc_html( $data['title'] ); ?></h2>
	<?php endif; ?>
	<?php if ( empty( $data['rows'] ) ) : ?>
		<p class="efc-empty"><?php
			if ( 'upcoming' === $data['mode'] ) {
				esc_html_e( 'No upcoming events.', 'event-feed-calendar' );
			} else {
				esc_html_e( 'No events found.', 'event-feed-calendar' );
			}
		?></p>
	<?php else : ?>
		<ul>
			<?php foreach ( $data['rows'] as $row ) : ?>
				<li class="efc-row">
					<div class="efc-cover" aria-hidden="true">
						<span><?php echo esc_html( $row['month'] ); ?><b><?php echo esc_html( $row['day'] ); ?></b></span>
						<?php if ( $row['photo'] ) : ?>
							<img loading="lazy" referrerpolicy="no-referrer" src="<?php echo esc_url( $row['photo'], array( 'https' ) ); ?>" alt="" />
						<?php endif; ?>
					</div>
					<div class="efc-row-main">
						<div class="efc-row-when"><?php echo wp_kses_post( $row['when'] ); ?></div>
						<a class="efc-row-title" href="<?php echo esc_url( $row['url'] ); ?>"><?php echo esc_html( $row['title'] ); ?></a>
						<?php if ( $row['venue'] ) : ?>
							<div class="efc-row-venue"><?php echo esc_html( $row['venue'] ); ?></div>
						<?php endif; ?>
						<?php if ( ! EFC_Plugin::settings()['hide_categories'] ) { echo wp_kses_post( $row['cats'] ); } ?>
						<?php if ( $row['excerpt'] ) : ?>
							<div class="efc-row-excerpt"><?php echo esc_html( wp_trim_words( $row['excerpt'], 20 ) ); ?></div>
						<?php endif; ?>
						<?php self::event_links( $row['links'] ); ?>
					</div>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<?php echo wp_kses_post( $data['pagination'] ); ?>
</section>
