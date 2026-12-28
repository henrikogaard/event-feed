<?php
/**
 * Upcoming events widget.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LibreEvents_Calendar_Upcoming_Widget extends WP_Widget {

	public function __construct() {
		parent::__construct(
			LibreEvents_Storage::WIDGET,
			__( 'Upcoming Events (LibreEvents Calendar)', 'libreevents-calendar' ),
			array( 'description' => __( 'Shows upcoming events from the calendar.', 'libreevents-calendar' ) )
		);
	}

	public function widget( $args, $instance ) {
		LibreEvents_Calendar::enqueue_styles();
		$title = ! empty( $instance['title'] ) ? $instance['title'] : __( 'Upcoming Events', 'libreevents-calendar' );
		$number = ! empty( $instance['number'] ) ? max( 1, (int) $instance['number'] ) : 5;
		$cat = ! empty( $instance['cat'] ) ? $instance['cat'] : '';

		$tax = array();
		if ( $cat ) {
			$tax[] = array( 'taxonomy' => LibreEvents_Storage::CATEGORY, 'field' => 'slug', 'terms' => sanitize_title( $cat ) );
		}
		$now = ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$ids = LibreEvents_Calendar::range_query( $now, $now + 180 * 86400, $tax, $number );
		$filtered = array();
		foreach ( $ids as $id ) {
			if ( (int) get_post_meta( $id, LibreEvents_Storage::META . 'end_ts', true ) >= $now ) {
				$filtered[] = $id;
			}
			if ( count( $filtered ) >= $number ) {
				break;
			}
		}

		echo wp_kses_post( $args['before_widget'] );
		echo wp_kses_post( $args['before_title'] ) . esc_html( apply_filters( 'widget_title', $title, $instance, $this->id_base ) ) . wp_kses_post( $args['after_title'] );

		if ( empty( $filtered ) ) {
			echo '<p class="efc-empty">' . esc_html__( 'No upcoming events.', 'libreevents-calendar' ) . '</p>';
		} else {
			echo '<ul class="efc-widget-list">';
			foreach ( $filtered as $id ) {
				$row = LibreEvents_Calendar::event_row( $id );
				?>
				<li>
					<a href="<?php echo esc_url( $row['url'] ); ?>"><?php echo esc_html( $row['title'] ); ?></a>
					<span class="efc-widget-when"><?php echo wp_kses_post( $row['when'] ); ?></span>
				</li>
				<?php
			}
			echo '</ul>';
			$archive = get_post_type_archive_link( LibreEvents_Calendar_Post_Types::PTYPE );
			if ( $archive ) {
				echo '<p class="efc-widget-more"><a href="' . esc_url( $archive ) . '">' . esc_html__( 'View calendar &rarr;', 'libreevents-calendar' ) . '</a></p>';
			}
		}
		echo wp_kses_post( $args['after_widget'] );
	}

	public function form( $instance ) {
		$title  = ! empty( $instance['title'] ) ? $instance['title'] : __( 'Upcoming Events', 'libreevents-calendar' );
		$number = ! empty( $instance['number'] ) ? (int) $instance['number'] : 5;
		$cat    = ! empty( $instance['cat'] ) ? $instance['cat'] : '';
		$terms  = get_terms( array( 'taxonomy' => LibreEvents_Storage::CATEGORY, 'hide_empty' => false ) );
		?>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>"><?php esc_html_e( 'Title:', 'libreevents-calendar' ); ?></label>
			<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" type="text" value="<?php echo esc_attr( $title ); ?>" />
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'number' ) ); ?>"><?php esc_html_e( 'Number of events:', 'libreevents-calendar' ); ?></label>
			<input class="tiny-text" id="<?php echo esc_attr( $this->get_field_id( 'number' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'number' ) ); ?>" type="number" min="1" max="20" value="<?php echo esc_attr( (string) $number ); ?>" />
		</p>
		<p>
			<label for="<?php echo esc_attr( $this->get_field_id( 'cat' ) ); ?>"><?php esc_html_e( 'Category:', 'libreevents-calendar' ); ?></label>
			<?php if ( is_wp_error( $terms ) || empty( $terms ) ) : ?>
				<input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'cat' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'cat' ) ); ?>" type="text" value="<?php echo esc_attr( $cat ); ?>" />
			<?php else : ?>
				<select class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'cat' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'cat' ) ); ?>">
					<option value=""><?php esc_html_e( 'All categories', 'libreevents-calendar' ); ?></option>
					<?php foreach ( $terms as $term ) : ?>
						<option value="<?php echo esc_attr( $term->slug ); ?>" <?php selected( $cat, $term->slug ); ?>><?php echo esc_html( $term->name ); ?></option>
					<?php endforeach; ?>
				</select>
			<?php endif; ?>
		</p>
		<?php
	}

	public function update( $new_instance, $old_instance ) {
		$instance = $old_instance;
		$instance['title'] = sanitize_text_field( $new_instance['title'] );
		$instance['number'] = max( 1, min( 20, (int) $new_instance['number'] ) );
		$instance['cat'] = sanitize_title( $new_instance['cat'] );
		return $instance;
	}
}
