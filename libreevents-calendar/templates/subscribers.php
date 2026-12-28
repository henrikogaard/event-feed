<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<div class="wrap" id="libreevents-subscribers">
	<h1><?php esc_html_e( 'Subscribers', 'libreevents-calendar' ); ?></h1>
	<?php if ( isset( $messages[ $result ] ) ) : ?>
		<div class="notice <?php echo in_array( $result, array( 'invalid', 'failed', 'error' ), true ) ? 'notice-error' : 'notice-success'; ?> is-dismissible">
			<p><?php echo esc_html( $messages[ $result ] ); ?></p>
		</div>
	<?php endif; ?>
	<p>
		<strong><?php echo esc_html( $enabled ? __( 'Alerts enabled', 'libreevents-calendar' ) : __( 'Alerts disabled', 'libreevents-calendar' ) ); ?></strong>
		&middot; <?php
		/* translators: %s: Date and time of the last accepted email. */
		printf( esc_html__( 'Last notification accepted by WordPress: %s', 'libreevents-calendar' ), esc_html( self::date( $last ) ) ); ?>
		&middot; <a href="<?php echo esc_url( LibreEvents_Calendar_Admin::page_url() ); ?>"><?php esc_html_e( 'Settings', 'libreevents-calendar' ); ?></a>
	</p>
	<nav class="nav-tab-wrapper">
		<?php foreach ( $tabs as $libreevents_calendar_key => $libreevents_calendar_label ) : ?>
			<a class="nav-tab<?php echo $libreevents_calendar_key === $view ? ' nav-tab-active' : ''; ?>" <?php if ( $libreevents_calendar_key === $view ) echo 'aria-current="page"'; ?> href="<?php echo esc_url( self::url( $libreevents_calendar_key ) ); ?>"><?php echo esc_html( $libreevents_calendar_label ); ?></a>
		<?php endforeach; ?>
	</nav>
	<?php if ( 'history' === $view ) : ?>
		<p><?php esc_html_e( 'Counts cover event alerts since tracking began. WordPress acceptance does not guarantee inbox delivery. Test messages and invitations are excluded.', 'libreevents-calendar' ); ?></p>
		<?php $libreevents_calendar_columns = array( __( 'Event', 'libreevents-calendar' ), __( 'Last attempt', 'libreevents-calendar' ), __( 'Recipients', 'libreevents-calendar' ), __( 'Accepted', 'libreevents-calendar' ), __( 'Failed', 'libreevents-calendar' ) ); ?>
	<?php else : ?>
		<div class="efc-list-tools">
			<form method="post" action="<?php echo esc_url( self::url( $view ) ); ?>" role="search">
				<?php wp_nonce_field( 'libreevents_list_subscribers', '_libreevents_list_nonce', false ); ?>
				<input class="efc-search-email" name="libreevents_search" type="search" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search by email', 'libreevents-calendar' ); ?>" aria-label="<?php esc_attr_e( 'Search by email', 'libreevents-calendar' ); ?>">
				<button class="button"><?php esc_html_e( 'Search', 'libreevents-calendar' ); ?></button>
				<?php if ( '' !== $search ) : ?>
					<a class="button" href="<?php echo esc_url( self::url( $view ) ); ?>"><?php esc_html_e( 'Clear', 'libreevents-calendar' ); ?></a>
				<?php endif; ?>
			</form>
			<?php if ( 'confirmed' === $view ) : ?>
				<form method="post" action="<?php echo esc_url( $action ); ?>">
					<?php self::action_fields( 'export' ); ?>
					<button class="button"><?php esc_html_e( 'Export all confirmed (CSV)', 'libreevents-calendar' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
		<?php if ( $enabled ) : ?>
			<details class="efc-invite">
				<summary><?php esc_html_e( 'Invite a subscriber', 'libreevents-calendar' ); ?></summary>
				<p><?php esc_html_e( 'The recipient must confirm within 24 hours to receive event alerts.', 'libreevents-calendar' ); ?></p>
				<form method="post" action="<?php echo esc_url( $action ); ?>">
					<?php self::action_fields( 'invite' ); ?>
					<input type="email" required name="email" maxlength="254" autocomplete="off" aria-label="<?php esc_attr_e( 'Email address', 'libreevents-calendar' ); ?>" placeholder="<?php esc_attr_e( 'Email address', 'libreevents-calendar' ); ?>">
					<button class="button button-primary"><?php esc_html_e( 'Send confirmation', 'libreevents-calendar' ); ?></button>
				</form>
			</details>
		<?php endif; ?>
		<?php $libreevents_calendar_columns = array( __( 'Email address', 'libreevents-calendar' ), 'confirmed' === $view ? __( 'Confirmed on', 'libreevents-calendar' ) : __( 'Expires', 'libreevents-calendar' ), __( 'Actions', 'libreevents-calendar' ) ); ?>
	<?php endif; ?>
	<div class="efc-table-wrap">
		<table class="widefat striped">
			<thead><tr>
				<?php foreach ( $libreevents_calendar_columns as $libreevents_calendar_column ) : ?>
					<th scope="col"><?php echo esc_html( $libreevents_calendar_column ); ?></th>
				<?php endforeach; ?>
			</tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="<?php echo count( $libreevents_calendar_columns ); ?>"><?php echo esc_html( 'history' === $view ? __( 'No event notifications recorded yet.', 'libreevents-calendar' ) : __( 'No matching subscribers.', 'libreevents-calendar' ) ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $rows as $libreevents_calendar_id => $libreevents_calendar_row ) : ?>
				<tr>
					<?php if ( 'history' === $view ) : ?>
						<td data-label="<?php echo esc_attr( $libreevents_calendar_columns[ 0 ] ); ?>"><?php echo esc_html( get_the_title( $libreevents_calendar_id ) ?: '#' . $libreevents_calendar_id ); ?></td>
						<td data-label="<?php echo esc_attr( $libreevents_calendar_columns[ 1 ] ); ?>"><?php echo esc_html( self::date( $libreevents_calendar_row['attempted'] ) ); ?></td>
						<td data-label="<?php echo esc_attr( $libreevents_calendar_columns[ 2 ] ); ?>"><?php echo (int) ( $libreevents_calendar_row['accepted'] + $libreevents_calendar_row['failed'] ); ?></td>
						<td data-label="<?php echo esc_attr( $libreevents_calendar_columns[ 3 ] ); ?>"><?php echo (int) $libreevents_calendar_row['accepted']; ?></td>
						<td data-label="<?php echo esc_attr( $libreevents_calendar_columns[ 4 ] ); ?>"><?php echo (int) $libreevents_calendar_row['failed']; ?></td>
					<?php else : ?>
						<?php $libreevents_calendar_op = 'confirmed' === $view ? 'remove' : 'cancel'; ?>
						<td data-label="<?php echo esc_attr( $libreevents_calendar_columns[ 0 ] ); ?>"><?php echo esc_html( $libreevents_calendar_row['email'] ); ?></td>
						<td data-label="<?php echo esc_attr( $libreevents_calendar_columns[ 1 ] ); ?>"><?php echo esc_html( self::date( 'confirmed' === $view ? $libreevents_calendar_row['confirmed'] : $libreevents_calendar_row['expires'] ) ); ?></td>
						<td data-label="<?php echo esc_attr( $libreevents_calendar_columns[ 2 ] ); ?>">
							<details>
								<summary><?php echo esc_html( 'remove' === $libreevents_calendar_op ? __( 'Remove subscriber', 'libreevents-calendar' ) : __( 'Cancel request', 'libreevents-calendar' ) ); ?></summary>
								<form method="post" action="<?php echo esc_url( $action ); ?>">
									<input type="hidden" name="action" value="libreevents_manage_subscribers">
									<input type="hidden" name="operation" value="<?php echo esc_attr( $libreevents_calendar_op ); ?>">
									<input type="hidden" name="subscriber" value="<?php echo esc_attr( $libreevents_calendar_id ); ?>">
									<input type="hidden" name="_libreevents_nonce" value="<?php echo esc_attr( wp_create_nonce( self::action_key( $libreevents_calendar_op, $libreevents_calendar_id, $libreevents_calendar_row ) ) ); ?>">
									<p><?php
									/* translators: %s: Email address to remove. */
									printf( esc_html__( 'Remove %s from this list?', 'libreevents-calendar' ), esc_html( $libreevents_calendar_row['email'] ) ); ?></p>
									<button class="button"><?php esc_html_e( 'Confirm removal', 'libreevents-calendar' ); ?></button>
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
			<input type="hidden" name="_libreevents_list_nonce" value="<?php echo esc_attr( wp_create_nonce( 'libreevents_list_subscribers' ) ); ?>">
			<input type="hidden" name="libreevents_search" value="<?php echo esc_attr( $search ); ?>">
			<button class="button" name="libreevents_page" value="<?php echo esc_attr( $page - 1 ); ?>" <?php disabled( $page <= 1 ); ?>><?php esc_html_e( 'Previous', 'libreevents-calendar' ); ?></button>
			<?php
			/* translators: 1: Current page, 2: Total number of pages. */
			echo esc_html( sprintf( __( 'Page %1$d of %2$d', 'libreevents-calendar' ), $page, $pages ) ); ?>
			<button class="button" name="libreevents_page" value="<?php echo esc_attr( $page + 1 ); ?>" <?php disabled( $page >= $pages ); ?>><?php esc_html_e( 'Next', 'libreevents-calendar' ); ?></button>
		</form>
	<?php endif; ?>
</div>
