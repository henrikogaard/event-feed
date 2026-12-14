<?php
/**
 * Event archive: month grid or list view.
 * Available for theme overrides at yourtheme/event-feed-calendar/archive.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$efc_settings = EFC_Plugin::settings();
$efc_view = isset( $_GET['efview'] ) && in_array( $_GET['efview'], array( 'grid', 'list' ), true )
	? $_GET['efview']
	: $efc_settings['archive_view'];
$efc_ym = isset( $_GET['efm'] ) && is_string( $_GET['efm'] ) && preg_match( '/^20\d{2}-(0[1-9]|1[0-2])$/', $_GET['efm'] )
	? $_GET['efm']
	: ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m' );
$efc_day = isset( $_GET['efday'] ) && EFC_Calendar::day_range_ts( $_GET['efday'] )
	? $_GET['efday']
	: '';
$efc_page = isset( $_GET['efp'] ) ? max( 1, (int) $_GET['efp'] ) : 1;
$efc_base = EFC_Calendar::archive_url();
$efc_legacy = get_query_var( 'efc_legacy_view' );
if ( $efc_legacy && ! isset( $_GET['efview'] ) ) {
	$efc_view = 'maned' === $efc_legacy ? 'grid' : 'list';
	if ( 'i-dag' === $efc_legacy ) {
		$efc_day = wp_date( 'Y-m-d' );
	}
}
$efc_search = sanitize_text_field( wp_unslash( $_GET['efq'] ?? '' ) );
if ( '' !== $efc_search ) {
	$efc_base = add_query_arg( 'efq', rawurlencode( $efc_search ), $efc_base );
}
$efc_organizer = '';

$efc_cat = '';
$efc_venue = '';
if ( is_tax() ) {
	$efc_term = get_queried_object();
	if ( $efc_term && ! is_wp_error( $efc_term ) ) {
		if ( 'ef_event_cat' === $efc_term->taxonomy ) {
			$efc_cat = $efc_term->slug;
		} elseif ( 'ef_venue' === $efc_term->taxonomy ) {
			$efc_venue = $efc_term->slug;
		} elseif ( 'ef_organizer' === $efc_term->taxonomy ) {
			$efc_organizer = $efc_term->slug;
		}
	}
}

$efc_kinds = wp_list_pluck( EFC_Plugin::filters(), 'label' );
$efc_kind = sanitize_key( $_GET['efkind'] ?? '' );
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
wp_enqueue_script( 'efc-subscribe', plugins_url( 'assets/subscribe.js', EFC_PLUGIN_FILE ), array(), filemtime( EFC_PATH . 'assets/subscribe.js' ), true );
get_header();
?>
<main class="efc-wrap" id="site-content">
	<div class="efc-heading">
		<h1><?php echo is_tax() ? esc_html( single_term_title( '', false ) ) : esc_html__( 'Events', 'event-feed-calendar' ); ?></h1>
		<?php require EFC_PATH . 'templates/subscribe.php'; ?>
	</div>
	<?php require EFC_PATH . 'templates/alerts.php'; ?>
	<?php
	if ( 'grid' === $efc_view ) {
		require EFC_PATH . 'templates/toolbar.php';
		$efc_data = EFC_Calendar::month_data( $efc_ym, $efc_filters );
		if ( $efc_data ) {
			EFC_Calendar::grid_markup( $efc_data );
		}
	} else {
		if ( '' !== $efc_day ) {
			$efc_mode = 'day';
		} elseif ( isset( $_GET['efm'] ) ) {
			$efc_mode = 'month';
		} else {
			$efc_mode = 'upcoming';
		}
		$efc_data = EFC_Calendar::list_data( $efc_filters + array(
			'mode' => $efc_mode, 'ym' => $efc_ym, 'ymd' => $efc_day, 'page' => $efc_page, 'days' => 366 * 3,
		) );
		$efc_upcoming = 'upcoming' === $efc_mode;
		$efc_notice = $efc_upcoming && $efc_settings['notice_title'] && ! is_tax() && ! $efc_search && ( ! $efc_kind || $efc_settings['notice_filter'] === $efc_kind );
		if ( $efc_notice && ! $efc_data['rows'] ) {
			require EFC_PATH . 'templates/schedule.php';
		}
		require EFC_PATH . 'templates/toolbar.php';
		if ( $efc_upcoming && ! $efc_data['rows'] ) {
			?>
			<div class="efc-quiet">
				<span><svg width="17" height="17" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" fill="none" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18M8 15h1m5 0h1"/></svg><?php echo $efc_search ? esc_html__( 'No events found.', 'event-feed-calendar' ) : esc_html__( 'No upcoming events.', 'event-feed-calendar' ); ?></span>
				<?php if ( $efc_settings['email_alerts'] ) : ?>
					<a class="efc-notify" href="#efc-follow"><svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M18 9a6 6 0 10-12 0c0 5-2.6 6-2.6 8h17.2C20.6 15 18 14 18 9ZM10 21h4M12 2v1"/></svg><?php esc_html_e( 'Notify me', 'event-feed-calendar' ); ?></a>
				<?php endif; ?>
			</div>
			<?php
		} else {
			$efc_data['featured'] = $efc_upcoming && 1 === $efc_page;
			EFC_Calendar::list_markup( $efc_data );
		}
		if ( $efc_upcoming ) {
			EFC_Hub::map( $efc_data['rows'] );
			if ( $efc_notice && $efc_data['rows'] ) {
				require EFC_PATH . 'templates/schedule.php';
			}
			$efc_past = EFC_Calendar::list_data( $efc_filters + array(
				'mode' => 'past', 'per_page' => 4, 'page' => max( 1, absint( $_GET['efpast'] ?? 1 ) ),
			) );
			if ( $efc_past['rows'] ) {
				$efc_past['progressive'] = true;
				echo '<div id="efc-past">';
				EFC_Calendar::list_markup( $efc_past );
				echo '</div>';
			}
		}
		if ( 'day' === $efc_mode ) {
			printf( '<p class="efc-back"><a href="%s">&laquo; %s</a></p>', esc_url( add_query_arg( array( 'efview' => 'grid', 'efm' => substr( $efc_day, 0, 7 ), 'efday' => false ), $efc_base ) ), esc_html__( 'Back to calendar', 'event-feed-calendar' ) );
		}
	}
	?>
</main>
<?php
get_footer();
