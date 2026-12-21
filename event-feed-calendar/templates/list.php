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
			<?php foreach ( $data['rows'] as $event_feed_calendar_index => $event_feed_calendar_row ) :
				$event_feed_calendar_feature = ! empty( $data['featured'] ) && 0 === $event_feed_calendar_index;
				$event_feed_calendar_photo = $event_feed_calendar_feature ? self::photo( $event_feed_calendar_row['id'], 'large' ) : $event_feed_calendar_row['photo'];
				?>
				<li class="efc-row<?php if ( $event_feed_calendar_feature ) echo ' efc-feature'; ?>">
					<details <?php if ( $event_feed_calendar_feature ) echo 'open'; ?>>
						<summary>
							<span class="efc-date" aria-hidden="true"><b><?php echo esc_html( $event_feed_calendar_row['day'] ); ?></b><?php echo esc_html( $event_feed_calendar_row['month'] ); ?></span>
							<span class="efc-cover" aria-hidden="true">
								<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 6q2.5-3 5 0t5 0 5 0 5 0M2 12q2.5-3 5 0t5 0 5 0 5 0M2 18q2.5-3 5 0t5 0 5 0 5 0"/></svg>
								<?php if ( $event_feed_calendar_photo ) : ?><img <?php if ( ! $event_feed_calendar_feature ) echo 'loading="lazy"'; ?> referrerpolicy="no-referrer" src="<?php echo esc_url( $event_feed_calendar_photo, array( 'https' ) ); ?>" alt="" /><?php endif; ?>
							</span>
							<span class="efc-row-main">
								<?php if ( ! empty( $event_feed_calendar_row['links']['attribution'] ) ) : ?>
									<span class="efc-attribution"><?php echo esc_html( $event_feed_calendar_row['links']['attribution'] ); ?></span>
								<?php endif; ?>
								<strong class="efc-row-title"><?php echo esc_html( $event_feed_calendar_row['title'] ); ?></strong>
								<span class="efc-row-when"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg><?php echo wp_kses_post( $event_feed_calendar_feature ? $event_feed_calendar_row['when'] : $event_feed_calendar_row['brief'] ); ?></span>
								<?php if ( $event_feed_calendar_row['venue'] ) : ?><span class="efc-row-venue"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 10c0 5-8 12-8 12S4 15 4 10a8 8 0 1 1 16 0Z"/><circle cx="12" cy="10" r="2.6"/></svg><?php echo esc_html( $event_feed_calendar_row['venue'] ); ?></span><?php endif; ?>
							</span>
						</summary>
						<div class="efc-more-info">
							<?php if ( ! Event_Feed_Calendar_Plugin::settings()['hide_categories'] ) echo wp_kses_post( $event_feed_calendar_row['cats'] ); ?>
							<?php if ( $event_feed_calendar_row['excerpt'] ) : ?><div class="efc-row-excerpt"><?php echo esc_html( wp_trim_words( $event_feed_calendar_row['excerpt'], 30 ) ); ?></div><?php endif; ?>
							<div class="efc-links">
								<a href="<?php echo esc_url( $event_feed_calendar_row['url'] ); ?>"><?php esc_html_e( 'Event details', 'event-feed-calendar' ); ?></a>
								<?php $event_feed_calendar_mode = Event_Feed_Calendar_Hub::registration_mode( $event_feed_calendar_row['id'] ); ?>
								<?php if ( $event_feed_calendar_mode ) : ?>
									<a href="<?php echo esc_url( $event_feed_calendar_row['url'] . '#efc-rsvp' ); ?>"><?php
										echo 'waitlist' === $event_feed_calendar_mode ? esc_html__( 'Join the waiting list', 'event-feed-calendar' ) : esc_html__( 'RSVP', 'event-feed-calendar' );
									?></a>
								<?php endif; ?>
							</div>
							<?php self::event_links( $event_feed_calendar_row['links'] ); ?>
						</div>
					</details>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
	<?php echo wp_kses_post( $data['pagination'] ); ?>
</section>
