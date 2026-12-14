<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<style>
	#efc-subscribers .efc-search-email { width: 16em; max-width: 100%; }
	#efc-subscribers td { overflow-wrap: anywhere; }
	@media screen and (max-width: 680px) {
		#efc-subscribers .efc-search-email { flex: 1 1 12em; min-width: 0; }
		#efc-subscribers thead { position: absolute; clip-path: inset(50%); width: 1px; height: 1px; overflow: hidden; }
		#efc-subscribers tr, #efc-subscribers td { display: block; }
		#efc-subscribers td[data-label] { display: grid; grid-template-columns: minmax(0, 32%) minmax(0, 1fr); gap: 8px; }
		#efc-subscribers td[data-label]::before { content: attr(data-label); font-weight: 600; }
	}
</style>
<div class="wrap" id="efc-subscribers">
	<h1><?php esc_html_e( 'Subscribers', 'event-feed-calendar' ); ?></h1>
	<?php if ( isset( $messages[ $result ] ) ) : ?>
		<div class="notice <?php echo in_array( $result, array( 'invalid', 'failed', 'error' ), true ) ? 'notice-error' : 'notice-success'; ?> is-dismissible">
			<p><?php echo esc_html( $messages[ $result ] ); ?></p>
		</div>
	<?php endif; ?>
	<p>
		<strong><?php echo esc_html( $enabled ? __( 'Alerts enabled', 'event-feed-calendar' ) : __( 'Alerts disabled', 'event-feed-calendar' ) ); ?></strong>
		&middot; <?php printf( esc_html__( 'Last notification accepted by WordPress: %s', 'event-feed-calendar' ), esc_html( self::date( $last ) ) ); ?>
		&middot; <a href="<?php echo esc_url( EFC_Admin::page_url() ); ?>"><?php esc_html_e( 'Settings', 'event-feed-calendar' ); ?></a>
	</p>
	<nav class="nav-tab-wrapper">
		<?php foreach ( $tabs as $key => $label ) : ?>
			<a class="nav-tab<?php echo $key === $view ? ' nav-tab-active' : ''; ?>" <?php if ( $key === $view ) echo 'aria-current="page"'; ?> href="<?php echo esc_url( self::url( $key ) ); ?>"><?php echo esc_html( $label ); ?></a>
		<?php endforeach; ?>
	</nav>
	<?php if ( 'history' === $view ) : ?>
		<p><?php esc_html_e( 'Counts cover event alerts since tracking began. WordPress acceptance does not guarantee inbox delivery. Test messages and invitations are excluded.', 'event-feed-calendar' ); ?></p>
		<?php $columns = array( __( 'Event', 'event-feed-calendar' ), __( 'Last attempt', 'event-feed-calendar' ), __( 'Recipients', 'event-feed-calendar' ), __( 'Accepted', 'event-feed-calendar' ), __( 'Failed', 'event-feed-calendar' ) ); ?>
	<?php else : ?>
		<div style="display:flex;flex-wrap:wrap;align-items:center;gap:12px;margin:16px 0">
			<form method="post" action="<?php echo esc_url( self::url( $view ) ); ?>" role="search" style="display:flex;gap:6px;flex-wrap:wrap">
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
			<details style="margin:0 0 18px">
				<summary style="cursor:pointer;color:#135e96;font-weight:600"><?php esc_html_e( 'Invite a subscriber', 'event-feed-calendar' ); ?></summary>
				<p><?php esc_html_e( 'The recipient must confirm within 24 hours to receive event alerts.', 'event-feed-calendar' ); ?></p>
				<form method="post" action="<?php echo esc_url( $action ); ?>">
					<?php self::action_fields( 'invite' ); ?>
					<input type="email" required name="email" maxlength="254" autocomplete="off" aria-label="<?php esc_attr_e( 'Email address', 'event-feed-calendar' ); ?>" placeholder="<?php esc_attr_e( 'Email address', 'event-feed-calendar' ); ?>">
					<button class="button button-primary"><?php esc_html_e( 'Send confirmation', 'event-feed-calendar' ); ?></button>
				</form>
			</details>
		<?php endif; ?>
		<?php $columns = array( __( 'Email address', 'event-feed-calendar' ), 'confirmed' === $view ? __( 'Confirmed on', 'event-feed-calendar' ) : __( 'Expires', 'event-feed-calendar' ), __( 'Actions', 'event-feed-calendar' ) ); ?>
	<?php endif; ?>
	<div style="overflow-x:auto">
		<table class="widefat striped">
			<thead><tr>
				<?php foreach ( $columns as $column ) : ?>
					<th scope="col"><?php echo esc_html( $column ); ?></th>
				<?php endforeach; ?>
			</tr></thead>
			<tbody>
			<?php if ( ! $rows ) : ?>
				<tr><td colspan="<?php echo count( $columns ); ?>"><?php echo esc_html( 'history' === $view ? __( 'No event notifications recorded yet.', 'event-feed-calendar' ) : __( 'No matching subscribers.', 'event-feed-calendar' ) ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $rows as $id => $row ) : ?>
				<tr>
					<?php if ( 'history' === $view ) : ?>
						<td data-label="<?php echo esc_attr( $columns[ 0 ] ); ?>"><?php echo esc_html( get_the_title( $id ) ?: '#' . $id ); ?></td>
						<td data-label="<?php echo esc_attr( $columns[ 1 ] ); ?>"><?php echo esc_html( self::date( $row['attempted'] ) ); ?></td>
						<td data-label="<?php echo esc_attr( $columns[ 2 ] ); ?>"><?php echo (int) ( $row['accepted'] + $row['failed'] ); ?></td>
						<td data-label="<?php echo esc_attr( $columns[ 3 ] ); ?>"><?php echo (int) $row['accepted']; ?></td>
						<td data-label="<?php echo esc_attr( $columns[ 4 ] ); ?>"><?php echo (int) $row['failed']; ?></td>
					<?php else : ?>
						<?php $op = 'confirmed' === $view ? 'remove' : 'cancel'; ?>
						<td data-label="<?php echo esc_attr( $columns[ 0 ] ); ?>"><?php echo esc_html( $row['email'] ); ?></td>
						<td data-label="<?php echo esc_attr( $columns[ 1 ] ); ?>"><?php echo esc_html( self::date( 'confirmed' === $view ? $row['confirmed'] : $row['expires'] ) ); ?></td>
						<td data-label="<?php echo esc_attr( $columns[ 2 ] ); ?>">
							<details>
								<summary style="cursor:pointer;color:#b32d2e"><?php echo esc_html( 'remove' === $op ? __( 'Remove subscriber', 'event-feed-calendar' ) : __( 'Cancel request', 'event-feed-calendar' ) ); ?></summary>
								<form method="post" action="<?php echo esc_url( $action ); ?>">
									<input type="hidden" name="action" value="efc_manage_subscribers">
									<input type="hidden" name="operation" value="<?php echo esc_attr( $op ); ?>">
									<input type="hidden" name="subscriber" value="<?php echo esc_attr( $id ); ?>">
									<input type="hidden" name="_efc_nonce" value="<?php echo esc_attr( wp_create_nonce( self::action_key( $op, $id, $row ) ) ); ?>">
									<p><?php printf( esc_html__( 'Remove %s from this list?', 'event-feed-calendar' ), esc_html( $row['email'] ) ); ?></p>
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
		<form method="post" action="<?php echo esc_url( self::url( $view ) ); ?>" style="margin-top:12px">
			<input type="hidden" name="efc_search" value="<?php echo esc_attr( $search ); ?>">
			<button class="button" name="efc_page" value="<?php echo $page - 1; ?>" <?php disabled( $page <= 1 ); ?>><?php esc_html_e( 'Previous', 'event-feed-calendar' ); ?></button>
			<?php printf( esc_html__( 'Page %1$d of %2$d', 'event-feed-calendar' ), $page, $pages ); ?>
			<button class="button" name="efc_page" value="<?php echo $page + 1; ?>" <?php disabled( $page >= $pages ); ?>><?php esc_html_e( 'Next', 'event-feed-calendar' ); ?></button>
		</form>
	<?php endif; ?>
</div>
