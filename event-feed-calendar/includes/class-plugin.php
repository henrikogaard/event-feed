<?php
/**
 * Shared bootstrap and scheduled imports for Event Feed Calendar.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once EVENT_FEED_CALENDAR_PATH . 'includes/class-ics-parser.php';
require_once EVENT_FEED_CALENDAR_PATH . 'includes/class-grid.php';
require_once EVENT_FEED_CALENDAR_PATH . 'includes/class-post-types.php';
require_once EVENT_FEED_CALENDAR_PATH . 'includes/class-importer.php';
require_once EVENT_FEED_CALENDAR_PATH . 'includes/class-edits.php';
require_once EVENT_FEED_CALENDAR_PATH . 'includes/class-calendar.php';
require_once EVENT_FEED_CALENDAR_PATH . 'includes/class-shortcodes.php';
require_once EVENT_FEED_CALENDAR_PATH . 'includes/class-widget.php';
require_once EVENT_FEED_CALENDAR_PATH . 'includes/class-admin.php';
require_once EVENT_FEED_CALENDAR_PATH . 'includes/class-alerts.php';
require_once EVENT_FEED_CALENDAR_PATH . 'includes/class-bulletins.php';
require_once EVENT_FEED_CALENDAR_PATH . 'includes/class-hub.php';
require_once EVENT_FEED_CALENDAR_PATH . 'includes/class-subscribers.php';

final class Event_Feed_Calendar_Plugin {

	const OPT_SETTINGS = 'efc_settings';
	const CRON         = 'efc_cron_import';
	const CRON_SCHED   = 'efc_interval';
	const LOCK         = 'efc_import_lock';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'load_translations' ), 1 );
		Event_Feed_Calendar_Post_Types::init();
		Event_Feed_Calendar_Edits::init();
		Event_Feed_Calendar::init();
		Event_Feed_Calendar_Shortcodes::init();
		Event_Feed_Calendar_Alerts::init();
		Event_Feed_Calendar_Bulletins::init();
		Event_Feed_Calendar_Subscribers::init();

		if ( is_admin() ) {
			Event_Feed_Calendar_Admin::init();
		}

		add_action( 'widgets_init', array( __CLASS__, 'register_widget' ) );

		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( self::CRON, array( __CLASS__, 'cron_run' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'ensure_schedule' ) );
	}

	public static function load_translations() {
		// WordPress loads directory language packs. Fall back to the bundled translation on standalone sites.
		$locale = determine_locale();
		if ( 'nb_NO' === $locale && ! file_exists( WP_LANG_DIR . '/plugins/event-feed-calendar-nb_NO.mo' ) ) {
			load_textdomain( 'event-feed-calendar', EVENT_FEED_CALENDAR_PATH . 'languages/event-feed-calendar-nb_NO.mo' );
		}
	}

	public static function register_widget() {
		register_widget( 'Event_Feed_Calendar_Upcoming_Widget' );
	}

	/**
	 * @return array
	 */
	public static function defaults() {
		return array(
			'feeds_raw'        => '',
			'interval'         => 3600,
			'post_status'      => 'publish',
			'removal'          => 'draft',
			'backfill_days'    => 30,
			'horizon_months'   => 12,
			'category_default' => '',
			'week_start'       => 1,
			'archive_view'     => 'grid',
			'list_per_page'    => 25,
			'email_alerts'     => '',
			'filters'          => '',
			'notice_art'       => '',
			'disable_rsvp'     => false,
			'enable_conditions' => false,
			'notice_title'     => '',
			'notice_times'     => '',
			'notice_text'      => '',
			'notice_filter'    => '',
			'hide_categories'  => false,
			'image_hosts'      => '',
			'events_slug'      => 'events',
			'single_slug'      => '',
		);
	}

	/**
	 * @return array
	 */
	public static function settings() {
		$saved = get_option( self::OPT_SETTINGS, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	/**
	 * Parse one source line into a source definition.
	 *
	 * Syntax per line (an optional "Category :: " prefix is stripped first):
	 *   ics https://example.com/basic.ics          (default type)
	 *   fb https://www.facebook.com/SomePage
	 *   html https://example.com/whats-on           (schema.org JSON-LD auto)
	 *   html https://example.com/list {"item":...}  (custom selectors)
	 * A facebook.com URL without a prefix is auto-detected as "fb".
	 *
	 * @param string $line
	 * @return array|null { id, type, url, config, category }
	 */
	public static function parse_source_line( $line ) {
		$line = trim( (string) $line );
		if ( '' === $line || '#' === $line[0] ) {
			return null;
		}
		$category = '';
		$pos = strpos( $line, '::' );
		if ( false !== $pos ) {
			$category = trim( substr( $line, 0, $pos ) );
			$line = trim( substr( $line, $pos + 2 ) );
		}

		$type = 'ics';
		$rest = $line;
		if ( preg_match( '/^(ics|ical|fb|facebook|html|web)\s+(.+)$/i', $line, $m ) ) {
			$word = strtolower( $m[1] );
			$type = in_array( $word, array( 'fb', 'facebook' ), true ) ? 'fb' : ( 'html' === $word || 'web' === $word ? 'html' : 'ics' );
			$rest = $m[2];
		} elseif ( false !== stripos( $line, 'facebook.com/' ) && preg_match( '#^https?://#i', $line ) ) {
			$type = 'fb';
			$rest = $line;
		}

		$config = array();
		if ( 'html' === $type && preg_match( '/(\{.*\})\s*$/s', $rest, $cm ) ) {
			$decoded = json_decode( $cm[1], true );
			if ( is_array( $decoded ) ) {
				$config = $decoded;
				$rest = trim( substr( $rest, 0, strlen( $rest ) - strlen( $cm[1] ) ) );
			}
		}

		$url = preg_replace( '#^webcal://#i', 'https://', trim( $rest ) );
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return null;
		}
		return array(
			'id'       => substr( md5( $type . '|' . $url ), 0, 12 ),
			'type'     => $type,
			'url'      => $url,
			'config'   => $config,
			'category' => $category,
		);
	}

	// Only the full edition loads this class, even if an update left old files on disk.
	public static function supports_scraping() {
		return class_exists( 'Event_Feed_Calendar_Web_Sources', false );
	}

	/**
	 * Parsed source list from the settings textarea.
	 *
	 * @return array[] Each: { id, type, url, config, category }
	 */
	public static function get_feeds( $include_paused = false ) {
		$settings = self::settings();
		$feeds = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $settings['feeds_raw'] ) as $line ) {
			$feed = self::parse_source_line( $line );
			if ( null !== $feed && ( 'ics' === $feed['type'] || $include_paused || self::supports_scraping() ) ) {
				$feeds[] = $feed;
			}
		}
		return $feeds;
	}

	// One row per filter. Only literal keywords are accepted.
	public static function filters() {
		$filters = array();
		foreach ( explode( "\n", self::settings()['filters'] ) as $line ) {
			$fields = array_map( 'trim', explode( '|', $line, 3 ) );
			if ( count( $fields ) !== 3 || ! $fields[1] ) {
				continue;
			}
			$key = sanitize_key( $fields[0] );
			$words = array_filter( array_map( 'trim', explode( ',', $fields[2] ) ) );
			if ( $key && $words ) {
				$filters[ $key ] = array( 'label' => $fields[1], 'words' => $words );
			}
		}
		return $filters;
	}

	public static function activate() {
		add_option( self::OPT_SETTINGS, self::defaults(), '', 'no' );
		add_option( Event_Feed_Calendar_Importer::OPT_STATE, array(), '', 'no' );
		add_option( Event_Feed_Calendar_Importer::OPT_LOG, array(), '', 'no' );
		add_option( 'efc_tec_migrated', array(), '', 'no' );

		Event_Feed_Calendar_Post_Types::register_all();
		flush_rewrite_rules();
		self::reschedule();
	}

	public static function deactivate() {
		wp_unschedule_hook( Event_Feed_Calendar_Alerts::HOOK );
		foreach ( array( 'efc_hourly', 'efc_monday', 'efc_send_batch', 'efc_check_change' ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
		wp_clear_scheduled_hook( self::CRON );
		delete_transient( self::LOCK );
		delete_option( 'rewrite_rules' );
	}

	public static function uninstall() {
		self::deactivate();
		Event_Feed_Calendar_Alerts::uninstall();
		delete_option( self::OPT_SETTINGS );
		delete_option( Event_Feed_Calendar_Importer::OPT_STATE );
		delete_option( Event_Feed_Calendar_Importer::OPT_LOG );
		delete_option( 'efc_tec_migrated' );
		delete_transient( self::LOCK );
		delete_transient( 'efc_notice' );
		delete_transient( 'efc_run_results' );
		delete_transient( 'event_feed_calendar_run_results' );
		delete_transient( 'efc_test_result' );
	}

	/**
	 * @param array $schedules
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$settings = self::settings();
		$schedules[ self::CRON_SCHED ] = array(
			'interval' => max( 900, (int) $settings['interval'] ),
			'display'  => 'Event Feed Calendar',
		);
		return $schedules;
	}

	public static function reschedule() {
		wp_clear_scheduled_hook( self::CRON );
		self::ensure_schedule();
	}

	// Recover a missing cron entry without resetting an existing run's due time.
	public static function ensure_schedule() {
		$scheduled = wp_next_scheduled( self::CRON );
		$feeds = self::get_feeds();
		if ( $scheduled && ! $feeds ) {
			wp_clear_scheduled_hook( self::CRON );
		} elseif ( ! $scheduled && $feeds ) {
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
			Event_Feed_Calendar_Importer::run_feeds();
		} catch ( Exception $e ) {
			Event_Feed_Calendar_Importer::log( __( 'The scheduled import failed.', 'event-feed-calendar' ), 'error' );
		} finally {
			delete_transient( self::LOCK );
		}
		self::ensure_schedule();
	}
}

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	register_activation_hook( EVENT_FEED_CALENDAR_PLUGIN_FILE, array( 'Event_Feed_Calendar_Plugin', 'activate' ) );
	register_deactivation_hook( EVENT_FEED_CALENDAR_PLUGIN_FILE, array( 'Event_Feed_Calendar_Plugin', 'deactivate' ) );
	Event_Feed_Calendar_Plugin::init();
}
