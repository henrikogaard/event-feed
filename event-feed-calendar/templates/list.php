<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="efc-list">
	<?php if ( ! empty( $data['title'] ) ) : ?>
		<h2 class="efc-list-title"><?php echo esc_html( $data['title'] ); ?>
			<?php if ( ! empty( $data['progressive'] ) && $data['found'] > count( $data['rows'] ) ) : ?>
				<small><span class="efc-count"><?php echo count( $data['rows'] ); ?></span> <?php esc_html_e( 'of', 'event-feed-calendar' ); ?> <?php echo (int) $data['found']; ?></small>
			<?php endif; ?>
		</h2>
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
							<span class="efc-date"><b><?php echo esc_html( $row['day'] ); ?></b><?php echo esc_html( $row['month'] ); ?></span>
							<span class="efc-cover" aria-hidden="true">
								<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 6q2.5-3 5 0t5 0 5 0 5 0M2 12q2.5-3 5 0t5 0 5 0 5 0M2 18q2.5-3 5 0t5 0 5 0 5 0"/></svg>
								<?php if ( $photo ) : ?><img <?php if ( ! $feature ) echo 'loading="lazy"'; ?> referrerpolicy="no-referrer" src="<?php echo esc_url( $photo, array( 'https' ) ); ?>" alt="" /><?php endif; ?>
							</span>
							<span class="efc-row-main">
								<strong class="efc-row-title"><?php echo esc_html( $row['title'] ); ?></strong>
								<span class="efc-row-when"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><?php echo wp_kses_post( $feature ? $row['when'] : $row['brief'] ); ?></span>
								<?php if ( $row['venue'] ) : ?><span class="efc-row-venue"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.6"/></svg><?php echo esc_html( $row['venue'] ); ?></span><?php endif; ?>
							</span>
						</summary>
						<div class="efc-more-info">
							<?php if ( ! Event_Feed_Calendar_Plugin::settings()['hide_categories'] ) echo wp_kses_post( $row['cats'] ); ?>
							<?php if ( $row['excerpt'] ) : ?><div class="efc-row-excerpt"><?php echo esc_html( wp_trim_words( $row['excerpt'], 30 ) ); ?></div><?php endif; ?>
							<div class="efc-links">
								<a href="<?php echo esc_url( $row['url'] ); ?>"><?php esc_html_e( 'Event details', 'event-feed-calendar' ); ?></a>
								<?php if ( Event_Feed_Calendar_Hub::can_join( $row['id'] ) ) : ?><a href="<?php echo esc_url( $row['url'] . '#efc-rsvp' ); ?>"><?php esc_html_e( 'RSVP', 'event-feed-calendar' ); ?></a><?php endif; ?>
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
