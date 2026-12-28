<?php
/**
 * Plugin Name: LibreEvents ICS Sync for The Events Calendar
 * Description: Preview and sync iCalendar (ICS) feeds with The Events Calendar, or import events from a local file.
 * Version: 1.0.3
 * Author: Henrik Øgård
 * Requires at least: 6.9
 * Requires Plugins: the-events-calendar
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: libreevents-ics-sync
 *
 * Copyright (C) 2026 Henrik Øgård
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LIBREEVENTS_SYNC_VERSION', '1.0.3' );
define( 'LIBREEVENTS_SYNC_FILE', __FILE__ );

require_once plugin_dir_path( __FILE__ ) . 'includes/class-ics-parser.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-importer.php';

final class LibreEvents_Sync_Plugin {

	const OPT_SETTINGS = 'libreevents_sync_settings';
	const SLUG         = 'libreevents-ics-sync';
	const CAP          = 'manage_options';
	const CRON         = 'libreevents_sync_cron_import';
	const CRON_SCHED   = 'libreevents_sync_interval';
	const LOCK         = 'libreevents_sync_import_lock';

	/**
	 * Wire up all hooks.
	 */
	public static function init() {
		register_activation_hook( LIBREEVENTS_SYNC_FILE, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( LIBREEVENTS_SYNC_FILE, array( __CLASS__, 'deactivate' ) );

		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( self::CRON, array( __CLASS__, 'cron_run' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'ensure_schedule' ) );

		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_save_settings' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( LIBREEVENTS_SYNC_FILE ), array( __CLASS__, 'action_links' ) );

		add_action( 'admin_post_libreevents_sync_run_now', array( __CLASS__, 'action_run_now' ) );
		add_action( 'admin_post_libreevents_sync_test_feed', array( __CLASS__, 'action_test_feed' ) );
		add_action( 'admin_post_libreevents_sync_upload_file', array( __CLASS__, 'action_upload_file' ) );
		add_action( 'admin_post_libreevents_sync_clear_log', array( __CLASS__, 'action_clear_log' ) );
	}

	/**
	 * @return array
	 */
	public static function defaults() {
		return array(
			'feeds_raw'       => '',
			'interval'        => 3600,
			'post_status'     => 'publish',
			'removal'         => 'draft',
			'backfill_days'   => 30,
			'horizon_months'  => 12,
			'category_default' => '',
		);
	}

	/**
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( self::OPT_SETTINGS, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	/**
	 * Parsed feed list from the settings textarea.
	 *
	 * @return array[] Each: { id, url, category }
	 */
	public static function get_feeds() {
		$settings = self::get_settings();
		$feeds = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $settings['feeds_raw'] ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			$category = '';
			$pos = strpos( $line, '::' );
			if ( false !== $pos ) {
				$category = trim( substr( $line, 0, $pos ) );
				$line = trim( substr( $line, $pos + 2 ) );
			}
			$url = preg_replace( '#^webcal://#i', 'https://', $line );
			if ( ! preg_match( '#^https?://#i', $url ) ) {
				continue;
			}
			$feeds[] = array(
				'id'       => substr( md5( $url ), 0, 12 ),
				'url'      => $url,
				'category' => $category,
			);
		}
		return $feeds;
	}

	// Status and log messages should never repeat a private subscription path or query.
	public static function feed_label( array $feed ) {
		return wp_parse_url( $feed['url'], PHP_URL_HOST ) . ' / ' . $feed['id'];
	}

	public static function activate() {
		if ( self::legacy_active() ) {
			wp_die( esc_html__( 'Deactivate Event Feed Importer before activating LibreEvents ICS Sync. Keep the old plugin installed until your feeds have moved.', 'libreevents-ics-sync' ) );
		}
		self::migrate_options();
		add_option( self::OPT_SETTINGS, self::defaults(), '', 'no' );
		add_option( LibreEvents_Sync_Importer::OPT_STATE, array(), '', 'no' );
		add_option( LibreEvents_Sync_Importer::OPT_LOG, array(), '', 'no' );
		self::reschedule();
	}

	private static function legacy_active() {
		return ( defined( 'EVENT_FEED_IMPORTER_FILE' ) && class_exists( 'Event_Feed_Plugin', false ) )
			|| ( defined( 'EFI_PLUGIN_FILE' ) && class_exists( 'EFI_Plugin', false ) );
	}

	// The old plugin has a different basename. Move its configuration only
	// on first activation, before creating defaults or starting the new job.
	private static function migrate_options() {
		if ( false !== get_option( self::OPT_SETTINGS ) ) {
			return;
		}
		$settings = get_option( 'efi_settings' );
		if ( ! is_array( $settings ) || ! isset( $settings['feeds_raw'], $settings['interval'] )
			|| ! is_string( $settings['feeds_raw'] ) || ! is_numeric( $settings['interval'] ) ) {
			return;
		}

		$options = array(
			'efi_state'    => LibreEvents_Sync_Importer::OPT_STATE,
			'efi_log'      => LibreEvents_Sync_Importer::OPT_LOG,
			'efi_settings' => self::OPT_SETTINGS,
		);
		foreach ( $options as $old => $new ) {
			$value = get_option( $old );
			if ( ! is_array( $value ) ) {
				continue;
			}
			add_option( $new, $value, '', 'no' );
			if ( get_option( $new ) !== $value ) {
				wp_die( esc_html__( 'Could not move your saved import data. Check the database before trying again.', 'libreevents-ics-sync' ) );
			}
		}
		// Do not leave a stale subscription that could return after uninstall.
		foreach ( $options as $old => $new ) {
			if ( is_array( get_option( $old ) ) && get_option( $old ) === get_option( $new ) ) {
				delete_option( $old );
			}
		}
		wp_clear_scheduled_hook( 'efi_cron_import' );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
		delete_transient( self::LOCK );
	}

	/**
	 * @param array $schedules
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$settings = self::get_settings();
		$schedules[ self::CRON_SCHED ] = array(
			'interval' => max( 900, (int) $settings['interval'] ),
			'display'  => 'LibreEvents ICS Sync for The Events Calendar',
		);
		return $schedules;
	}

	public static function reschedule() {
		wp_clear_scheduled_hook( self::CRON );
		self::ensure_schedule();
	}

	// Recover a missing cron entry without resetting an existing run's due time.
	public static function ensure_schedule() {
		// An administrator can reactivate the old plugin after migration.
		if ( self::legacy_active() ) {
			wp_clear_scheduled_hook( self::CRON );
			return;
		}
		if ( ! wp_next_scheduled( self::CRON ) && self::get_feeds() ) {
			wp_schedule_event( time() + 120, self::CRON_SCHED, self::CRON );
		}
	}

	public static function cron_run() {
		if ( self::legacy_active() || ! self::get_feeds() ) {
			return;
		}
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 15 * MINUTE_IN_SECONDS );
		try {
			LibreEvents_Sync_Importer::run_feeds();
		} catch ( Exception $e ) {
			LibreEvents_Sync_Importer::log( __( 'Scheduled import failed.', 'libreevents-ics-sync' ), 'error' );
		} finally {
			delete_transient( self::LOCK );
		}
		self::ensure_schedule();
	}

	/**
	 * @param array $links
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'libreevents-ics-sync' ) . '</a>' );
		return $links;
	}

	/**
	 * Admin page URL (under Events when The Events Calendar is active).
	 *
	 * @return string
	 */
	public static function page_url() {
		if ( post_type_exists( 'tribe_events' ) ) {
			return admin_url( 'edit.php?post_type=tribe_events&page=' . self::SLUG );
		}
		return admin_url( 'options-general.php?page=' . self::SLUG );
	}

	public static function admin_menu() {
		if ( post_type_exists( 'tribe_events' ) ) {
			add_submenu_page(
				'edit.php?post_type=tribe_events',
				'LibreEvents ICS Sync for The Events Calendar',
				esc_html__( 'ICS Feeds', 'libreevents-ics-sync' ),
				self::CAP,
				self::SLUG,
				array( __CLASS__, 'render_page' )
			);
		} else {
			add_options_page(
				'LibreEvents ICS Sync for The Events Calendar',
				esc_html__( 'ICS Feeds', 'libreevents-ics-sync' ),
				self::CAP,
				self::SLUG,
				array( __CLASS__, 'render_page' )
			);
		}
	}

	// Sanitize URLs separately so percent-encoded calendar IDs and tokens survive.
	private static function sanitize_feeds( $input ) {
		$lines = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $input ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] ) {
				// A disabled feed may contain percent-encoded URL components.
				$lines[] = $line;
				continue;
			}
			$parts  = explode( '::', $line, 2 );
			$url    = trim( array_pop( $parts ) );
			$prefix = $parts ? sanitize_text_field( $parts[0] ) . ' :: ' : '';
			$url    = preg_replace( '#^webcal://#i', 'https://', $url );
			if ( ! preg_match( '#^https?://#i', $url ) || ! wp_parse_url( $url, PHP_URL_HOST ) ) {
				wp_die( esc_html__( 'Enter an HTTP, HTTPS or webcal feed URL on each line. Your settings have not changed.', 'libreevents-ics-sync' ) );
			}
			$lines[] = $prefix . esc_url_raw( $url, array( 'http', 'https' ) );
		}
		return trim( implode( "\n", $lines ) );
	}

	/**
	 * Save the settings form (posted from our page).
	 */
	public static function maybe_save_settings() {
		if ( ! isset( $_POST['libreevents_sync_save_settings'] ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'libreevents-ics-sync' ) );
		}
		check_admin_referer( 'libreevents_sync_settings', '_libreevents_sync_nonce' );

		$status   = isset( $_POST['libreevents_sync_post_status'] ) ? sanitize_key( wp_unslash( $_POST['libreevents_sync_post_status'] ) ) : '';
		$removal  = isset( $_POST['libreevents_sync_removal'] ) ? sanitize_key( wp_unslash( $_POST['libreevents_sync_removal'] ) ) : '';
		$interval = isset( $_POST['libreevents_sync_interval'] ) ? (int) $_POST['libreevents_sync_interval'] : 3600;
		$settings = array(
			'feeds_raw'        => self::sanitize_feeds( isset( $_POST['libreevents_sync_feeds'] ) ? wp_strip_all_tags( wp_unslash( $_POST['libreevents_sync_feeds'] ) ) : '' ),
			'interval'         => in_array( $interval, array( 900, 1800, 3600, 21600, 43200, 86400 ), true ) ? $interval : 3600,
			'post_status'      => in_array( $status, array( 'publish', 'draft', 'pending' ), true ) ? $status : 'publish',
			'removal'          => in_array( $removal, array( 'leave', 'draft', 'trash' ), true ) ? $removal : 'draft',
			'backfill_days'    => isset( $_POST['libreevents_sync_backfill'] ) ? max( 0, min( 365, (int) $_POST['libreevents_sync_backfill'] ) ) : 30,
			'horizon_months'   => isset( $_POST['libreevents_sync_horizon'] ) ? max( 1, min( 36, (int) $_POST['libreevents_sync_horizon'] ) ) : 12,
			'category_default' => isset( $_POST['libreevents_sync_category_default'] ) ? sanitize_text_field( wp_unslash( $_POST['libreevents_sync_category_default'] ) ) : '',
		);

		update_option( self::OPT_SETTINGS, $settings );
		self::reschedule();

		set_transient( 'libreevents_sync_notice', array( 'msg' => __( 'Settings saved.', 'libreevents-ics-sync' ), 'type' => 'success' ), 120 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function action_run_now() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to run imports.', 'libreevents-ics-sync' ) );
		}
		check_admin_referer( 'libreevents_sync_action' );

		if ( get_transient( self::LOCK ) ) {
			set_transient( 'libreevents_sync_notice', array( 'msg' => __( 'An import is already running. Try again in a few minutes.', 'libreevents-ics-sync' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		set_transient( self::LOCK, 1, 15 * MINUTE_IN_SECONDS );
		try {
			$results = LibreEvents_Sync_Importer::run_feeds();
		} catch ( Exception $e ) {
			$message = __( 'Manual import failed.', 'libreevents-ics-sync' );
			LibreEvents_Sync_Importer::log( $message, 'error' );
			$results = array();
			set_transient( 'libreevents_sync_notice', array( 'msg' => $message, 'type' => 'error' ), 120 );
		} finally {
			delete_transient( self::LOCK );
		}
		if ( ! empty( $results ) ) {
			set_transient( 'libreevents_sync_run_results', $results, 300 );
		}
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function action_test_feed() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to test feeds.', 'libreevents-ics-sync' ) );
		}
		check_admin_referer( 'libreevents_sync_action' );

		$url = isset( $_POST['libreevents_sync_test_url'] ) ? esc_url_raw( wp_unslash( $_POST['libreevents_sync_test_url'] ), array( 'http', 'https', 'webcal' ) ) : '';
		$url = preg_replace( '#^webcal://#i', 'https://', $url );
		if ( '' === $url ) {
			set_transient( 'libreevents_sync_notice', array( 'msg' => __( 'Enter a feed URL to test.', 'libreevents-ics-sync' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$resp = LibreEvents_Sync_Importer::fetch( $url );
		if ( is_wp_error( $resp ) ) {
			set_transient( 'libreevents_sync_test_result', array( 'ok' => 0, 'error' => $resp->get_error_message() ), 300 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$settings = self::get_settings();
		$now      = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$parsed   = LibreEvents_Sync_Parser::parse( wp_remote_retrieve_body( $resp ), array(
			'default_tz'   => wp_timezone(),
			'window_start' => $now->modify( '-' . max( 0, (int) $settings['backfill_days'] ) . ' days' ),
			'window_end'   => $now->modify( '+' . max( 1, (int) $settings['horizon_months'] ) . ' months' ),
		) );
		if ( null !== $parsed['error'] ) {
			set_transient( 'libreevents_sync_test_result', array( 'ok' => 0, 'error' => LibreEvents_Sync_Importer::parse_error( $parsed['error'] ) ), 300 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$sample = array();
		foreach ( array_slice( $parsed['occurrences'], 0, 12 ) as $occ ) {
			$sample[] = sprintf(
				'%s - %s (%s)',
				$occ['start']->format( 'Y-m-d H:i' ),
				'' !== $occ['summary'] ? $occ['summary'] : __( '(untitled)', 'libreevents-ics-sync' ),
				$occ['cancelled'] ? __( 'cancelled', 'libreevents-ics-sync' ) : ( $occ['all_day'] ? __( 'all-day', 'libreevents-ics-sync' ) : __( 'timed', 'libreevents-ics-sync' ) )
			);
		}
		set_transient( 'libreevents_sync_test_result', array(
			'ok'            => 1,
			'calendar_name' => $parsed['calendar_name'],
			'total'         => count( $parsed['occurrences'] ),
			'truncated'     => $parsed['truncated'],
			'warnings'      => array_slice( (array) $parsed['warnings'], 0, 10 ),
			'sample'        => $sample,
		), 300 );

		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function action_upload_file() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to import files.', 'libreevents-ics-sync' ) );
		}
		check_admin_referer( 'libreevents_sync_action' );

		if ( empty( $_FILES['libreevents_sync_file'] ) ) {
			set_transient( 'libreevents_sync_notice', array( 'msg' => __( 'No file was uploaded.', 'libreevents-ics-sync' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$error = isset( $_FILES['libreevents_sync_file']['error'] ) ? (int) $_FILES['libreevents_sync_file']['error'] : UPLOAD_ERR_NO_FILE;
		$tmp   = isset( $_FILES['libreevents_sync_file']['tmp_name'] ) ? sanitize_text_field( $_FILES['libreevents_sync_file']['tmp_name'] ) : '';
		$name  = isset( $_FILES['libreevents_sync_file']['name'] ) ? sanitize_file_name( $_FILES['libreevents_sync_file']['name'] ) : '';
		if ( UPLOAD_ERR_OK !== $error || ! is_uploaded_file( $tmp ) ) {
			set_transient( 'libreevents_sync_notice', array( 'msg' => __( 'The upload failed. Please select a calendar file.', 'libreevents-ics-sync' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		if ( filesize( $tmp ) > 2 * MB_IN_BYTES ) {
			set_transient( 'libreevents_sync_notice', array( 'msg' => __( 'The file is larger than 2 MiB.', 'libreevents-ics-sync' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'ics', 'ical', 'txt' ), true ) ) {
			set_transient( 'libreevents_sync_notice', array( 'msg' => __( 'Please upload an .ics file.', 'libreevents-ics-sync' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$body = (string) file_get_contents( $tmp );
		if ( '' === trim( $body ) ) {
			set_transient( 'libreevents_sync_notice', array( 'msg' => __( 'The file is empty.', 'libreevents-ics-sync' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$category = isset( $_POST['libreevents_sync_upload_category'] ) ? sanitize_text_field( wp_unslash( $_POST['libreevents_sync_upload_category'] ) ) : '';
		$summary = LibreEvents_Sync_Importer::import_content( $body, 'manual', $category, self::get_settings(), false );

		set_transient( 'libreevents_sync_notice', array(
			'msg'  => $summary['error'] ?: sprintf(
				/* translators: 1: total events, 2: new, 3: updated, 4: unchanged. */
				__( 'File import: %1$d events found - %2$d created, %3$d updated, %4$d unchanged.', 'libreevents-ics-sync' ),
				$summary['total'],
				$summary['created'],
				$summary['updated'],
				$summary['skipped']
			),
			'type' => $summary['ok'] ? 'success' : 'error',
		), 120 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function action_clear_log() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'libreevents-ics-sync' ) );
		}
		check_admin_referer( 'libreevents_sync_action' );
		update_option( LibreEvents_Sync_Importer::OPT_LOG, array() );
		set_transient( 'libreevents_sync_notice', array( 'msg' => __( 'Log cleared.', 'libreevents-ics-sync' ), 'type' => 'success' ), 120 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Render the admin page.
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'libreevents-ics-sync' ) );
		}
		$settings = self::get_settings();
		$feeds    = self::get_feeds();

		$notice = get_transient( 'libreevents_sync_notice' );
		if ( $notice ) {
			delete_transient( 'libreevents_sync_notice' );
			$type = ( isset( $notice['type'] ) && 'error' === $notice['type'] ) ? 'notice-error' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $notice['msg'] ) . '</p></div>';
		}

		if ( ! post_type_exists( 'tribe_events' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Install and activate The Events Calendar to import events.', 'libreevents-ics-sync' ) . '</p></div>';
		}
		?>
		<div class="wrap">
			<h1>LibreEvents ICS Sync for The Events Calendar</h1>
			<p class="description"><?php esc_html_e( 'Import events into The Events Calendar from a feed or a calendar file.', 'libreevents-ics-sync' ); ?></p>

			<?php self::render_run_results(); ?>
			<?php self::render_test_result(); ?>

			<h2 class="title"><?php esc_html_e( 'Settings', 'libreevents-ics-sync' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( 'libreevents_sync_settings', '_libreevents_sync_nonce' ); ?>
				<input type="hidden" name="libreevents_sync_save_settings" value="1" />
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="libreevents_sync_feeds"><?php esc_html_e( 'Feed URLs', 'libreevents-ics-sync' ); ?></label></th>
						<td>
							<textarea id="libreevents_sync_feeds" name="libreevents_sync_feeds" rows="6" class="large-text code" placeholder="https://calendar.google.com/calendar/ical/.../basic.ics&#10;Concerts :: https://example.com/concerts.ics"><?php echo esc_textarea( $settings['feeds_raw'] ); ?></textarea>
							<p class="description">
								<?php esc_html_e( 'Enter one URL per line. Start a line with # to skip it. To assign a category, use this format.', 'libreevents-ics-sync' ); ?><br />
								<code><?php esc_html_e( 'Concerts :: https://example.org/calendar.ics', 'libreevents-ics-sync' ); ?></code><br />
								<?php esc_html_e( 'Saving starts scheduled requests to these providers. Keep private feed URLs out of screenshots and support requests.', 'libreevents-ics-sync' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_sync_interval"><?php esc_html_e( 'Import interval', 'libreevents-ics-sync' ); ?></label></th>
						<td>
							<select id="libreevents_sync_interval" name="libreevents_sync_interval">
								<?php
								$intervals = array(
									900    => __( 'Every 15 minutes', 'libreevents-ics-sync' ),
									1800   => __( 'Every 30 minutes', 'libreevents-ics-sync' ),
									3600   => __( 'Hourly', 'libreevents-ics-sync' ),
									21600  => __( 'Every 6 hours', 'libreevents-ics-sync' ),
									43200  => __( 'Every 12 hours', 'libreevents-ics-sync' ),
									86400  => __( 'Daily', 'libreevents-ics-sync' ),
								);
								foreach ( $intervals as $value => $label ) :
									?>
									<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( (int) $settings['interval'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'WP-Cron needs page visits or a system cron job to run on time.', 'libreevents-ics-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_sync_category_default"><?php esc_html_e( 'Default category', 'libreevents-ics-sync' ); ?></label></th>
						<td>
							<input type="text" id="libreevents_sync_category_default" name="libreevents_sync_category_default" class="regular-text" value="<?php echo esc_attr( $settings['category_default'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Used for feeds without their own category and without a calendar name (X-WR-CALNAME).', 'libreevents-ics-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_sync_post_status"><?php esc_html_e( 'Post status', 'libreevents-ics-sync' ); ?></label></th>
						<td>
							<select id="libreevents_sync_post_status" name="libreevents_sync_post_status">
								<option value="publish" <?php selected( $settings['post_status'], 'publish' ); ?>><?php esc_html_e( 'Published', 'libreevents-ics-sync' ); ?></option>
								<option value="draft" <?php selected( $settings['post_status'], 'draft' ); ?>><?php esc_html_e( 'Draft', 'libreevents-ics-sync' ); ?></option>
								<option value="pending" <?php selected( $settings['post_status'], 'pending' ); ?>><?php esc_html_e( 'Pending review', 'libreevents-ics-sync' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'This applies to new events. Venue and organizer details may be public even for draft events.', 'libreevents-ics-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_sync_removal"><?php esc_html_e( 'Event leaves the feed', 'libreevents-ics-sync' ); ?></label></th>
						<td>
							<select id="libreevents_sync_removal" name="libreevents_sync_removal">
								<option value="draft" <?php selected( $settings['removal'], 'draft' ); ?>><?php esc_html_e( 'Set to draft (recommended)', 'libreevents-ics-sync' ); ?></option>
								<option value="trash" <?php selected( $settings['removal'], 'trash' ); ?>><?php esc_html_e( 'Move to trash', 'libreevents-ics-sync' ); ?></option>
								<option value="leave" <?php selected( $settings['removal'], 'leave' ); ?>><?php esc_html_e( 'Leave untouched', 'libreevents-ics-sync' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Applies to cancellations and events missing from a successful sync. An empty calendar can affect every event in the import window.', 'libreevents-ics-sync' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Import window', 'libreevents-ics-sync' ); ?></th>
						<td>
							<input type="number" min="0" max="365" name="libreevents_sync_backfill" aria-label="<?php esc_attr_e( 'Days back', 'libreevents-ics-sync' ); ?>" value="<?php echo esc_attr( (string) (int) $settings['backfill_days'] ); ?>" class="small-text" /> <?php esc_html_e( 'days back', 'libreevents-ics-sync' ); ?>
							&nbsp;&nbsp;
							<input type="number" min="1" max="36" name="libreevents_sync_horizon" aria-label="<?php esc_attr_e( 'Months ahead', 'libreevents-ics-sync' ); ?>" value="<?php echo esc_attr( (string) (int) $settings['horizon_months'] ); ?>" class="small-text" /> <?php esc_html_e( 'months ahead', 'libreevents-ics-sync' ); ?>
							<p class="description"><?php esc_html_e( 'Occurrences outside this window are neither imported nor removed.', 'libreevents-ics-sync' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( esc_html__( 'Save settings', 'libreevents-ics-sync' ) ); ?>
			</form>

			<h2 class="title"><?php esc_html_e( 'Actions', 'libreevents-ics-sync' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Run import now', 'libreevents-ics-sync' ); ?></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="libreevents_sync_run_now" />
							<?php wp_nonce_field( 'libreevents_sync_action' ); ?>
							<?php submit_button( esc_html__( 'Run now', 'libreevents-ics-sync' ), 'secondary', 'submit', false ); ?>
						</form>
						<p class="description"><?php esc_html_e( 'Imports the saved feeds now. Save any changes first.', 'libreevents-ics-sync' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="libreevents_sync_test_url"><?php esc_html_e( 'Test a feed', 'libreevents-ics-sync' ); ?></label></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="libreevents_sync_test_feed" />
							<?php wp_nonce_field( 'libreevents_sync_action' ); ?>
							<input type="url" id="libreevents_sync_test_url" name="libreevents_sync_test_url" class="large-text" placeholder="https://calendar.google.com/calendar/ical/.../basic.ics" />
							<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Test (import nothing)', 'libreevents-ics-sync' ); ?></button></p>
							<p class="description"><?php esc_html_e( 'Requests this URL once and previews up to 12 occurrences in the saved import window.', 'libreevents-ics-sync' ); ?></p>
						</form>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="libreevents_sync_file"><?php esc_html_e( 'Import an .ics file', 'libreevents-ics-sync' ); ?></label></th>
					<td>
						<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="libreevents_sync_upload_file" />
							<?php wp_nonce_field( 'libreevents_sync_action' ); ?>
							<input type="file" id="libreevents_sync_file" name="libreevents_sync_file" accept=".ics,.ical,text/calendar" />
							<input type="text" id="libreevents_sync_upload_category" name="libreevents_sync_upload_category" aria-label="<?php esc_attr_e( 'Category (optional)', 'libreevents-ics-sync' ); ?>" placeholder="<?php esc_attr_e( 'Category (optional)', 'libreevents-ics-sync' ); ?>" />
							<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Import file', 'libreevents-ics-sync' ); ?></button></p>
							<p class="description"><?php esc_html_e( 'Choose an ICS file up to 2 MiB. Reimporting updates matching events and keeps events missing from the file.', 'libreevents-ics-sync' ); ?></p>
						</form>
					</td>
				</tr>
			</table>

			<?php self::render_feed_status( $feeds ); ?>
			<?php self::render_log(); ?>
		</div>
		<?php
	}

	/**
	 * @param array $feeds
	 */
	private static function render_feed_status( array $feeds ) {
		$state = get_option( LibreEvents_Sync_Importer::OPT_STATE, array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		$next = wp_next_scheduled( self::CRON );
		?>
		<h2 class="title"><?php esc_html_e( 'Feed status', 'libreevents-ics-sync' ); ?></h2>
		<?php if ( ! $feeds ) : ?>
			<p><?php esc_html_e( 'No feeds configured yet.', 'libreevents-ics-sync' ); ?></p>
		<?php else : ?>
			<table class="widefat striped">
				<thead>
					<tr><th><?php esc_html_e( 'Feed', 'libreevents-ics-sync' ); ?></th><th><?php esc_html_e( 'Category', 'libreevents-ics-sync' ); ?></th><th><?php esc_html_e( 'Last run', 'libreevents-ics-sync' ); ?></th><th><?php esc_html_e( 'Result', 'libreevents-ics-sync' ); ?></th><th><?php esc_html_e( 'Counts', 'libreevents-ics-sync' ); ?></th></tr>
				</thead>
				<tbody>
					<?php foreach ( $feeds as $feed ) :
						$last = isset( $state[ $feed['id'] ]['last'] ) ? $state[ $feed['id'] ]['last'] : array();
						$counts = '';
						if ( $last ) {
							$counts = sprintf(
								/* translators: 1: total events, 2: new, 3: updated, 4: removed. */
								__( '%1$d found / %2$d new / %3$d updated / %4$d removed', 'libreevents-ics-sync' ),
								isset( $last['total'] ) ? (int) $last['total'] : 0,
								isset( $last['created'] ) ? (int) $last['created'] : 0,
								isset( $last['updated'] ) ? (int) $last['updated'] : 0,
								isset( $last['removed'] ) ? (int) $last['removed'] : 0
							);
						}
						?>
						<tr>
							<td><code><?php echo esc_html( self::feed_label( $feed ) ); ?></code></td>
							<td><?php echo esc_html( '' !== $feed['category'] ? $feed['category'] : '-' ); ?></td>
							<td><?php echo ! empty( $last['t'] ) ? esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $last['t'] ), 'Y-m-d H:i' ) ) : esc_html__( 'Never', 'libreevents-ics-sync' ); ?></td>
							<td>
								<?php if ( ! $last ) : ?>
									&mdash;
								<?php elseif ( empty( $last['ok'] ) ) : ?>
									<span><?php esc_html_e( 'Error', 'libreevents-ics-sync' ); ?> <?php echo esc_html( isset( $last['error'] ) ? $last['error'] : __( 'Unknown error', 'libreevents-ics-sync' ) ); ?></span>
								<?php else : ?>
									<span><?php esc_html_e( 'OK', 'libreevents-ics-sync' ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( $counts ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<p class="description">
			<?php if ( $next ) : ?>
				<?php esc_html_e( 'Next scheduled import', 'libreevents-ics-sync' ); ?> <?php echo esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next ), 'Y-m-d H:i' ) ); ?>
			<?php else : ?>
				<?php esc_html_e( 'No import scheduled. Save a feed to start.', 'libreevents-ics-sync' ); ?>
			<?php endif; ?>
		</p>
		<?php
	}

	private static function render_run_results() {
		$results = get_transient( 'libreevents_sync_run_results' );
		if ( ! $results ) {
			return;
		}
		delete_transient( 'libreevents_sync_run_results' );
		?>
		<div class="notice notice-info inline">
			<h2 class="title"><?php esc_html_e( 'Last run', 'libreevents-ics-sync' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Feed', 'libreevents-ics-sync' ); ?></th><th><?php esc_html_e( 'Found', 'libreevents-ics-sync' ); ?></th><th><?php esc_html_e( 'Created', 'libreevents-ics-sync' ); ?></th><th><?php esc_html_e( 'Updated', 'libreevents-ics-sync' ); ?></th><th><?php esc_html_e( 'Unchanged', 'libreevents-ics-sync' ); ?></th><th><?php esc_html_e( 'Removed', 'libreevents-ics-sync' ); ?></th><th><?php esc_html_e( 'Errors', 'libreevents-ics-sync' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $results as $r ) :
						$s = isset( $r['summary'] ) ? $r['summary'] : array();
						$error = ! empty( $s['error'] ) ? $s['error'] : ( ! empty( $s['errors'] ) ? __( 'Some events could not be saved.', 'libreevents-ics-sync' ) : '' );
						?>
						<tr>
							<td><code><?php echo esc_html( $r['label'] ); ?></code></td>
							<td><?php echo esc_html( isset( $s['total'] ) ? (int) $s['total'] : '-' ); ?></td>
							<td><?php echo esc_html( isset( $s['created'] ) ? (int) $s['created'] : 0 ); ?></td>
							<td><?php echo esc_html( isset( $s['updated'] ) ? (int) $s['updated'] : 0 ); ?></td>
							<td><?php echo esc_html( isset( $s['skipped'] ) ? (int) $s['skipped'] : 0 ); ?></td>
							<td><?php echo esc_html( isset( $s['removed'] ) ? (int) $s['removed'] : 0 ); ?></td>
							<td><?php echo $error ? '<span>' . esc_html( $error ) . '</span>' : '-'; ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function render_test_result() {
		$t = get_transient( 'libreevents_sync_test_result' );
		if ( ! $t ) {
			return;
		}
		delete_transient( 'libreevents_sync_test_result' );
		?>
		<div class="notice notice-info inline">
			<h2 class="title"><?php esc_html_e( 'Feed test', 'libreevents-ics-sync' ); ?></h2>
			<?php if ( empty( $t['ok'] ) ) : ?>
				<p><strong><?php esc_html_e( 'Failed', 'libreevents-ics-sync' ); ?></strong> <?php echo esc_html( isset( $t['error'] ) ? $t['error'] : __( 'Unknown error', 'libreevents-ics-sync' ) ); ?></p>
			<?php else : ?>
				<p>
					<strong><?php esc_html_e( 'OK.', 'libreevents-ics-sync' ); ?></strong>
					<?php
					/* translators: %d: number of occurrences in the saved import window. */
					printf( esc_html__( 'Occurrences in the import window: %d', 'libreevents-ics-sync' ), (int) $t['total'] );
					if ( $t['calendar_name'] ) {
						echo ' — ' . esc_html( $t['calendar_name'] );
					}
					if ( $t['truncated'] ) {
						echo ' ' . esc_html__( '(list truncated)', 'libreevents-ics-sync' );
					}
					?>
				</p>
				<?php if ( ! empty( $t['warnings'] ) ) : ?>
					<ul class="ul-disc">
						<?php foreach ( $t['warnings'] as $w ) : ?>
							<li><?php echo esc_html( $w ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( ! empty( $t['sample'] ) ) : ?>
					<ul class="ul-disc">
						<?php foreach ( $t['sample'] as $row ) : ?>
							<li><code><?php echo esc_html( $row ); ?></code></li>
						<?php endforeach; ?>
					</ul>
					<p class="description"><?php esc_html_e( 'Showing up to 12 occurrences. Save the feed, then select “Run now” to import.', 'libreevents-ics-sync' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_log() {
		$log = get_option( LibreEvents_Sync_Importer::OPT_LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log = array_slice( array_reverse( $log ), 0, 40 );
		?>
		<h2 class="title"><?php esc_html_e( 'Log', 'libreevents-ics-sync' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="libreevents_sync_clear_log" />
			<?php wp_nonce_field( 'libreevents_sync_action' ); ?>
			<p><button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Clear log', 'libreevents-ics-sync' ); ?></button></p>
		</form>
		<?php if ( ! $log ) : ?>
			<p><?php esc_html_e( 'No log entries yet.', 'libreevents-ics-sync' ); ?></p>
		<?php else : ?>
			<table class="widefat striped">
				<tbody>
					<?php foreach ( $log as $entry ) : ?>
						<tr>
							<td><?php echo esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $entry['t'] ), 'Y-m-d H:i' ) ); ?></td>
							<td><?php if ( 'error' === $entry['level'] ) { esc_html_e( 'Error', 'libreevents-ics-sync' ); } elseif ( 'warning' === $entry['level'] ) { esc_html_e( 'Warning', 'libreevents-ics-sync' ); } ?></td>
							<td><?php echo esc_html( $entry['msg'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}
}

LibreEvents_Sync_Plugin::init();
