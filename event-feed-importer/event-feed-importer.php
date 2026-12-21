<?php
/**
 * Plugin Name: Event Feed Importer (ICS)
 * Description: Auto-imports events from ICS feeds (including Google Calendar's secret iCal address) into The Events Calendar - a free replacement for Event Aggregator's ICS/URL imports.
 * Version: 1.0.1
 * Author: Henrik Øgård
 * Requires at least: 6.0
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

define( 'EFI_VERSION', '1.0.1' );
define( 'EFI_PLUGIN_FILE', __FILE__ );

require_once plugin_dir_path( __FILE__ ) . 'includes/class-ics-parser.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-importer.php';

final class EFI_Plugin {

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
		register_activation_hook( EFI_PLUGIN_FILE, array( __CLASS__, 'activate' ) );
		register_deactivation_hook( EFI_PLUGIN_FILE, array( __CLASS__, 'deactivate' ) );
		register_uninstall_hook( EFI_PLUGIN_FILE, array( __CLASS__, 'uninstall' ) );

		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( self::CRON, array( __CLASS__, 'cron_run' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'ensure_schedule' ) );

		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_save_settings' ) );
		add_action( 'plugin_action_links_' . plugin_basename( EFI_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );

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

	public static function activate() {
		add_option( self::OPT_SETTINGS, self::defaults(), '', 'no' );
		add_option( EFI_Importer::OPT_STATE, array(), '', 'no' );
		add_option( EFI_Importer::OPT_LOG, array(), '', 'no' );
		self::reschedule();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON );
		delete_transient( self::LOCK );
	}

	public static function uninstall() {
		delete_option( self::OPT_SETTINGS );
		delete_option( EFI_Importer::OPT_STATE );
		delete_option( EFI_Importer::OPT_LOG );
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
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 600 );
			}
			EFI_Importer::run_feeds();
		} catch ( Exception $e ) {
			EFI_Importer::log( 'Import crashed: ' . $e->getMessage(), 'error' );
		}
		delete_transient( self::LOCK );
		self::ensure_schedule();
	}

	/**
	 * @param array $links
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::page_url() ) . '">Settings</a>' );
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
				'ICS Feeds',
				self::CAP,
				self::SLUG,
				array( __CLASS__, 'render_page' )
			);
		} else {
			add_options_page(
				'Event Feed Importer',
				'ICS Feeds',
				self::CAP,
				self::SLUG,
				array( __CLASS__, 'render_page' )
			);
		}
	}

	/**
	 * Save the settings form (posted from our page).
	 */
	public static function maybe_save_settings() {
		if ( ! isset( $_POST['efi_save_settings'] ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'You are not allowed to manage these settings.' );
		}
		check_admin_referer( 'efi_settings', '_efi_nonce' );

		$in = $_POST;
		$settings = array(
			'feeds_raw'        => trim( wp_strip_all_tags( wp_unslash( $in['efi_feeds'] ?? '' ) ) ),
			'interval'         => 3600,
			'post_status'      => in_array( isset( $in['efi_post_status'] ) ? $in['efi_post_status'] : '', array( 'publish', 'draft', 'pending' ), true ) ? $in['efi_post_status'] : 'publish',
			'removal'          => in_array( isset( $in['efi_removal'] ) ? $in['efi_removal'] : '', array( 'leave', 'draft', 'trash' ), true ) ? $in['efi_removal'] : 'draft',
			'backfill_days'    => max( 0, min( 365, (int) ( isset( $in['efi_backfill'] ) ? $in['efi_backfill'] : 30 ) ) ),
			'horizon_months'   => max( 1, min( 36, (int) ( isset( $in['efi_horizon'] ) ? $in['efi_horizon'] : 12 ) ) ),
			'category_default' => sanitize_text_field( wp_unslash( isset( $in['efi_category_default'] ) ? $in['efi_category_default'] : '' ) ),
		);
		$allowed_intervals = array( 900, 1800, 3600, 21600, 43200, 86400 );
		$interval = (int) ( isset( $in['efi_interval'] ) ? $in['efi_interval'] : 3600 );
		$settings['interval'] = in_array( $interval, $allowed_intervals, true ) ? $interval : 3600;

		update_option( self::OPT_SETTINGS, $settings );
		self::reschedule();

		set_transient( 'efi_notice', array( 'msg' => 'Settings saved.', 'type' => 'success' ), 120 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function action_run_now() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'You are not allowed to run imports.' );
		}
		check_admin_referer( 'efi_action' );

		if ( get_transient( self::LOCK ) ) {
			set_transient( 'efi_notice', array( 'msg' => 'An import is already running; try again in a few minutes.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		set_transient( self::LOCK, 1, 15 * MINUTE_IN_SECONDS );
		try {
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 600 );
			}
			$results = EFI_Importer::run_feeds();
		} catch ( Exception $e ) {
			EFI_Importer::log( 'Manual import crashed: ' . $e->getMessage(), 'error' );
			$results = array();
			set_transient( 'efi_notice', array( 'msg' => 'Import crashed: ' . $e->getMessage(), 'type' => 'error' ), 120 );
		}
		delete_transient( self::LOCK );

		if ( ! empty( $results ) ) {
			set_transient( 'efi_run_results', $results, 300 );
		}
		if ( empty( $_POST['efi_silent'] ) ) {
			wp_safe_redirect( self::page_url() );
			exit;
		}
	}

	public static function action_test_feed() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'You are not allowed to test feeds.' );
		}
		check_admin_referer( 'efi_action' );

		$url = isset( $_POST['efi_test_url'] ) ? esc_url_raw( wp_unslash( $_POST['efi_test_url'] ) ) : '';
		$url = preg_replace( '#^webcal://#i', 'https://', $url );
		if ( '' === $url ) {
			set_transient( 'efi_notice', array( 'msg' => 'Enter a feed URL to test.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$resp = wp_remote_get( $url, array( 'timeout' => 30, 'redirection' => 3, 'user-agent' => 'EventFeedImporter/1.0 (+WordPress)' ) );
		if ( is_wp_error( $resp ) ) {
			set_transient( 'efi_test_result', array( 'ok' => 0, 'error' => $resp->get_error_message() ), 300 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$body = (string) wp_remote_retrieve_body( $resp );
		if ( 200 !== $code ) {
			set_transient( 'efi_test_result', array( 'ok' => 0, 'error' => 'HTTP ' . $code, 'body' => substr( $body, 0, 400 ) ), 300 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$parsed = EFI_ICS_Parser::parse( $body, array(
			'default_tz'    => wp_timezone(),
			'window_start'  => $now->modify( '-30 days' ),
			'window_end'    => $now->modify( '+12 months' ),
		) );

		$sample = array();
		foreach ( array_slice( $parsed['occurrences'], 0, 12 ) as $occ ) {
			$sample[] = sprintf(
				'%s - %s (%s)',
				$occ['start']->format( 'Y-m-d H:i' ),
				'' !== $occ['summary'] ? $occ['summary'] : '(untitled)',
				$occ['cancelled'] ? 'cancelled' : ( $occ['all_day'] ? 'all-day' : 'timed' )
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
			wp_die( 'You are not allowed to import files.' );
		}
		check_admin_referer( 'efi_action' );

		if ( empty( $_FILES['efi_file'] ) ) {
			set_transient( 'efi_notice', array( 'msg' => 'No file was uploaded.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$file = $_FILES['efi_file'];
		if ( ! empty( $file['error'] ) ) {
			set_transient( 'efi_notice', array( 'msg' => 'Upload failed (code ' . (int) $file['error'] . ').', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		if ( (int) $file['size'] > 2097152 ) {
			set_transient( 'efi_notice', array( 'msg' => 'The file is larger than 2 MB.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$ext = strtolower( (string) pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'ics', 'ical', 'txt' ), true ) ) {
			set_transient( 'efi_notice', array( 'msg' => 'Please upload an .ics file.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$body = (string) file_get_contents( $file['tmp_name'] );
		if ( '' === trim( $body ) ) {
			set_transient( 'efi_notice', array( 'msg' => 'The file is empty.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$category = sanitize_text_field( wp_unslash( isset( $_POST['efi_upload_category'] ) ? $_POST['efi_upload_category'] : '' ) );
		$summary = EFI_Importer::import_content( $body, 'manual', $category, self::get_settings(), false );

		set_transient( 'efi_notice', array(
			'msg'  => sprintf(
				'File import: %1$d events found - %2$d created, %3$d updated, %4$d unchanged.',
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
			wp_die( 'You are not allowed to do that.' );
		}
		check_admin_referer( 'efi_action' );
		update_option( EFI_Importer::OPT_LOG, array() );
		set_transient( 'efi_notice', array( 'msg' => 'Log cleared.', 'type' => 'success' ), 120 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Render the admin page.
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'You are not allowed to manage these settings.' );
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
			echo '<div class="notice notice-error"><p><strong>The Events Calendar is not active.</strong> Install/activate the free The Events Calendar plugin; this importer writes its events.</p></div>';
		}
		?>
		<div class="wrap">
			<h1>Event Feed Importer</h1>
			<p class="description">Imports events from ICS feeds into The Events Calendar. No license or remote service required.</p>

			<?php self::render_run_results(); ?>
			<?php self::render_test_result(); ?>

			<h2 class="title">Settings</h2>
			<form method="post">
				<?php wp_nonce_field( 'efi_settings', '_efi_nonce' ); ?>
				<input type="hidden" name="efi_save_settings" value="1" />
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="efi_feeds">Feed URLs</label></th>
						<td>
							<textarea id="efi_feeds" name="efi_feeds" rows="6" class="large-text code" placeholder="https://calendar.google.com/calendar/ical/.../basic.ics&#10;Concerts :: https://example.com/concerts.ics"><?php echo esc_textarea( $settings['feeds_raw'] ); ?></textarea>
							<p class="description">
								One feed per line. Lines starting with # are ignored.<br />
								Optional category per feed: <code>Category Name :: https://example.com/calendar.ics</code><br />
								For Google Calendar use the calendar's <em>Secret address in iCal format</em> (Settings &rarr; Integrate calendar).
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efi_interval">Import interval</label></th>
						<td>
							<select id="efi_interval" name="efi_interval">
								<?php
								$intervals = array(
									900    => 'Every 15 minutes',
									1800   => 'Every 30 minutes',
									3600   => 'Hourly',
									21600  => 'Every 6 hours',
									43200  => 'Every 12 hours',
									86400  => 'Daily',
								);
								foreach ( $intervals as $value => $label ) :
									?>
									<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( (int) $settings['interval'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description">Runs via WP-Cron, so it needs site traffic or a real cron job (see README).</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efi_category_default">Default category</label></th>
						<td>
							<input type="text" id="efi_category_default" name="efi_category_default" class="regular-text" value="<?php echo esc_attr( $settings['category_default'] ); ?>" />
							<p class="description">Used for feeds without their own category and without a calendar name (X-WR-CALNAME).</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efi_post_status">Post status</label></th>
						<td>
							<select id="efi_post_status" name="efi_post_status">
								<option value="publish" <?php selected( $settings['post_status'], 'publish' ); ?>>Published</option>
								<option value="draft" <?php selected( $settings['post_status'], 'draft' ); ?>>Draft</option>
								<option value="pending" <?php selected( $settings['post_status'], 'pending' ); ?>>Pending review</option>
							</select>
							<p class="description">Status for newly imported events. Updating never changes the status you set manually.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efi_removal">Event leaves the feed</label></th>
						<td>
							<select id="efi_removal" name="efi_removal">
								<option value="draft" <?php selected( $settings['removal'], 'draft' ); ?>>Set to draft (recommended)</option>
								<option value="trash" <?php selected( $settings['removal'], 'trash' ); ?>>Move to trash</option>
								<option value="leave" <?php selected( $settings['removal'], 'leave' ); ?>>Leave untouched</option>
							</select>
							<p class="description">Applied when an event is deleted from the source calendar, or a recurring instance is cancelled.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Import window</th>
						<td>
							<input type="number" min="0" max="365" name="efi_backfill" value="<?php echo esc_attr( (string) (int) $settings['backfill_days'] ); ?>" class="small-text" /> days back
							&nbsp;&nbsp;
							<input type="number" min="1" max="36" name="efi_horizon" value="<?php echo esc_attr( (string) (int) $settings['horizon_months'] ); ?>" class="small-text" /> months ahead
							<p class="description">Occurrences outside this window are neither imported nor removed.</p>
						</td>
					</tr>
				</table>
				<?php submit_button( 'Save settings' ); ?>
			</form>

			<h2 class="title">Actions</h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Run import now</th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
							<input type="hidden" name="action" value="efi_run_now" />
							<?php wp_nonce_field( 'efi_action' ); ?>
							<?php submit_button( 'Run now', 'secondary', 'submit', false ); ?>
						</form>
						<p class="description">Imports all feeds above once, without waiting for the schedule.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="efi_test_url">Test a feed</label></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="efi_test_feed" />
							<?php wp_nonce_field( 'efi_action' ); ?>
							<input type="url" id="efi_test_url" name="efi_test_url" class="large-text" placeholder="https://calendar.google.com/calendar/ical/.../basic.ics" />
							<p><button type="submit" class="button button-secondary">Test (import nothing)</button></p>
							<p class="description">Fetches and parses the URL, shows what would be imported.</p>
						</form>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="efi_upload_category">Import an .ics file</label></th>
					<td>
						<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="efi_upload_file" />
							<?php wp_nonce_field( 'efi_action' ); ?>
							<input type="file" id="efi_file" name="efi_file" accept=".ics,.ical,text/calendar" />
							<input type="text" id="efi_upload_category" name="efi_upload_category" placeholder="Category (optional)" />
							<p><button type="submit" class="button button-secondary">Import file</button></p>
							<p class="description">One-time import. Uploading an updated copy of the same file updates existing events; it never removes events that are missing from the file.</p>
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
		$state = get_option( EFI_Importer::OPT_STATE, array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		$next = wp_next_scheduled( self::CRON );
		?>
		<h2 class="title">Feed status</h2>
		<?php if ( ! $feeds ) : ?>
			<p>No feeds configured yet.</p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:900px;">
				<thead>
					<tr><th>Feed</th><th>Category</th><th>Last run</th><th>Result</th><th>Counts</th></tr>
				</thead>
				<tbody>
					<?php foreach ( $feeds as $feed ) :
						$last = isset( $state[ $feed['id'] ]['last'] ) ? $state[ $feed['id'] ]['last'] : array();
						$counts = '';
						if ( $last ) {
							$counts = sprintf(
								'%1$d found / %2$d new / %3$d updated / %4$d removed',
								isset( $last['total'] ) ? (int) $last['total'] : 0,
								isset( $last['created'] ) ? (int) $last['created'] : 0,
								isset( $last['updated'] ) ? (int) $last['updated'] : 0,
								isset( $last['removed'] ) ? (int) $last['removed'] : 0
							);
						}
						?>
						<tr>
							<td><code style="word-break:break-all;"><?php echo esc_html( $feed['url'] ); ?></code></td>
							<td><?php echo esc_html( '' !== $feed['category'] ? $feed['category'] : '-' ); ?></td>
							<td><?php echo ! empty( $last['t'] ) ? esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $last['t'] ), 'Y-m-d H:i' ) ) : 'never'; ?></td>
							<td>
								<?php if ( ! $last ) : ?>
									&mdash;
								<?php elseif ( empty( $last['ok'] ) ) : ?>
									<span style="color:#b32d2e;">Error: <?php echo esc_html( isset( $last['error'] ) ? $last['error'] : 'unknown' ); ?></span>
								<?php else : ?>
									<span style="color:#00735c;">OK</span>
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
				Next scheduled import: <?php echo esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next ), 'Y-m-d H:i' ) ); ?>
			<?php else : ?>
				No import scheduled (no feeds saved yet).
			<?php endif; ?>
		</p>
		<?php
	}

	private static function render_run_results() {
		$results = get_transient( 'efi_run_results' );
		if ( ! $results ) {
			return;
		}
		delete_transient( 'efi_run_results' );
		?>
		<div class="card" style="max-width:900px;">
			<h2 class="title">Last run</h2>
			<table class="widefat striped">
				<thead><tr><th>Feed</th><th>Found</th><th>Created</th><th>Updated</th><th>Unchanged</th><th>Removed</th><th>Errors</th></tr></thead>
				<tbody>
					<?php foreach ( $results as $r ) :
						$s = isset( $r['summary'] ) ? $r['summary'] : array();
						$error = ! empty( $s['error'] ) ? $s['error'] : ( ! empty( $s['errors'] ) ? $s['errors'] . ' event write errors' : '' );
						?>
						<tr>
							<td><code style="word-break:break-all;"><?php echo esc_html( $r['url'] ); ?></code></td>
							<td><?php echo esc_html( isset( $s['total'] ) ? (int) $s['total'] : '-' ); ?></td>
							<td><?php echo esc_html( isset( $s['created'] ) ? (int) $s['created'] : 0 ); ?></td>
							<td><?php echo esc_html( isset( $s['updated'] ) ? (int) $s['updated'] : 0 ); ?></td>
							<td><?php echo esc_html( isset( $s['skipped'] ) ? (int) $s['skipped'] : 0 ); ?></td>
							<td><?php echo esc_html( isset( $s['removed'] ) ? (int) $s['removed'] : 0 ); ?></td>
							<td><?php echo $error ? '<span style="color:#b32d2e;">' . esc_html( $error ) . '</span>' : '-'; ?></td>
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
		<div class="card" style="max-width:900px;">
			<h2 class="title">Feed test</h2>
			<?php if ( empty( $t['ok'] ) ) : ?>
				<p style="color:#b32d2e;"><strong>Failed:</strong> <?php echo esc_html( isset( $t['error'] ) ? $t['error'] : 'unknown error' ); ?></p>
				<?php if ( ! empty( $t['body'] ) ) : ?>
					<pre style="white-space:pre-wrap;overflow-wrap:anywhere;"><?php echo esc_html( (string) $t['body'] ); ?></pre>
				<?php endif; ?>
			<?php else : ?>
				<p>
					<strong>OK.</strong>
					<?php
					echo esc_html( (int) $t['total'] ) . ' occurrence(s) in the import window';
					echo $t['calendar_name'] ? ' from calendar "' . esc_html( $t['calendar_name'] ) . '"' : '';
					echo ! empty( $t['truncated'] ) ? ' (list truncated)' : '';
					?>
				</p>
				<?php if ( ! empty( $t['warnings'] ) ) : ?>
					<ul style="list-style:disc;margin-left:18px;">
						<?php foreach ( $t['warnings'] as $w ) : ?>
							<li style="color:#8a6d1a;"><?php echo esc_html( $w ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( ! empty( $t['sample'] ) ) : ?>
					<ul style="list-style:disc;margin-left:18px;">
						<?php foreach ( $t['sample'] as $row ) : ?>
							<li><code><?php echo esc_html( $row ); ?></code></li>
						<?php endforeach; ?>
					</ul>
					<p class="description">First 12 occurrences only. Save the feed, then use "Run now" to import.</p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_log() {
		$log = get_option( EFI_Importer::OPT_LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log = array_slice( array_reverse( $log ), 0, 40 );
		?>
		<h2 class="title">Log</h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="efi_clear_log" />
			<?php wp_nonce_field( 'efi_action' ); ?>
			<p><button type="submit" class="button-link" style="color:#b32d2e;">Clear log</button></p>
		</form>
		<?php if ( ! $log ) : ?>
			<p>No log entries yet.</p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:900px;">
				<tbody>
					<?php foreach ( $log as $entry ) :
						$color = 'error' === $entry['level'] ? '#b32d2e' : ( 'warning' === $entry['level'] ? '#8a6d1a' : '' );
						?>
						<tr>
							<td style="white-space:nowrap;"><?php echo esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $entry['t'] ), 'Y-m-d H:i' ) ); ?></td>
							<td style="color:<?php echo esc_attr( $color ); ?>;"><?php echo esc_html( $entry['msg'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}
}

EFI_Plugin::init();
