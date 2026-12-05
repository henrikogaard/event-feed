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
$efc_ym = isset( $_GET['efm'] ) && preg_match( '/^20\d{2}-(0[1-9]|1[0-2])$/', $_GET['efm'] )
	? $_GET['efm']
	: ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m' );
$efc_day = isset( $_GET['efday'] ) && preg_match( '/^20\d{2}-\d{2}-\d{2}$/', $_GET['efday'] )
	? $_GET['efday']
	: '';
$efc_page = isset( $_GET['efp'] ) ? max( 1, (int) $_GET['efp'] ) : 1;
$efc_base = EFC_Calendar::archive_url();

$efc_cat = '';
$efc_venue = '';
if ( is_tax() ) {
	$efc_term = get_queried_object();
	if ( $efc_term && ! is_wp_error( $efc_term ) ) {
		if ( 'ef_event_cat' === $efc_term->taxonomy ) {
			$efc_cat = $efc_term->slug;
		} elseif ( 'ef_venue' === $efc_term->taxonomy ) {
			$efc_venue = $efc_term->slug;
		}
	}
}

get_header();
?>
<div class="efc-wrap">
	<div class="efc-viewswitch">
		<a class="<?php echo 'grid' === $efc_view ? 'active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'efview', 'grid', $efc_base ) ); ?>"><?php esc_html_e( 'Calendar', 'event-feed-calendar' ); ?></a>
		<a class="<?php echo 'list' === $efc_view ? 'active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'efview', 'list', $efc_base ) ); ?>"><?php esc_html_e( 'Upcoming', 'event-feed-calendar' ); ?></a>
	</div>
	<?php
	if ( 'grid' === $efc_view ) {
		$efc_data = EFC_Calendar::month_data( $efc_ym, array(
			'cat'      => $efc_cat,
			'venue'    => $efc_venue,
			'base_url' => $efc_base,
		) );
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
		$efc_data = EFC_Calendar::list_data( array(
			'mode'     => $efc_mode,
			'ym'       => $efc_ym,
			'ymd'      => $efc_day,
			'page'     => $efc_page,
			'cat'      => $efc_cat,
			'venue'    => $efc_venue,
			'base_url' => $efc_base,
		) );
		EFC_Calendar::list_markup( $efc_data );
		if ( 'day' === $efc_mode ) {
			printf( '<p class="efc-back"><a href="%s">&laquo; %s</a></p>', esc_url( add_query_arg( array( 'efview' => 'grid', 'efm' => substr( $efc_day, 0, 7 ), 'efday' => false ), $efc_base ) ), esc_html__( 'Back to calendar', 'event-feed-calendar' ) );
		}
	}
	?>
</div>
<?php
get_footer();
