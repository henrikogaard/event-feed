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
			<?php foreach ( $data['rows'] as $index => $row ) :
				$feature = ! empty( $data['featured'] ) && 0 === $index;
				$photo = $feature ? self::photo( $row['id'], 'large' ) : $row['photo'];
				?>
				<li class="efc-row<?php if ( $feature ) echo ' efc-feature'; ?>">
					<details <?php if ( $feature ) echo 'open'; ?>>
						<summary>
							<span class="efc-date" aria-hidden="true"><b><?php echo esc_html( $row['day'] ); ?></b><?php echo esc_html( $row['month'] ); ?></span>
							<span class="efc-cover" aria-hidden="true">
								<span><?php echo esc_html( $row['month'] ); ?><b><?php echo esc_html( $row['day'] ); ?></b></span>
								<?php if ( $photo ) : ?><img <?php if ( ! $feature ) echo 'loading="lazy"'; ?> referrerpolicy="no-referrer" src="<?php echo esc_url( $photo, array( 'https' ) ); ?>" alt="" /><?php endif; ?>
							</span>
							<span class="efc-row-main">
								<strong class="efc-row-title"><?php echo esc_html( $row['title'] ); ?></strong>
								<span class="efc-row-when"><?php echo wp_kses_post( $row['when'] ); ?></span>
								<?php if ( $row['venue'] ) : ?><span class="efc-row-venue"><?php echo esc_html( $row['venue'] ); ?></span><?php endif; ?>
							</span>
						</summary>
						<div class="efc-more-info">
							<?php if ( ! EFC_Plugin::settings()['hide_categories'] ) echo wp_kses_post( $row['cats'] ); ?>
							<?php if ( $row['excerpt'] ) : ?><div class="efc-row-excerpt"><?php echo esc_html( wp_trim_words( $row['excerpt'], 30 ) ); ?></div><?php endif; ?>
							<div class="efc-links">
								<a href="<?php echo esc_url( $row['url'] ); ?>"><?php esc_html_e( 'Event details', 'event-feed-calendar' ); ?></a>
								<?php if ( EFC_Hub::can_join( $row['id'] ) ) : ?><a href="<?php echo esc_url( $row['url'] . '#efc-rsvp' ); ?>"><?php esc_html_e( 'RSVP', 'event-feed-calendar' ); ?></a><?php endif; ?>
							</div>
							<?php self::event_links( $row['links'] ); ?>
						</div>
					</details>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<?php echo wp_kses_post( $data['pagination'] ); ?>
</section>
