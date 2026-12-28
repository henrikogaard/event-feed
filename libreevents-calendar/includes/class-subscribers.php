<?php
/** Administrator-only subscriber list, invitations and event mail history. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LibreEvents_Calendar_Subscribers {
	const SLUG = 'libreevents-subscribers';
	const PAGE_SIZE = 25;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_libreevents_manage_subscribers', array( __CLASS__, 'handle' ) );
	}

	public static function menu() {
		$title = __( 'Subscribers', 'libreevents-calendar' );
		$hook = add_submenu_page( 'edit.php?post_type=' . LibreEvents_Storage::EVENT, $title, $title, 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
		if ( $hook ) {
			add_action( 'admin_enqueue_scripts', static function ( $screen ) use ( $hook ) {
				if ( $screen === $hook ) {
					wp_enqueue_style( 'libreevents-subscribers', plugins_url( 'assets/subscribers.css', LIBREEVENTS_CALENDAR_PLUGIN_FILE ), array(), LIBREEVENTS_CALENDAR_VERSION );
				}
			} );
		}
	}

	private static function url( $view ) {
		return add_query_arg( array( 'page' => self::SLUG, 'view' => $view ), admin_url( 'edit.php?post_type=' . LibreEvents_Storage::EVENT ) );
	}

	private static function authorize( $valid = true ) {
		if ( ! $valid || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You cannot manage these subscriptions.', 'libreevents-calendar' ), '', array( 'response' => 403 ) );
		}
	}

	private static function date( $timestamp ) {
		return $timestamp ? wp_date( get_option( 'date_format' ) . ' H:i', $timestamp ) : '—';
	}

	// Read in bounded chunks. The export uses the same rows as the confirmed tab.
	private static function records( $prefix ) {
		global $wpdb;
		$before = PHP_INT_MAX;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT option_id, option_name, option_value FROM $wpdb->options
				WHERE option_name LIKE %s AND option_id < %d ORDER BY option_id DESC LIMIT 200",
				$wpdb->esc_like( $prefix ) . '%', $before
			) );
			foreach ( $rows as $row ) {
				$before = (int) $row->option_id;
				$id = substr( $row->option_name, strlen( $prefix ) );
				yield $id => maybe_unserialize( $row->option_value );
			}
		} while ( count( $rows ) === 200 );
	}

	private static function pending() {
		$generation = LibreEvents_Calendar_Plugin::settings()['email_alerts'];
		$external = wp_using_ext_object_cache();
		$prefix = $external ? 'libreevents_pending_ref_' : '_transient_libreevents_pending_';
		foreach ( self::records( $prefix ) as $id => $value ) {
			$row = get_transient( 'libreevents_pending_' . $id );
			if ( ! $row ) {
				if ( $external ) {
					delete_option( $prefix . $id );
				}
				continue;
			}
			// Requests from before this screen was installed only have a WP timeout.
			$expires = $row['expires'] ?? (int) get_option( '_transient_timeout_libreevents_pending_' . $id );
			if ( $generation && $generation === $row['generation'] && $expires > time() ) {
				yield $id => $row + array( 'expires' => $expires );
			}
		}
	}

	private static function action_key( $op, $id, $row ) {
		// An old tab must not remove a new subscription for the same address.
		return 'libreevents_' . $op . '_' . $id . '_' . ( $row['salt'] ?? $row['proof'] );
	}

	public static function handle() {
		self::authorize( 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) );
		$op = sanitize_key( wp_unslash( $_POST['operation'] ?? '' ) );
		$nonce = sanitize_text_field( wp_unslash( $_POST['_libreevents_nonce'] ?? '' ) );
		$view = 'confirmed';
		if ( 'remove' === $op || 'cancel' === $op ) {
			$id = sanitize_text_field( wp_unslash( $_POST['subscriber'] ?? '' ) );
			self::authorize( preg_match( '/^[a-f0-9]{64}$/D', $id ) );
			$row = 'remove' === $op ? get_option( LibreEvents_Calendar_Alerts::PREFIX . $id ) : get_transient( 'libreevents_pending_' . $id );
			self::authorize( $row && wp_verify_nonce( $nonce, self::action_key( $op, $id, $row ) ) );
			if ( 'remove' === $op ) {
				$result = delete_option( LibreEvents_Calendar_Alerts::PREFIX . $id ) ? 'removed' : 'error';
				if ( 'removed' === $result ) LibreEvents_Calendar_Alerts::forget_pending( $id );
			} else {
				$view = 'pending';
				LibreEvents_Calendar_Alerts::forget_pending( $id );
				$result = get_transient( 'libreevents_pending_' . $id ) ? 'error' : 'cancelled';
			}
		} else {
			self::authorize( in_array( $op, array( 'invite', 'export' ), true ) && wp_verify_nonce( $nonce, 'libreevents_' . $op ) );
			if ( 'export' === $op ) {
				nocache_headers();
				header( 'Content-Type: text/csv; charset=utf-8' );
				header( 'Content-Disposition: attachment; filename="subscribers.csv"' );
				self::write_csv( fopen( 'php://output', 'w' ) );
				exit;
			}
			$view = 'pending';
			$result = 'invalid';
			if ( is_string( $_POST['email'] ?? null ) ) {
				$email = sanitize_email( wp_unslash( $_POST['email'] ) );
				if ( wp_slash( $email ) === $_POST['email'] ) {
					$result = LibreEvents_Calendar_Alerts::request_confirmation( $email );
				}
			}
		}
		wp_safe_redirect( add_query_arg( 'result', $result, self::url( $view ) ), 303 );
		exit;
	}

	public static function write_csv( $stream ) {
		self::authorize();
		fputcsv( $stream, array( __( 'Email address', 'libreevents-calendar' ), __( 'Confirmed on', 'libreevents-calendar' ) ), ',', '"', '' );
		foreach ( self::records( LibreEvents_Calendar_Alerts::PREFIX ) as $row ) {
			$email = $row['email'];
			// Valid addresses can begin with spreadsheet formula characters.
			if ( preg_match( '/^[=+\-@]/', $email ) ) {
				$email = "'" . $email;
			}
			fputcsv( $stream, array( $email, wp_date( DATE_ATOM, $row['confirmed'] ) ), ',', '"', '' );
		}
	}

	private static function action_fields( $op ) {
		echo '<input type="hidden" name="action" value="libreevents_manage_subscribers">';
		echo '<input type="hidden" name="operation" value="' . esc_attr( $op ) . '">';
		echo '<input type="hidden" name="_libreevents_nonce" value="' . esc_attr( wp_create_nonce( 'libreevents_' . $op ) ) . '">';
	}

	public static function render() {
		self::authorize();
		if ( isset( $_POST['libreevents_search'] ) || isset( $_POST['libreevents_page'] ) ) {
			self::authorize( wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_libreevents_list_nonce'] ?? '' ) ), 'libreevents_list_subscribers' ) );
		}
		$view = sanitize_key( wp_unslash( $_GET['view'] ?? '' ) );
		$view = in_array( $view, array( 'pending', 'history' ), true ) ? $view : 'confirmed';
		$search = 'history' === $view ? '' : sanitize_text_field( wp_unslash( $_POST['libreevents_search'] ?? '' ) );
		$page = max( 1, absint( wp_unslash( $_POST['libreevents_page'] ?? 1 ) ) );
		$totals = array( 'confirmed' => 0, 'pending' => 0 );
		$rows = array();
		$matches = 0;
		foreach ( array( 'confirmed' => self::records( LibreEvents_Calendar_Alerts::PREFIX ), 'pending' => self::pending() ) as $kind => $records ) {
			foreach ( $records as $id => $row ) {
				$totals[ $kind ]++;
				if ( $kind !== $view || ( '' !== $search && false === stripos( $row['email'], $search ) ) ) {
					continue;
				}
				if ( intdiv( $matches++, self::PAGE_SIZE ) === $page - 1 ) {
					$rows[ $id ] = $row;
				}
			}
		}
		$last = 0;
		foreach ( self::records( 'libreevents_history_' ) as $id => $row ) {
			$last = max( $last, $row['last'] );
			if ( 'history' === $view ) {
				$rows[ $id ] = $row;
			}
		}
		if ( 'history' === $view ) {
			uasort( $rows, static function ( $a, $b ) {
				return $b['attempted'] <=> $a['attempted'];
			} );
			$matches = count( $rows );
			$rows = array_slice( $rows, ( $page - 1 ) * self::PAGE_SIZE, self::PAGE_SIZE, true );
		}
		$pages = (int) ceil( $matches / self::PAGE_SIZE );
		$enabled = (bool) LibreEvents_Calendar_Plugin::settings()['email_alerts'];
		$action = admin_url( 'admin-post.php' );
		$tabs = array(
			'confirmed' => __( 'Confirmed', 'libreevents-calendar' ) . ' (' . $totals['confirmed'] . ')',
			'pending'   => __( 'Pending', 'libreevents-calendar' ) . ' (' . $totals['pending'] . ')',
			'history'   => __( 'Notification history', 'libreevents-calendar' ),
		);
		$messages = array(
			'requested' => __( 'Confirmation requested. Existing subscribers and recent requests are skipped.', 'libreevents-calendar' ),
			'removed'   => __( 'Subscription removed.', 'libreevents-calendar' ),
			'cancelled' => __( 'Confirmation request cancelled.', 'libreevents-calendar' ),
			'invalid'   => __( 'Check the email address and make sure alerts are enabled.', 'libreevents-calendar' ),
			'failed'    => __( 'Could not send confirmation. Please try again later.', 'libreevents-calendar' ),
			'error'     => __( 'Could not remove this record. Please try again.', 'libreevents-calendar' ),
		);
		$result = sanitize_key( wp_unslash( $_GET['result'] ?? '' ) );
		require LIBREEVENTS_CALENDAR_PATH . 'templates/subscribers.php';
	}
}
