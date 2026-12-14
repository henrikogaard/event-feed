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
	<form class="efc-search" action="<?php echo esc_url( EFC_Calendar::archive_url() ); ?>" method="get">
		<input type="hidden" name="efview" value="list" />
		<input type="search" name="efq" aria-label="<?php esc_attr_e( 'Search events', 'event-feed-calendar' ); ?>" placeholder="<?php esc_attr_e( 'Search events', 'event-feed-calendar' ); ?>" value="<?php echo esc_attr( $efc_search ); ?>" />
		<?php if ( $efc_kinds ) : ?>
			<select name="efkind" aria-label="<?php esc_attr_e( 'Activity type', 'event-feed-calendar' ); ?>">
				<option value=""><?php esc_html_e( 'All events', 'event-feed-calendar' ); ?></option>
				<?php foreach ( $efc_kinds as $efc_key => $efc_label ) : ?>
					<option value="<?php echo esc_attr( $efc_key ); ?>" <?php selected( $efc_key, $efc_kind ); ?>><?php echo esc_html( $efc_label ); ?></option>
				<?php endforeach; ?>
			</select>
		<?php endif; ?>
		<input type="date" name="efday" aria-label="<?php esc_attr_e( 'Date', 'event-feed-calendar' ); ?>" value="<?php echo esc_attr( $efc_day ); ?>" />
		<button type="submit"><?php esc_html_e( 'Search', 'event-feed-calendar' ); ?></button>
	</form>
	<div class="efc-viewswitch">
		<a class="<?php echo 'grid' === $efc_view ? 'active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'efview', 'grid', $efc_base ) ); ?>"><?php esc_html_e( 'Calendar', 'event-feed-calendar' ); ?></a>
		<a class="<?php echo 'list' === $efc_view && ! $efc_day ? 'active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'efview', 'list', $efc_base ) ); ?>"><?php esc_html_e( 'Upcoming', 'event-feed-calendar' ); ?></a>
		<a class="<?php echo $efc_day ? 'active' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'efview' => 'list', 'efday' => wp_date( 'Y-m-d' ) ), $efc_base ) ); ?>"><?php esc_html_e( 'Today', 'event-feed-calendar' ); ?></a>
	</div>
	<?php
	if ( 'grid' === $efc_view ) {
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
		EFC_Calendar::list_markup( $efc_data );
		if ( 'upcoming' === $efc_mode ) {
			if ( $efc_settings['notice_title'] && ! is_tax() && ! $efc_search && ( ! $efc_kind || $efc_settings['notice_filter'] === $efc_kind ) ) {
				?>
				<section class="efc-schedule">
					<h2><?php echo esc_html( $efc_settings['notice_title'] ); ?></h2>
					<?php foreach ( array_filter( explode( "\n", $efc_settings['notice_times'] ) ) as $efc_slot ) :
						$efc_parts = array_map( 'trim', explode( '|', $efc_slot, 2 ) );
						?>
						<div><strong><?php echo esc_html( $efc_parts[0] ); ?></strong> <?php echo esc_html( $efc_parts[1] ?? '' ); ?></div>
					<?php endforeach; ?>
					<?php echo wp_kses_post( wpautop( $efc_settings['notice_text'] ) ); ?>
				</section>
				<?php
			}
			$efc_past = EFC_Calendar::list_data( $efc_filters + array(
				'mode' => 'past', 'per_page' => 6, 'page' => max( 1, absint( $_GET['efpast'] ?? 1 ) ),
			) );
			if ( $efc_past['rows'] ) {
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
