<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap" id="efc-subscribers">
	<h1><?php esc_html_e( 'Subscribers', 'event-feed-calendar' ); ?></h1>
	<?php if ( isset( $messages[ $result ] ) ) : ?>
		<div class="notice <?php echo in_array( $result, array( 'invalid', 'failed', 'error' ), true ) ? 'notice-error' : 'notice-success'; ?> is-dismissible">
			<p><?php echo esc_html( $messages[ $result ] ); ?></p>
		</div>
	<?php endif; ?>
	<p>
		<strong><?php echo esc_html( $enabled ? __( 'Alerts enabled', 'event-feed-calendar' ) : __( 'Alerts disabled', 'event-feed-calendar' ) ); ?></strong>
		&middot; <?php
		/* translators: %s: Date and time of the last accepted email. */
		printf( esc_html__( 'Last notification accepted by WordPress: %s', 'event-feed-calendar' ), esc_html( self::date( $last ) ) ); ?>
		&middot; <a href="<?php echo esc_url( Event_Feed_Calendar_Admin::page_url() ); ?>"><?php esc_html_e( 'Settings', 'event-feed-calendar' ); ?></a>
	</p>
	<nav class="nav-tab-wrapper">
		<?php foreach ( $tabs as $event_feed_calendar_key => $event_feed_calendar_label ) : ?>
			<a class="nav-tab<?php echo $event_feed_calendar_key === $view ? ' nav-tab-active' : ''; ?>" <?php if ( $event_feed_calendar_key === $view ) echo 'aria-current="page"'; ?> href="<?php echo esc_url( self::url( $event_feed_calendar_key ) ); ?>"><?php echo esc_html( $event_feed_calendar_label ); ?></a>
		<?php endforeach; ?>
	</nav>
	<?php if ( 'history' === $view ) : ?>
		<p><?php esc_html_e( 'Counts cover event alerts since tracking began. WordPress acceptance does not guarantee inbox delivery. Test messages and invitations are excluded.', 'event-feed-calendar' ); ?></p>
		<?php $event_feed_calendar_columns = array( __( 'Event', 'event-feed-calendar' ), __( 'Last attempt', 'event-feed-calendar' ), __( 'Recipients', 'event-feed-calendar' ), __( 'Accepted', 'event-feed-calendar' ), __( 'Failed', 'event-feed-calendar' ) ); ?>
	<?php else : ?>
		<div class="efc-list-tools">
			<form method="post" action="<?php echo esc_url( self::url( $view ) ); ?>" role="search">
				<?php wp_nonce_field( 'efc_list_subscribers', '_efc_list_nonce', false ); ?>
				<input class="efc-search-email" name="efc_search" type="search" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search by email', 'event-feed-calendar' ); ?>" aria-label="<?php esc_attr_e( 'Search by email', 'event-feed-calendar' ); ?>">
				<button class="button"><?php esc_html_e( 'Search', 'event-feed-calendar' ); ?></button>
				<?php if ( '' !== $search ) : ?>
					<a class="button" href="<?php echo esc_url( self::url( $view ) ); ?>"><?php esc_html_e( 'Clear', 'event-feed-calendar' ); ?></a>
				<?php endif; ?>
			</form>
			<?php if ( 'confirmed' === $view ) : ?>
				<form method="post" action="<?php echo esc_url( $action ); ?>">
					<?php self::action_fields( 'export' ); ?>
					<button class="button"><?php esc_html_e( 'Export all confirmed (CSV)', 'event-feed-calendar' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
		<?php if ( $enabled ) : ?>
			<details class="efc-invite">
				<summary><?php esc_html_e( 'Invite a subscriber', 'event-feed-calendar' ); ?></summary>
				<p><?php esc_html_e( 'The recipient must confirm within 24 hours to receive event alerts.', 'event-feed-calendar' ); ?></p>
				<form method="post" action="<?php echo esc_url( $action ); ?>">
					<?php self::action_fields( 'invite' ); ?>
					<input type="email" required name="email" maxlength="254" autocomplete="off" aria-label="<?php esc_attr_e( 'Email address', 'event-feed-calendar' ); ?>" placeholder="<?php esc_attr_e( 'Email address', 'event-feed-calendar' ); ?>">
					<button class="button button-primary"><?php esc_html_e( 'Send confirmation', 'event-feed-calendar' ); ?></button>
				</form>
			</details>
		<?php endif; ?>
		<?php $event_feed_calendar_columns = array( __( 'Email address', 'event-feed-calendar' ), 'confirmed' === $view ? __( 'Confirmed on', 'event-feed-calendar' ) : __( 'Expires', 'event-feed-calendar' ), __( 'Actions', 'event-feed-calendar' ) ); ?>
	<?php endif; ?>
	<div class="efc-table-wrap">
		<table class="widefat striped">
			<thead><tr>
				<?php foreach ( $event_feed_calendar_columns as $event_feed_calendar_column ) : ?>
					<th scope="col"><?php echo esc_html( $event_feed_calendar_column ); ?></th>
				<?php endforeach; ?>
			</tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="<?php echo count( $event_feed_calendar_columns ); ?>"><?php echo esc_html( 'history' === $view ? __( 'No event notifications recorded yet.', 'event-feed-calendar' ) : __( 'No matching subscribers.', 'event-feed-calendar' ) ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $rows as $event_feed_calendar_id => $event_feed_calendar_row ) : ?>
				<tr>
					<?php if ( 'history' === $view ) : ?>
						<td data-label="<?php echo esc_attr( $event_feed_calendar_columns[ 0 ] ); ?>"><?php echo esc_html( get_the_title( $event_feed_calendar_id ) ?: '#' . $event_feed_calendar_id ); ?></td>
						<td data-label="<?php echo esc_attr( $event_feed_calendar_columns[ 1 ] ); ?>"><?php echo esc_html( self::date( $event_feed_calendar_row['attempted'] ) ); ?></td>
						<td data-label="<?php echo esc_attr( $event_feed_calendar_columns[ 2 ] ); ?>"><?php echo (int) ( $event_feed_calendar_row['accepted'] + $event_feed_calendar_row['failed'] ); ?></td>
						<td data-label="<?php echo esc_attr( $event_feed_calendar_columns[ 3 ] ); ?>"><?php echo (int) $event_feed_calendar_row['accepted']; ?></td>
						<td data-label="<?php echo esc_attr( $event_feed_calendar_columns[ 4 ] ); ?>"><?php echo (int) $event_feed_calendar_row['failed']; ?></td>
					<?php else : ?>
						<?php $event_feed_calendar_op = 'confirmed' === $view ? 'remove' : 'cancel'; ?>
						<td data-label="<?php echo esc_attr( $event_feed_calendar_columns[ 0 ] ); ?>"><?php echo esc_html( $event_feed_calendar_row['email'] ); ?></td>
						<td data-label="<?php echo esc_attr( $event_feed_calendar_columns[ 1 ] ); ?>"><?php echo esc_html( self::date( 'confirmed' === $view ? $event_feed_calendar_row['confirmed'] : $event_feed_calendar_row['expires'] ) ); ?></td>
						<td data-label="<?php echo esc_attr( $event_feed_calendar_columns[ 2 ] ); ?>">
							<details>
								<summary><?php echo esc_html( 'remove' === $event_feed_calendar_op ? __( 'Remove subscriber', 'event-feed-calendar' ) : __( 'Cancel request', 'event-feed-calendar' ) ); ?></summary>
								<form method="post" action="<?php echo esc_url( $action ); ?>">
									<input type="hidden" name="action" value="efc_manage_subscribers">
									<input type="hidden" name="operation" value="<?php echo esc_attr( $event_feed_calendar_op ); ?>">
									<input type="hidden" name="subscriber" value="<?php echo esc_attr( $event_feed_calendar_id ); ?>">
									<input type="hidden" name="_efc_nonce" value="<?php echo esc_attr( wp_create_nonce( self::action_key( $event_feed_calendar_op, $event_feed_calendar_id, $event_feed_calendar_row ) ) ); ?>">
									<p><?php
									/* translators: %s: Email address to remove. */
									printf( esc_html__( 'Remove %s from this list?', 'event-feed-calendar' ), esc_html( $event_feed_calendar_row['email'] ) ); ?></p>
									<button class="button"><?php esc_html_e( 'Confirm removal', 'event-feed-calendar' ); ?></button>
								</form>
							</details>
						</td>
					<?php endif; ?>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
	</div>
	<?php if ( $pages > 1 ) : ?>
		<form class="efc-list-pages" method="post" action="<?php echo esc_url( self::url( $view ) ); ?>">
			<input type="hidden" name="_efc_list_nonce" value="<?php echo esc_attr( wp_create_nonce( 'efc_list_subscribers' ) ); ?>">
			<input type="hidden" name="efc_search" value="<?php echo esc_attr( $search ); ?>">
			<button class="button" name="efc_page" value="<?php echo esc_attr( $page - 1 ); ?>" <?php disabled( $page <= 1 ); ?>><?php esc_html_e( 'Previous', 'event-feed-calendar' ); ?></button>
			<?php
			/* translators: 1: Current page, 2: Total number of pages. */
			echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'event-feed-calendar' ), $page, $pages ) ); ?>
			<button class="button" name="efc_page" value="<?php echo esc_attr( $page + 1 ); ?>" <?php disabled( $page >= $pages ); ?>><?php esc_html_e( 'Next', 'event-feed-calendar' ); ?></button>
		</form>
	<?php endif; ?>
</div>
