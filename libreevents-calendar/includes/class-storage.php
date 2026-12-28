<?php
/** Preserve existing event IDs, taxonomy relationships, widget instances and editor overrides. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// A site's content schema must survive deactivation, plugin deletion and reinstallation.
// New installs never register the old post type, taxonomies or metadata.
define( 'LIBREEVENTS_LEGACY_EVENTS', (bool) get_option( 'libreevents_legacy_events' ) || LibreEvents_Storage::has_previous_settings() );

final class LibreEvents_Storage {
	const EVENT     = LIBREEVENTS_LEGACY_EVENTS ? 'ef_event' : 'libreevents_event';
	const CATEGORY  = LIBREEVENTS_LEGACY_EVENTS ? 'ef_event_cat' : 'libreevents_event_cat';
	const VENUE     = LIBREEVENTS_LEGACY_EVENTS ? 'ef_venue' : 'libreevents_venue';
	const ORGANIZER = LIBREEVENTS_LEGACY_EVENTS ? 'ef_organizer' : 'libreevents_organizer';
	const WIDGET    = LIBREEVENTS_LEGACY_EVENTS ? 'efc_upcoming_widget' : 'libreevents_upcoming_widget';
	const META      = LIBREEVENTS_LEGACY_EVENTS ? '_ef_' : '_libreevents_';
	const TERM_META = LIBREEVENTS_LEGACY_EVENTS ? '_ef_' : '_';
	const EXTRA     = LIBREEVENTS_LEGACY_EVENTS ? '_efc_' : '_libreevents_';

	public static function has_previous_settings() {
		if ( false !== get_option( 'libreevents_settings' ) ) {
			return false;
		}
		$old = get_option( 'efc_settings' );
		return is_array( $old ) && isset( $old['feeds_raw'], $old['interval'], $old['events_slug'] )
			&& is_string( $old['feeds_raw'] ) && is_numeric( $old['interval'] ) && is_string( $old['events_slug'] );
	}

	// The legacy uninstaller removes settings and participation data. Move those
	// records before activation, preserving option IDs used as delivery cursors.
	public static function upgrade() {
		if ( ! self::has_previous_settings() ) {
			return;
		}
		global $wpdb;
		$after = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT option_id, option_name FROM $wpdb->options WHERE option_id > %d
				AND (option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s)
				ORDER BY option_id LIMIT 200",
				$after, $wpdb->esc_like( 'efc_' ) . '%', $wpdb->esc_like( '_transient_efc_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_efc_' ) . '%'
			) );
			if ( $wpdb->last_error ) {
				self::failed();
			}
			foreach ( $rows as $row ) {
				$after = (int) $row->option_id;
				$name  = $row->option_name;
				if ( preg_match( '/^efc_(?:state|log|tec_migrated|alert_key|digest_week|history_\d+|subscriber_[a-f0-9]{64}|(?:guest|waitlist)_\d+_[a-f0-9]{64}|broadcast_[a-f0-9-]{36})$/D', $name )
					|| preg_match( '/^_transient_(?:timeout_)?efc_(?:pending_[a-f0-9]{64}|booking_(?:wait_)?\d+_[a-f0-9]{64}|(?:cooldown|daily|rate|before)_[a-f0-9_]+)$/D', $name ) ) {
					self::move( $name );
				} elseif ( preg_match( '/^efc_(pending|booking)_ref_((?:wait_)?(?:\d+_)?[a-f0-9]{64})$/D', $name, $match ) ) {
					// An external object cache stores the transient outside the options table.
					$key = $match[1] . '_' . $match[2];
					$ttl = (int) get_option( $name ) - time();
					$value = get_transient( 'efc_' . $key );
					if ( false !== $value && $ttl > 0 && ! set_transient( 'libreevents_' . $key, $value, $ttl ) ) {
						self::failed();
					}
					self::move( $name );
					delete_transient( 'efc_' . $key );
				}
			}
		} while ( 200 === count( $rows ) );

		// Move settings last so an interrupted migration can resume on reactivation.
		add_option( 'libreevents_legacy_events', 1, '', false );
		if ( ! get_option( 'libreevents_legacy_events' ) ) {
			self::failed();
		}
		self::move( 'efc_settings' );
		wp_clear_scheduled_hook( 'efc_cron_import' );
	}

	private static function move( $name ) {
		global $wpdb;
		$new = substr_replace( $name, 'libreevents_', strpos( $name, 'efc_' ), 4 );
		// WordPress has no option rename API. The unique index prevents overwrites.
		if ( 1 !== $wpdb->update( $wpdb->options, array( 'option_name' => $new ), array( 'option_name' => $name ) ) ) {
			self::failed();
		}
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( $new, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	private static function failed() {
		wp_die( esc_html__( 'Calendar could not move the saved data. Keep both plugins installed and check the database before retrying activation.', 'libreevents-calendar' ) );
	}
}
