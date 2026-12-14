<?php if ( ! defined( 'ABSPATH' ) ) exit; ?>
<div class="efc-toolbar">
	<?php if ( $efc_kinds ) : ?>
		<nav class="efc-kinds" aria-label="<?php esc_attr_e( 'Activity type', 'event-feed-calendar' ); ?>">
			<?php foreach ( array( '' => __( 'All', 'event-feed-calendar' ) ) + $efc_kinds as $efc_key => $efc_label ) :
				$efc_link = add_query_arg( array( 'efkind' => $efc_key ?: false, 'efview' => $efc_view, 'efday' => $efc_day ?: false, 'efm' => isset( $_GET['efm'] ) ? $efc_ym : false ), $efc_base ); ?>
				<a <?php if ( $efc_key === $efc_kind ) echo 'aria-current="page"'; ?> href="<?php echo esc_url( $efc_link ); ?>"><?php echo esc_html( $efc_label ); ?></a>
			<?php endforeach; ?>
		</nav>
	<?php endif; ?>
	<div class="efc-viewswitch">
		<a class="<?php echo 'grid' === $efc_view ? 'active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'efview', 'grid', $efc_base ) ); ?>"><?php esc_html_e( 'Calendar', 'event-feed-calendar' ); ?></a>
		<a class="<?php echo 'list' === $efc_view && ! $efc_day ? 'active' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'efview', 'list', $efc_base ) ); ?>"><?php esc_html_e( 'Upcoming', 'event-feed-calendar' ); ?></a>
		<a class="<?php echo $efc_day === wp_date( 'Y-m-d' ) ? 'active' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'efview' => 'list', 'efday' => wp_date( 'Y-m-d' ) ), $efc_base ) ); ?>"><?php esc_html_e( 'Today', 'event-feed-calendar' ); ?></a>
	</div>
	<details class="efc-find" <?php if ( $efc_search || $efc_day ) echo 'open'; ?>>
		<summary><svg width="20" height="20" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" fill="none" aria-hidden="true"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg><?php esc_html_e( 'Search', 'event-feed-calendar' ); ?></summary>
		<form class="efc-search" action="<?php echo esc_url( EFC_Calendar::archive_url() ); ?>" method="get">
			<input type="hidden" name="efview" value="list" />
			<input type="search" name="efq" aria-label="<?php esc_attr_e( 'Search events', 'event-feed-calendar' ); ?>" placeholder="<?php esc_attr_e( 'Search events', 'event-feed-calendar' ); ?>" value="<?php echo esc_attr( $efc_search ); ?>" />
			<input type="hidden" name="efkind" value="<?php echo esc_attr( $efc_kind ); ?>">
			<input type="date" name="efday" aria-label="<?php esc_attr_e( 'Date', 'event-feed-calendar' ); ?>" value="<?php echo esc_attr( $efc_day ); ?>" />
			<button type="submit"><?php esc_html_e( 'Search', 'event-feed-calendar' ); ?></button>
		</form>
		<?php if ( $efc_search || $efc_day ) : ?><a href="<?php echo esc_url( EFC_Calendar::archive_url() ); ?>"><?php esc_html_e( 'Clear filters', 'event-feed-calendar' ); ?></a><?php endif; ?>
	</details>
</div>
