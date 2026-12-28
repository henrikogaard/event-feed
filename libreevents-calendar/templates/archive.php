<?php
/**
 * Event archive: month grid or list view.
 * Available for theme overrides at yourtheme/libreevents-calendar/archive.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// WordPress includes the archive at global scope. Keep its filters and partials local.
( static function () {
	$efc_settings = LibreEvents_Calendar_Plugin::settings();
	$efc_requested_view = LibreEvents_Calendar::query_text( 'efview' );
	$efc_view = in_array( $efc_requested_view, array( 'grid', 'list' ), true ) ? $efc_requested_view : $efc_settings['archive_view'];
	$efc_month = LibreEvents_Calendar::query_text( 'efm' );
	$efc_ym = LibreEvents_Calendar::month_range_ts( $efc_month ) ? $efc_month : wp_date( 'Y-m' );
	$efc_day = LibreEvents_Calendar::query_text( 'efday' );
	$efc_day = LibreEvents_Calendar::day_range_ts( $efc_day ) ? $efc_day : '';
	$efc_page = max( 1, (int) LibreEvents_Calendar::query_text( 'efp' ) );
	$efc_base = LibreEvents_Calendar::archive_url();
	$efc_legacy = get_query_var( 'libreevents_legacy_view' );
	if ( $efc_legacy && '' === $efc_requested_view ) {
		$efc_view = 'maned' === $efc_legacy ? 'grid' : 'list';
		if ( 'i-dag' === $efc_legacy ) {
			$efc_day = wp_date( 'Y-m-d' );
		}
	}
	$efc_search = LibreEvents_Calendar::query_text( 'efq' );
	if ( '' !== $efc_search ) {
		$efc_base = add_query_arg( 'efq', rawurlencode( $efc_search ), $efc_base );
	}
	$efc_organizer = '';

	$efc_cat = '';
	$efc_venue = '';
	if ( is_tax() ) {
		$efc_term = get_queried_object();
		if ( $efc_term && ! is_wp_error( $efc_term ) ) {
			if ( LibreEvents_Storage::CATEGORY === $efc_term->taxonomy ) {
				$efc_cat = $efc_term->slug;
			} elseif ( LibreEvents_Storage::VENUE === $efc_term->taxonomy ) {
				$efc_venue = $efc_term->slug;
			} elseif ( LibreEvents_Storage::ORGANIZER === $efc_term->taxonomy ) {
				$efc_organizer = $efc_term->slug;
			}
		}
	}

	$efc_kinds = wp_list_pluck( LibreEvents_Calendar_Plugin::filters(), 'label' );
	$efc_kind = sanitize_key( LibreEvents_Calendar::query_text( 'efkind' ) );
	if ( ! isset( $efc_kinds[ $efc_kind ] ) ) {
		$efc_kind = '';
	}
	if ( $efc_kind ) {
		$efc_base = add_query_arg( 'efkind', $efc_kind, $efc_base );
	}
	$efc_filters = array(
		'cat' => $efc_cat, 'venue' => $efc_venue, 'organizer' => $efc_organizer,
		'kind' => $efc_kind, 'search' => $efc_search, 'base_url' => $efc_base,
	);
	wp_enqueue_script( 'libreevents-subscribe', plugins_url( 'assets/subscribe.js', LIBREEVENTS_CALENDAR_PLUGIN_FILE ), array(), filemtime( LIBREEVENTS_CALENDAR_PATH . 'assets/subscribe.js' ), true );
	get_header();
	?>
	<main class="efc-wrap" id="site-content">
		<div class="efc-heading">
			<h1><?php echo is_tax() ? esc_html( single_term_title( '', false ) ) : esc_html__( 'Events', 'libreevents-calendar' ); ?></h1>
			<?php require LIBREEVENTS_CALENDAR_PATH . 'templates/subscribe.php'; ?>
		</div>
		<?php require LIBREEVENTS_CALENDAR_PATH . 'templates/alerts.php'; ?>
		<?php
		if ( 'grid' === $efc_view ) {
			require LIBREEVENTS_CALENDAR_PATH . 'templates/toolbar.php';
			$efc_data = LibreEvents_Calendar::month_data( $efc_ym, $efc_filters );
			if ( $efc_data ) {
				LibreEvents_Calendar::grid_markup( $efc_data );
			}
		} else {
			if ( '' !== $efc_day ) {
				$efc_mode = 'day';
			} elseif ( '' !== $efc_month ) {
				$efc_mode = 'month';
			} else {
				$efc_mode = 'upcoming';
			}
			$efc_data = LibreEvents_Calendar::list_data( $efc_filters + array(
				'mode' => $efc_mode, 'ym' => $efc_ym, 'ymd' => $efc_day, 'page' => $efc_page, 'days' => 366 * 3,
			) );
			$efc_upcoming = 'upcoming' === $efc_mode;
			$efc_notice = $efc_upcoming && $efc_settings['notice_title'] && ! is_tax() && ! $efc_search && ( ! $efc_kind || $efc_settings['notice_filter'] === $efc_kind );
			if ( $efc_notice && ! $efc_data['rows'] ) {
				require LIBREEVENTS_CALENDAR_PATH . 'templates/schedule.php';
			}
			require LIBREEVENTS_CALENDAR_PATH . 'templates/toolbar.php';
			if ( $efc_upcoming && ! $efc_data['rows'] ) {
				?>
				<div class="efc-quiet">
					<span><svg width="17" height="17" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18M8 15h1m5 0h1"/></svg><?php echo $efc_search ? esc_html__( 'No events found.', 'libreevents-calendar' ) : esc_html__( 'No upcoming events.', 'libreevents-calendar' ); ?></span>
					<?php if ( $efc_settings['email_alerts'] ) : ?>
						<a class="efc-notify" href="#efc-follow"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M18 9a6 6 0 10-12 0c0 5-2.6 6-2.6 8h17.2C20.6 15 18 14 18 9ZM10 21h4M12 2v1"/></svg><?php esc_html_e( 'Notify me', 'libreevents-calendar' ); ?></a>
					<?php endif; ?>
				</div>
				<?php
			} else {
				$efc_data['featured'] = $efc_upcoming && 1 === $efc_page;
				LibreEvents_Calendar::list_markup( $efc_data );
			}
			if ( $efc_upcoming ) {
				LibreEvents_Calendar_Hub::map( $efc_data['rows'] );
				if ( $efc_notice && $efc_data['rows'] ) {
					require LIBREEVENTS_CALENDAR_PATH . 'templates/schedule.php';
				}
				$efc_past = LibreEvents_Calendar::list_data( $efc_filters + array(
					'mode' => 'past', 'per_page' => 4, 'page' => max( 1, absint( LibreEvents_Calendar::query_text( 'efpast', 1 ) ) ),
				) );
				if ( $efc_past['rows'] ) {
					$efc_past['progressive'] = true;
					echo '<div id="efc-past">';
					LibreEvents_Calendar::list_markup( $efc_past );
					echo '</div>';
				}
			}
			if ( 'day' === $efc_mode ) {
				printf( '<p class="efc-back"><a href="%s">&laquo; %s</a></p>', esc_url( add_query_arg( array( 'efview' => 'grid', 'efm' => substr( $efc_day, 0, 7 ), 'efday' => false ), $efc_base ) ), esc_html__( 'Back to calendar', 'libreevents-calendar' ) );
			}
		}
		?>
	</main>
	<?php
	get_footer();
} )();
