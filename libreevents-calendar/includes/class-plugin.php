<?php
/**
 * Shared bootstrap and scheduled imports for LibreEvents Calendar.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-storage.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-ics-parser.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-grid.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-post-types.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-importer.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-edits.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-calendar.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-shortcodes.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-widget.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-admin.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-alerts.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-bulletins.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-hub.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-subscribers.php';

final class LibreEvents_Calendar_Plugin {

	const OPT_SETTINGS = 'libreevents_settings';
	const CRON         = 'libreevents_cron_import';
	const CRON_SCHED   = 'libreevents_interval';
	const LOCK         = 'libreevents_import_lock';

	public static function init() {
		if ( self::legacy_active() ) {
			add_action( 'admin_notices', array( __CLASS__, 'legacy_notice' ) );
			return;
		}
		add_action( 'init', array( __CLASS__, 'load_translations' ), 1 );
		LibreEvents_Calendar_Post_Types::init();
		LibreEvents_Calendar_Edits::init();
		LibreEvents_Calendar::init();
		LibreEvents_Calendar_Shortcodes::init();
		LibreEvents_Calendar_Alerts::init();
		LibreEvents_Calendar_Bulletins::init();
		LibreEvents_Calendar_Subscribers::init();

		if ( is_admin() ) {
			LibreEvents_Calendar_Admin::init();
		}

		add_action( 'widgets_init', array( __CLASS__, 'register_widget' ) );

		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
		add_action( self::CRON, array( __CLASS__, 'cron_run' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'ensure_schedule' ) );
	}

	public static function load_translations() {
		// WordPress loads directory language packs. Fall back to the bundled translation on standalone sites.
		$locale = determine_locale();
		if ( 'nb_NO' === $locale && ! file_exists( WP_LANG_DIR . '/plugins/libreevents-calendar-nb_NO.mo' ) ) {
			load_textdomain( 'libreevents-calendar', LIBREEVENTS_CALENDAR_PATH . 'languages/libreevents-calendar-nb_NO.mo' );
		}
	}

	public static function register_widget() {
		register_widget( 'LibreEvents_Calendar_Upcoming_Widget' );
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
		return class_exists( 'LibreEvents_Calendar_Web_Sources', false );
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

	private static function legacy_active() {
		return ( defined( 'EVENT_FEED_CALENDAR_PLUGIN_FILE' ) && class_exists( 'Event_Feed_Calendar_Plugin', false ) )
			|| ( defined( 'EFC_PLUGIN_FILE' ) && class_exists( 'EFC_Plugin', false ) );
	}

	public static function legacy_notice() {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Deactivate Event Feed Calendar to use LibreEvents Calendar.', 'libreevents-calendar' ) . '</p></div>';
	}

	public static function activate() {
		if ( self::legacy_active() ) {
			wp_die( esc_html__( 'Deactivate Event Feed Calendar before activating LibreEvents Calendar. Keep it installed until the upgrade is complete.', 'libreevents-calendar' ) );
		}
		LibreEvents_Storage::upgrade();
		add_option( self::OPT_SETTINGS, self::defaults(), '', 'no' );
		add_option( LibreEvents_Calendar_Importer::OPT_STATE, array(), '', 'no' );
		add_option( LibreEvents_Calendar_Importer::OPT_LOG, array(), '', 'no' );
		add_option( 'libreevents_tec_migrated', array(), '', 'no' );

		LibreEvents_Calendar_Post_Types::register_all();
		flush_rewrite_rules();
		self::reschedule();
	}

	public static function deactivate() {
		wp_unschedule_hook( LibreEvents_Calendar_Alerts::HOOK );
		foreach ( array( 'libreevents_hourly', 'libreevents_monday', 'libreevents_send_batch', 'libreevents_check_change' ) as $hook ) {
			wp_unschedule_hook( $hook );
		}
		wp_clear_scheduled_hook( self::CRON );
		delete_transient( self::LOCK );
		delete_option( 'rewrite_rules' );
	}

	public static function uninstall() {
		self::deactivate();
		LibreEvents_Calendar_Alerts::uninstall();
		delete_option( self::OPT_SETTINGS );
		delete_option( LibreEvents_Calendar_Importer::OPT_STATE );
		delete_option( LibreEvents_Calendar_Importer::OPT_LOG );
		delete_option( 'libreevents_tec_migrated' );
		delete_transient( self::LOCK );
		delete_transient( 'libreevents_notice' );
		delete_transient( 'libreevents_run_results' );
		delete_transient( 'libreevents_calendar_run_results' );
		delete_transient( 'libreevents_test_result' );
	}

	/**
	 * @param array $schedules
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		$settings = self::settings();
		$schedules[ self::CRON_SCHED ] = array(
			'interval' => max( 900, (int) $settings['interval'] ),
			'display'  => 'LibreEvents Calendar',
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
			LibreEvents_Calendar_Importer::run_feeds();
		} catch ( Exception $e ) {
			LibreEvents_Calendar_Importer::log( __( 'The scheduled import failed.', 'libreevents-calendar' ), 'error' );
		} finally {
			delete_transient( self::LOCK );
		}
		self::ensure_schedule();
	}
}

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	register_activation_hook( LIBREEVENTS_CALENDAR_PLUGIN_FILE, array( 'LibreEvents_Calendar_Plugin', 'activate' ) );
	register_deactivation_hook( LIBREEVENTS_CALENDAR_PLUGIN_FILE, array( 'LibreEvents_Calendar_Plugin', 'deactivate' ) );
	// Wait for other plugins so the two editions cannot both register the same archive.
	if ( did_action( 'plugins_loaded' ) ) {
		LibreEvents_Calendar_Plugin::init();
	} else {
		add_action( 'plugins_loaded', array( 'LibreEvents_Calendar_Plugin', 'init' ) );
	}
}
