<?php
/**
 * Plugin Name: Event Feed Importer
 * Description: Preview and sync iCalendar (ICS) feeds with The Events Calendar, or import events from a local file.
 * Version: 1.0.2
 * Author: Henrik Øgård
 * Requires at least: 6.9
 * Requires Plugins: the-events-calendar
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: event-feed-importer
 *
 * Copyright (C) 2026 Henrik Øgård
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'EVENT_FEED_IMPORTER_VERSION', '1.0.2' );
define( 'EVENT_FEED_IMPORTER_FILE', __FILE__ );

require_once plugin_dir_path( __FILE__ ) . 'includes/class-ics-parser.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-importer.php';

final class Event_Feed_Plugin {

	// Keep the original option and schedule identifiers on upgrades.
	const OPT_SETTINGS = 'efi_settings';
	const SLUG         = 'event-feed-importer';
	const CAP          = 'manage_options';
	const CRON         = 'efi_cron_import';
	const CRON_SCHED   = 'efi_interval';
	const LOCK         = 'efi_import_lock';

	/**
	 * Wire up all hooks.
	 */
	public static function init() {
		register_activation_hook( EVENT_FEED_IMPORTER_FILE, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( EVENT_FEED_IMPORTER_FILE, array( __CLASS__, 'deactivate' ) );

		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( self::CRON, array( __CLASS__, 'cron_run' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'ensure_schedule' ) );

		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_save_settings' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( EVENT_FEED_IMPORTER_FILE ), array( __CLASS__, 'action_links' ) );

		add_action( 'admin_post_efi_run_now', array( __CLASS__, 'action_run_now' ) );
		add_action( 'admin_post_efi_test_feed', array( __CLASS__, 'action_test_feed' ) );
		add_action( 'admin_post_efi_upload_file', array( __CLASS__, 'action_upload_file' ) );
		add_action( 'admin_post_efi_clear_log', array( __CLASS__, 'action_clear_log' ) );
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
		add_option( self::OPT_SETTINGS, self::defaults(), '', 'no' );
		add_option( Event_Feed_Importer::OPT_STATE, array(), '', 'no' );
		add_option( Event_Feed_Importer::OPT_LOG, array(), '', 'no' );
		self::reschedule();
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
			'display'  => 'Event Feed Importer',
		);
		return $schedules;
	}

	public static function reschedule() {
		wp_clear_scheduled_hook( self::CRON );
		self::ensure_schedule();
	}

	// Recover a missing cron entry without resetting an existing run's due time.
	public static function ensure_schedule() {
		if ( ! wp_next_scheduled( self::CRON ) && self::get_feeds() ) {
			wp_schedule_event( time() + 120, self::CRON_SCHED, self::CRON );
		}
	}

	public static function cron_run() {
		if ( ! self::get_feeds() ) {
			return;
		}
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, 15 * MINUTE_IN_SECONDS );
		try {
			Event_Feed_Importer::run_feeds();
		} catch ( Exception $e ) {
			Event_Feed_Importer::log( __( 'Scheduled import failed.', 'event-feed-importer' ), 'error' );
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
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Settings', 'event-feed-importer' ) . '</a>' );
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
				'Event Feed Importer',
				esc_html__( 'ICS Feeds', 'event-feed-importer' ),
				self::CAP,
				self::SLUG,
				array( __CLASS__, 'render_page' )
			);
		} else {
			add_options_page(
				'Event Feed Importer',
				esc_html__( 'ICS Feeds', 'event-feed-importer' ),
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
				wp_die( esc_html__( 'Enter an HTTP, HTTPS or webcal feed URL on each line. Your settings have not changed.', 'event-feed-importer' ) );
			}
			$lines[] = $prefix . esc_url_raw( $url, array( 'http', 'https' ) );
		}
		return trim( implode( "\n", $lines ) );
	}

	/**
	 * Save the settings form (posted from our page).
	 */
	public static function maybe_save_settings() {
		if ( ! isset( $_POST['efi_save_settings'] ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'event-feed-importer' ) );
		}
		check_admin_referer( 'efi_settings', '_efi_nonce' );

		$status   = isset( $_POST['efi_post_status'] ) ? sanitize_key( wp_unslash( $_POST['efi_post_status'] ) ) : '';
		$removal  = isset( $_POST['efi_removal'] ) ? sanitize_key( wp_unslash( $_POST['efi_removal'] ) ) : '';
		$interval = isset( $_POST['efi_interval'] ) ? (int) $_POST['efi_interval'] : 3600;
		$settings = array(
			'feeds_raw'        => self::sanitize_feeds( isset( $_POST['efi_feeds'] ) ? wp_strip_all_tags( wp_unslash( $_POST['efi_feeds'] ) ) : '' ),
			'interval'         => in_array( $interval, array( 900, 1800, 3600, 21600, 43200, 86400 ), true ) ? $interval : 3600,
			'post_status'      => in_array( $status, array( 'publish', 'draft', 'pending' ), true ) ? $status : 'publish',
			'removal'          => in_array( $removal, array( 'leave', 'draft', 'trash' ), true ) ? $removal : 'draft',
			'backfill_days'    => isset( $_POST['efi_backfill'] ) ? max( 0, min( 365, (int) $_POST['efi_backfill'] ) ) : 30,
			'horizon_months'   => isset( $_POST['efi_horizon'] ) ? max( 1, min( 36, (int) $_POST['efi_horizon'] ) ) : 12,
			'category_default' => isset( $_POST['efi_category_default'] ) ? sanitize_text_field( wp_unslash( $_POST['efi_category_default'] ) ) : '',
		);

		update_option( self::OPT_SETTINGS, $settings );
		self::reschedule();

		set_transient( 'efi_notice', array( 'msg' => __( 'Settings saved.', 'event-feed-importer' ), 'type' => 'success' ), 120 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function action_run_now() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to run imports.', 'event-feed-importer' ) );
		}
		check_admin_referer( 'efi_action' );

		if ( get_transient( self::LOCK ) ) {
			set_transient( 'efi_notice', array( 'msg' => __( 'An import is already running. Try again in a few minutes.', 'event-feed-importer' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		set_transient( self::LOCK, 1, 15 * MINUTE_IN_SECONDS );
		try {
			$results = Event_Feed_Importer::run_feeds();
		} catch ( Exception $e ) {
			$message = __( 'Manual import failed.', 'event-feed-importer' );
			Event_Feed_Importer::log( $message, 'error' );
			$results = array();
			set_transient( 'efi_notice', array( 'msg' => $message, 'type' => 'error' ), 120 );
		} finally {
			delete_transient( self::LOCK );
		}
		if ( ! empty( $results ) ) {
			set_transient( 'event_feed_importer_run_results', $results, 300 );
		}
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function action_test_feed() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to test feeds.', 'event-feed-importer' ) );
		}
		check_admin_referer( 'efi_action' );

		$url = isset( $_POST['efi_test_url'] ) ? esc_url_raw( wp_unslash( $_POST['efi_test_url'] ), array( 'http', 'https', 'webcal' ) ) : '';
		$url = preg_replace( '#^webcal://#i', 'https://', $url );
		if ( '' === $url ) {
			set_transient( 'efi_notice', array( 'msg' => __( 'Enter a feed URL to test.', 'event-feed-importer' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$resp = Event_Feed_Importer::fetch( $url );
		if ( is_wp_error( $resp ) ) {
			set_transient( 'efi_test_result', array( 'ok' => 0, 'error' => $resp->get_error_message() ), 300 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$settings = self::get_settings();
		$now      = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$parsed   = Event_Feed_ICS_Parser::parse( wp_remote_retrieve_body( $resp ), array(
			'default_tz'   => wp_timezone(),
			'window_start' => $now->modify( '-' . max( 0, (int) $settings['backfill_days'] ) . ' days' ),
			'window_end'   => $now->modify( '+' . max( 1, (int) $settings['horizon_months'] ) . ' months' ),
		) );
		if ( null !== $parsed['error'] ) {
			set_transient( 'efi_test_result', array( 'ok' => 0, 'error' => __( 'Expected a complete iCalendar file.', 'event-feed-importer' ) ), 300 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$sample = array();
		foreach ( array_slice( $parsed['occurrences'], 0, 12 ) as $occ ) {
			$sample[] = sprintf(
				'%s - %s (%s)',
				$occ['start']->format( 'Y-m-d H:i' ),
				'' !== $occ['summary'] ? $occ['summary'] : __( '(untitled)', 'event-feed-importer' ),
				$occ['cancelled'] ? __( 'cancelled', 'event-feed-importer' ) : ( $occ['all_day'] ? __( 'all-day', 'event-feed-importer' ) : __( 'timed', 'event-feed-importer' ) )
			);
		}
		set_transient( 'efi_test_result', array(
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
			wp_die( esc_html__( 'You are not allowed to import files.', 'event-feed-importer' ) );
		}
		check_admin_referer( 'efi_action' );

		if ( empty( $_FILES['efi_file'] ) ) {
			set_transient( 'efi_notice', array( 'msg' => __( 'No file was uploaded.', 'event-feed-importer' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$error = isset( $_FILES['efi_file']['error'] ) ? (int) $_FILES['efi_file']['error'] : UPLOAD_ERR_NO_FILE;
		$tmp   = isset( $_FILES['efi_file']['tmp_name'] ) ? sanitize_text_field( $_FILES['efi_file']['tmp_name'] ) : '';
		$name  = isset( $_FILES['efi_file']['name'] ) ? sanitize_file_name( $_FILES['efi_file']['name'] ) : '';
		if ( UPLOAD_ERR_OK !== $error || ! is_uploaded_file( $tmp ) ) {
			set_transient( 'efi_notice', array( 'msg' => __( 'The upload failed. Please select a calendar file.', 'event-feed-importer' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		if ( filesize( $tmp ) > 2 * MB_IN_BYTES ) {
			set_transient( 'efi_notice', array( 'msg' => __( 'The file is larger than 2 MiB.', 'event-feed-importer' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'ics', 'ical', 'txt' ), true ) ) {
			set_transient( 'efi_notice', array( 'msg' => __( 'Please upload an .ics file.', 'event-feed-importer' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$body = (string) file_get_contents( $tmp );
		if ( '' === trim( $body ) ) {
			set_transient( 'efi_notice', array( 'msg' => __( 'The file is empty.', 'event-feed-importer' ), 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$category = isset( $_POST['efi_upload_category'] ) ? sanitize_text_field( wp_unslash( $_POST['efi_upload_category'] ) ) : '';
		$summary = Event_Feed_Importer::import_content( $body, 'manual', $category, self::get_settings(), false );

		set_transient( 'efi_notice', array(
			'msg'  => $summary['error'] ?: sprintf(
				/* translators: 1: total events, 2: new, 3: updated, 4: unchanged. */
				__( 'File import: %1$d events found - %2$d created, %3$d updated, %4$d unchanged.', 'event-feed-importer' ),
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
			wp_die( esc_html__( 'You are not allowed to do that.', 'event-feed-importer' ) );
		}
		check_admin_referer( 'efi_action' );
		update_option( Event_Feed_Importer::OPT_LOG, array() );
		set_transient( 'efi_notice', array( 'msg' => __( 'Log cleared.', 'event-feed-importer' ), 'type' => 'success' ), 120 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Render the admin page.
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'event-feed-importer' ) );
		}
		$settings = self::get_settings();
		$feeds    = self::get_feeds();

		$notice = get_transient( 'efi_notice' );
		if ( $notice ) {
			delete_transient( 'efi_notice' );
			$type = ( isset( $notice['type'] ) && 'error' === $notice['type'] ) ? 'notice-error' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $notice['msg'] ) . '</p></div>';
		}

		if ( ! post_type_exists( 'tribe_events' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Install and activate The Events Calendar to import events.', 'event-feed-importer' ) . '</p></div>';
		}
		?>
		<div class="wrap">
			<h1>Event Feed Importer</h1>
			<p class="description"><?php esc_html_e( 'Import events into The Events Calendar from a feed or a calendar file.', 'event-feed-importer' ); ?></p>

			<?php self::render_run_results(); ?>
			<?php self::render_test_result(); ?>

			<h2 class="title"><?php esc_html_e( 'Settings', 'event-feed-importer' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( 'efi_settings', '_efi_nonce' ); ?>
				<input type="hidden" name="efi_save_settings" value="1" />
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="efi_feeds"><?php esc_html_e( 'Feed URLs', 'event-feed-importer' ); ?></label></th>
						<td>
							<textarea id="efi_feeds" name="efi_feeds" rows="6" class="large-text code" placeholder="https://calendar.google.com/calendar/ical/.../basic.ics&#10;Concerts :: https://example.com/concerts.ics"><?php echo esc_textarea( $settings['feeds_raw'] ); ?></textarea>
							<p class="description">
								<?php esc_html_e( 'Enter one URL per line. Start a line with # to skip it. To assign a category, use this format.', 'event-feed-importer' ); ?><br />
								<code><?php esc_html_e( 'Concerts :: https://example.org/calendar.ics', 'event-feed-importer' ); ?></code><br />
								<?php esc_html_e( 'Saving starts scheduled requests to these providers. Keep private feed URLs out of screenshots and support requests.', 'event-feed-importer' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efi_interval"><?php esc_html_e( 'Import interval', 'event-feed-importer' ); ?></label></th>
						<td>
							<select id="efi_interval" name="efi_interval">
								<?php
								$intervals = array(
									900    => __( 'Every 15 minutes', 'event-feed-importer' ),
									1800   => __( 'Every 30 minutes', 'event-feed-importer' ),
									3600   => __( 'Hourly', 'event-feed-importer' ),
									21600  => __( 'Every 6 hours', 'event-feed-importer' ),
									43200  => __( 'Every 12 hours', 'event-feed-importer' ),
									86400  => __( 'Daily', 'event-feed-importer' ),
								);
								foreach ( $intervals as $value => $label ) :
									?>
									<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( (int) $settings['interval'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'WP-Cron needs page visits or a system cron job to run on time.', 'event-feed-importer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efi_category_default"><?php esc_html_e( 'Default category', 'event-feed-importer' ); ?></label></th>
						<td>
							<input type="text" id="efi_category_default" name="efi_category_default" class="regular-text" value="<?php echo esc_attr( $settings['category_default'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Used for feeds without their own category and without a calendar name (X-WR-CALNAME).', 'event-feed-importer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efi_post_status"><?php esc_html_e( 'Post status', 'event-feed-importer' ); ?></label></th>
						<td>
							<select id="efi_post_status" name="efi_post_status">
								<option value="publish" <?php selected( $settings['post_status'], 'publish' ); ?>><?php esc_html_e( 'Published', 'event-feed-importer' ); ?></option>
								<option value="draft" <?php selected( $settings['post_status'], 'draft' ); ?>><?php esc_html_e( 'Draft', 'event-feed-importer' ); ?></option>
								<option value="pending" <?php selected( $settings['post_status'], 'pending' ); ?>><?php esc_html_e( 'Pending review', 'event-feed-importer' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'This applies to new events. Venue and organizer details may be public even for draft events.', 'event-feed-importer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efi_removal"><?php esc_html_e( 'Event leaves the feed', 'event-feed-importer' ); ?></label></th>
						<td>
							<select id="efi_removal" name="efi_removal">
								<option value="draft" <?php selected( $settings['removal'], 'draft' ); ?>><?php esc_html_e( 'Set to draft (recommended)', 'event-feed-importer' ); ?></option>
								<option value="trash" <?php selected( $settings['removal'], 'trash' ); ?>><?php esc_html_e( 'Move to trash', 'event-feed-importer' ); ?></option>
								<option value="leave" <?php selected( $settings['removal'], 'leave' ); ?>><?php esc_html_e( 'Leave untouched', 'event-feed-importer' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Applies to cancellations and events missing from a successful sync. An empty calendar can affect every event in the import window.', 'event-feed-importer' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Import window', 'event-feed-importer' ); ?></th>
						<td>
							<input type="number" min="0" max="365" name="efi_backfill" aria-label="<?php esc_attr_e( 'Days back', 'event-feed-importer' ); ?>" value="<?php echo esc_attr( (string) (int) $settings['backfill_days'] ); ?>" class="small-text" /> <?php esc_html_e( 'days back', 'event-feed-importer' ); ?>
							&nbsp;&nbsp;
							<input type="number" min="1" max="36" name="efi_horizon" aria-label="<?php esc_attr_e( 'Months ahead', 'event-feed-importer' ); ?>" value="<?php echo esc_attr( (string) (int) $settings['horizon_months'] ); ?>" class="small-text" /> <?php esc_html_e( 'months ahead', 'event-feed-importer' ); ?>
							<p class="description"><?php esc_html_e( 'Occurrences outside this window are neither imported nor removed.', 'event-feed-importer' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( esc_html__( 'Save settings', 'event-feed-importer' ) ); ?>
			</form>

			<h2 class="title"><?php esc_html_e( 'Actions', 'event-feed-importer' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Run import now', 'event-feed-importer' ); ?></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="efi_run_now" />
							<?php wp_nonce_field( 'efi_action' ); ?>
							<?php submit_button( esc_html__( 'Run now', 'event-feed-importer' ), 'secondary', 'submit', false ); ?>
						</form>
						<p class="description"><?php esc_html_e( 'Imports the saved feeds now. Save any changes first.', 'event-feed-importer' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="efi_test_url"><?php esc_html_e( 'Test a feed', 'event-feed-importer' ); ?></label></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="efi_test_feed" />
							<?php wp_nonce_field( 'efi_action' ); ?>
							<input type="url" id="efi_test_url" name="efi_test_url" class="large-text" placeholder="https://calendar.google.com/calendar/ical/.../basic.ics" />
							<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Test (import nothing)', 'event-feed-importer' ); ?></button></p>
							<p class="description"><?php esc_html_e( 'Requests this URL once and previews up to 12 occurrences in the saved import window.', 'event-feed-importer' ); ?></p>
						</form>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="efi_file"><?php esc_html_e( 'Import an .ics file', 'event-feed-importer' ); ?></label></th>
					<td>
						<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="efi_upload_file" />
							<?php wp_nonce_field( 'efi_action' ); ?>
							<input type="file" id="efi_file" name="efi_file" accept=".ics,.ical,text/calendar" />
							<input type="text" id="efi_upload_category" name="efi_upload_category" aria-label="<?php esc_attr_e( 'Category (optional)', 'event-feed-importer' ); ?>" placeholder="<?php esc_attr_e( 'Category (optional)', 'event-feed-importer' ); ?>" />
							<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Import file', 'event-feed-importer' ); ?></button></p>
							<p class="description"><?php esc_html_e( 'Choose an ICS file up to 2 MiB. Reimporting updates matching events and keeps events missing from the file.', 'event-feed-importer' ); ?></p>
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
		$state = get_option( Event_Feed_Importer::OPT_STATE, array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		$next = wp_next_scheduled( self::CRON );
		?>
		<h2 class="title"><?php esc_html_e( 'Feed status', 'event-feed-importer' ); ?></h2>
		<?php if ( ! $feeds ) : ?>
			<p><?php esc_html_e( 'No feeds configured yet.', 'event-feed-importer' ); ?></p>
		<?php else : ?>
			<table class="widefat striped">
				<thead>
					<tr><th><?php esc_html_e( 'Feed', 'event-feed-importer' ); ?></th><th><?php esc_html_e( 'Category', 'event-feed-importer' ); ?></th><th><?php esc_html_e( 'Last run', 'event-feed-importer' ); ?></th><th><?php esc_html_e( 'Result', 'event-feed-importer' ); ?></th><th><?php esc_html_e( 'Counts', 'event-feed-importer' ); ?></th></tr>
				</thead>
				<tbody>
					<?php foreach ( $feeds as $feed ) :
						$last = isset( $state[ $feed['id'] ]['last'] ) ? $state[ $feed['id'] ]['last'] : array();
						$counts = '';
						if ( $last ) {
							$counts = sprintf(
								/* translators: 1: total events, 2: new, 3: updated, 4: removed. */
								__( '%1$d found / %2$d new / %3$d updated / %4$d removed', 'event-feed-importer' ),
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
							<td><?php echo ! empty( $last['t'] ) ? esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $last['t'] ), 'Y-m-d H:i' ) ) : esc_html__( 'Never', 'event-feed-importer' ); ?></td>
							<td>
								<?php if ( ! $last ) : ?>
									&mdash;
								<?php elseif ( empty( $last['ok'] ) ) : ?>
									<span><?php esc_html_e( 'Error', 'event-feed-importer' ); ?> <?php echo esc_html( isset( $last['error'] ) ? $last['error'] : __( 'Unknown error', 'event-feed-importer' ) ); ?></span>
								<?php else : ?>
									<span><?php esc_html_e( 'OK', 'event-feed-importer' ); ?></span>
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
				<?php esc_html_e( 'Next scheduled import', 'event-feed-importer' ); ?> <?php echo esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next ), 'Y-m-d H:i' ) ); ?>
			<?php else : ?>
				<?php esc_html_e( 'No import scheduled. Save a feed to start.', 'event-feed-importer' ); ?>
			<?php endif; ?>
		</p>
		<?php
	}

	private static function render_run_results() {
		$results = get_transient( 'event_feed_importer_run_results' );
		if ( ! $results ) {
			return;
		}
		delete_transient( 'event_feed_importer_run_results' );
		?>
		<div class="notice notice-info inline">
			<h2 class="title"><?php esc_html_e( 'Last run', 'event-feed-importer' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Feed', 'event-feed-importer' ); ?></th><th><?php esc_html_e( 'Found', 'event-feed-importer' ); ?></th><th><?php esc_html_e( 'Created', 'event-feed-importer' ); ?></th><th><?php esc_html_e( 'Updated', 'event-feed-importer' ); ?></th><th><?php esc_html_e( 'Unchanged', 'event-feed-importer' ); ?></th><th><?php esc_html_e( 'Removed', 'event-feed-importer' ); ?></th><th><?php esc_html_e( 'Errors', 'event-feed-importer' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $results as $r ) :
						$s = isset( $r['summary'] ) ? $r['summary'] : array();
						$error = ! empty( $s['error'] ) ? $s['error'] : ( ! empty( $s['errors'] ) ? __( 'Some events could not be saved.', 'event-feed-importer' ) : '' );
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
		$t = get_transient( 'efi_test_result' );
		if ( ! $t ) {
			return;
		}
		delete_transient( 'efi_test_result' );
		?>
		<div class="notice notice-info inline">
			<h2 class="title"><?php esc_html_e( 'Feed test', 'event-feed-importer' ); ?></h2>
			<?php if ( empty( $t['ok'] ) ) : ?>
				<p><strong><?php esc_html_e( 'Failed', 'event-feed-importer' ); ?></strong> <?php echo esc_html( isset( $t['error'] ) ? $t['error'] : __( 'Unknown error', 'event-feed-importer' ) ); ?></p>
			<?php else : ?>
				<p>
					<strong><?php esc_html_e( 'OK.', 'event-feed-importer' ); ?></strong>
					<?php
					/* translators: %d: number of occurrences in the saved import window. */
					printf( esc_html__( 'Occurrences in the import window: %d', 'event-feed-importer' ), (int) $t['total'] );
					if ( $t['calendar_name'] ) {
						echo ' — ' . esc_html( $t['calendar_name'] );
					}
					if ( $t['truncated'] ) {
						echo ' ' . esc_html__( '(list truncated)', 'event-feed-importer' );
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
					<p class="description"><?php esc_html_e( 'Showing up to 12 occurrences. Save the feed, then select “Run now” to import.', 'event-feed-importer' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_log() {
		$log = get_option( Event_Feed_Importer::OPT_LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log = array_slice( array_reverse( $log ), 0, 40 );
		?>
		<h2 class="title"><?php esc_html_e( 'Log', 'event-feed-importer' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="efi_clear_log" />
			<?php wp_nonce_field( 'efi_action' ); ?>
			<p><button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Clear log', 'event-feed-importer' ); ?></button></p>
		</form>
		<?php if ( ! $log ) : ?>
			<p><?php esc_html_e( 'No log entries yet.', 'event-feed-importer' ); ?></p>
		<?php else : ?>
			<table class="widefat striped">
				<tbody>
					<?php foreach ( $log as $entry ) : ?>
						<tr>
							<td><?php echo esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $entry['t'] ), 'Y-m-d H:i' ) ); ?></td>
							<td><?php if ( 'error' === $entry['level'] ) { esc_html_e( 'Error', 'event-feed-importer' ); } elseif ( 'warning' === $entry['level'] ) { esc_html_e( 'Warning', 'event-feed-importer' ); } ?></td>
							<td><?php echo esc_html( $entry['msg'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}
}

Event_Feed_Plugin::init();
