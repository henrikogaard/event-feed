<?php
if ( ! defined( 'ABSPATH' ) ) exit;
$libreevents_calendar_action = LibreEvents_Calendar::archive_url();
// Browsers replace the query string on GET submission, including plain permalink routes.
wp_parse_str( (string) wp_parse_url( $libreevents_calendar_action, PHP_URL_QUERY ), $libreevents_calendar_route );
$libreevents_calendar_route = array_diff_key( array_filter( $libreevents_calendar_route, 'is_string' ), array_flip( array( 'efview', 'efkind', 'efq', 'efday', 'efm', 'efp', 'efpast' ) ) );
?>
<div class="efc-toolbar">
	<?php if ( $efc_kinds ) : ?>
		<form class="efc-kinds" method="get" action="<?php echo esc_url( $libreevents_calendar_action ); ?>">
			<?php foreach ( $libreevents_calendar_route + array( 'efview' => $efc_view, 'efq' => $efc_search, 'efday' => $efc_day, 'efm' => '' !== ( $efc_month ?? LibreEvents_Calendar::query_text( 'efm' ) ) ? $efc_ym : '' ) as $libreevents_calendar_name => $libreevents_calendar_value ) :
				if ( '' === $libreevents_calendar_value ) continue; ?>
				<input type="hidden" name="<?php echo esc_attr( $libreevents_calendar_name ); ?>" value="<?php echo esc_attr( $libreevents_calendar_value ); ?>">
			<?php endforeach; ?>
			<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 7h4m4 0h10M3 17h10m4 0h4"/><circle cx="9" cy="7" r="2"/><circle cx="15" cy="17" r="2"/></svg>
			<select name="efkind" aria-label="<?php esc_attr_e( 'Activity type', 'libreevents-calendar' ); ?>">
				<option value=""><?php esc_html_e( 'All events', 'libreevents-calendar' ); ?></option>
				<?php foreach ( $efc_kinds as $libreevents_calendar_key => $libreevents_calendar_label ) : ?>
					<option value="<?php echo esc_attr( $libreevents_calendar_key ); ?>" <?php selected( $efc_kind, $libreevents_calendar_key ); ?>><?php echo esc_html( $libreevents_calendar_label ); ?></option>
				<?php endforeach; ?>
			</select>
			<noscript><button type="submit"><?php esc_html_e( 'Search', 'libreevents-calendar' ); ?></button></noscript>
		</form>
	<?php endif; ?>
	<div class="efc-viewswitch">
		<a <?php if ( 'list' === $efc_view ) echo 'aria-current="page"'; ?> href="<?php echo esc_url( add_query_arg( 'efview', 'list', $efc_base ) ); ?>">
			<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 6h13M8 12h13M8 18h13M3 6h.5M3 12h.5M3 18h.5"/></svg>
			<span><?php esc_html_e( 'Upcoming', 'libreevents-calendar' ); ?></span>
		</a>
		<a <?php if ( 'grid' === $efc_view ) echo 'aria-current="page"'; ?> href="<?php echo esc_url( add_query_arg( 'efview', 'grid', $efc_base ) ); ?>">
			<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18M8 15h1m5 0h1"/></svg>
			<span><?php esc_html_e( 'Calendar', 'libreevents-calendar' ); ?></span>
		</a>
	</div>
	<details class="efc-find" <?php if ( '' !== $efc_search || $efc_day ) echo 'open'; ?>>
		<summary aria-label="<?php esc_attr_e( 'Search events', 'libreevents-calendar' ); ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg></summary>
		<form class="efc-search" action="<?php echo esc_url( $libreevents_calendar_action ); ?>" method="get">
			<?php foreach ( $libreevents_calendar_route as $libreevents_calendar_name => $libreevents_calendar_value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $libreevents_calendar_name ); ?>" value="<?php echo esc_attr( $libreevents_calendar_value ); ?>">
			<?php endforeach; ?>
			<input type="hidden" name="efview" value="list">
			<input type="hidden" name="efkind" value="<?php echo esc_attr( $efc_kind ); ?>">
			<input type="search" name="efq" aria-label="<?php esc_attr_e( 'Search events', 'libreevents-calendar' ); ?>" placeholder="<?php esc_attr_e( 'Search events', 'libreevents-calendar' ); ?>" value="<?php echo esc_attr( $efc_search ); ?>">
			<input type="date" name="efday" aria-label="<?php esc_attr_e( 'Date', 'libreevents-calendar' ); ?>" value="<?php echo esc_attr( $efc_day ); ?>">
			<button type="submit"><?php esc_html_e( 'Search', 'libreevents-calendar' ); ?></button>
			<a href="<?php echo esc_url( add_query_arg( array( 'efview' => 'list', 'efday' => wp_date( 'Y-m-d' ) ), $efc_base ) ); ?>"><?php esc_html_e( 'Today', 'libreevents-calendar' ); ?></a>
			<?php if ( $efc_search || $efc_day ) : ?><a href="<?php echo esc_url( LibreEvents_Calendar::archive_url() ); ?>"><?php esc_html_e( 'Clear filters', 'libreevents-calendar' ); ?></a><?php endif; ?>
		</form>
	</details>
</div>
