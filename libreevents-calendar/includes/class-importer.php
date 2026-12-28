<?php
/**
 * Importer layer: turns parsed ICS occurrences into event posts, keeps a
 * per-feed registry for deduplication, and applies the removal behavior to
 * events that disappear from a feed.
 *
 * Event meta layout:
 *   _libreevents_start_ts / _libreevents_end_ts       UTC timestamps used for queries (all-day
 *                                   events are anchored to site-timezone
 *                                   midnight so range queries stay precise).
 *   _libreevents_start_local / _libreevents_end_local Wall-clock "Y-m-d H:i:s" strings.
 *   _libreevents_tz                          Event timezone id ("" = site/floating).
 *   _libreevents_all_day                     "1" / "0".
 *   _libreevents_url                         Event website URL.
 *   _libreevents_key / _libreevents_series / _libreevents_feed / _libreevents_hash / _libreevents_time  Import bookkeeping.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LibreEvents_Calendar_Importer {

	const OPT_STATE = 'libreevents_state';
	const OPT_LOG   = 'libreevents_log';
	const MAX_FEED_BYTES = 5242880;

	/** @var array<string, int> Recent series lookups within the current run. */
	private static $series_cache = array();

	/** Ignore the importer's own WordPress hooks only for this event. */
	private static $writing = 0;

	public static function writing( $id ) {
		return self::$writing === (int) $id;
	}

	/** Never put a private subscription path or query in a report. */
	public static function source_label( array $feed ) {
		return wp_parse_url( $feed['url'], PHP_URL_HOST ) . ' / ' . $feed['id'];
	}

	private static function supports_source( array $feed ) {
		return 'ics' === $feed['type'] || ( LibreEvents_Calendar_Plugin::supports_scraping() && LibreEvents_Calendar_Web_Sources::supports( $feed['type'] ) );
	}

	/**
	 * Import all sources supported by this build.
	 * Returns a per-source report.
	 *
	 * @return array[] Each entry: { label, category, summary }
	 */
	public static function run_feeds( $manual = false ) {
		$reports  = array();
		$settings = LibreEvents_Calendar_Plugin::settings();
		foreach ( LibreEvents_Calendar_Plugin::get_feeds() as $feed ) {
			if ( ! self::supports_source( $feed ) ) {
				continue;
			}
			$report = array(
				'label'    => self::source_label( $feed ),
				'category' => $feed['category'],
				'summary'  => array(),
			);

			$warnings = array();
			$source = self::source_occurrences( $feed, $warnings, false, $manual );

			if ( null !== $source['error'] ) {
				/* translators: 1: source ID, 2: error message. */
				self::log( sprintf( __( 'Source %1$s failed. %2$s', 'libreevents-calendar' ), $feed['id'], $source['error'] ), 'error' );
				$report['summary'] = array( 'ok' => 0, 'error' => $source['error'] );
				self::save_feed_state( $feed['id'], array(), $report['summary'], true );
				$reports[] = $report;
				continue;
			}
			foreach ( $warnings as $w ) {
				self::log( $w, 'warning' );
			}
			$report['summary'] = self::import_parsed(
				$source['occurrences'],
				$source['truncated'],
				$source['calendar_name'],
				$feed['id'],
				$feed['category'],
				$settings,
				true,
				$source['snapshot'] ?? ''
			);
			if ( $report['summary']['ok'] && ! empty( $source['history'] ) ) {
				self::backfill_covers( $source['history'], $settings['image_hosts'] );
			}
			$reports[] = $report;
		}
		return $reports;
	}

	/**
	 * Fetch and parse one source without writing anything. Used by both the
	 * scheduled import and the admin "Test" preview.
	 *
	 * @param array    $feed     { type, url, config, category }
	 * @param string[] $warnings Collected warnings (written back).
	 * @param bool     $preview  Preview mode limits follow-up requests.
	 * @return array { error, occurrences, calendar_name, truncated }
	 */
	public static function source_occurrences( array $feed, array &$warnings = array(), $preview = false, $manual = false ) {
		$result = array(
			'error'         => null,
			'occurrences'   => array(),
			'calendar_name' => null,
			'truncated'     => false,
		);
		if ( ! self::supports_source( $feed ) ) {
			$result['error'] = __( 'This source type is unavailable in this build.', 'libreevents-calendar' );
			return $result;
		}
		$settings = LibreEvents_Calendar_Plugin::settings();
		$utc = new DateTimeZone( 'UTC' );
		$opts = array(
			'default_tz'   => wp_timezone(),
			'now'          => new DateTimeImmutable( 'now', $utc ),
			'window_start' => ( new DateTimeImmutable( 'now', $utc ) )->modify( '-' . max( 0, (int) $settings['backfill_days'] ) . ' days' ),
			'window_end'   => ( new DateTimeImmutable( 'now', $utc ) )->modify( '+' . max( 1, (int) $settings['horizon_months'] ) . ' months' ),
		);

		$resp = self::fetch( $feed['url'] );
		if ( is_wp_error( $resp ) ) {
			$result['error'] = $resp->get_error_message();
			return $result;
		}
		$body = (string) wp_remote_retrieve_body( $resp );
		if ( 'ics' !== $feed['type'] ) {
			$result = LibreEvents_Calendar_Web_Sources::parse( $feed, $body, $opts, $preview );
			if ( $result['truncated'] ) {
				$warnings[] = __( 'Some events on this page could not be read.', 'libreevents-calendar' );
			}
			return $result;
		}

		$parsed = LibreEvents_Calendar_ICS_Parser::parse( $body, array(
			'default_tz'   => $opts['default_tz'],
			'window_start' => $opts['window_start'],
			'window_end'   => $opts['window_end'],
		) );
		if ( null !== $parsed['error'] ) {
			$result['error'] = self::parse_error( $parsed['error'] );
			return $result;
		}
		// Detailed parser messages can contain private feed data.
		if ( $parsed['warnings'] ) {
			$warnings[] = __( 'Some iCalendar data could not be read.', 'libreevents-calendar' );
		}
		$result['occurrences'] = $parsed['occurrences'];
		$result['truncated'] = self::incomplete( $parsed );
		if ( $manual && $settings['image_hosts'] && ! $preview && ! $result['truncated'] ) {
			$history = LibreEvents_Calendar_ICS_Parser::parse( $body, array(
				'default_tz' => wp_timezone(),
				'window_start' => $opts['now']->modify( '-1 year' ),
				'window_end' => $opts['window_start']->modify( '-1 second' ),
			) );
			if ( LibreEvents_Calendar_ICS_Parser::ERROR_LIMIT === $history['error'] ) {
				$result['occurrences'] = array();
				$result['error'] = self::parse_error( $history['error'] );
				return $result;
			}
			if ( null === $history['error'] && ! self::incomplete( $history ) ) {
				$result['history'] = $history['occurrences'];
			}
		}
		$result['calendar_name'] = $parsed['calendar_name'];
		$result['snapshot'] = $parsed['snapshot'];
		return $result;
	}

	/**
	 * Import a raw ICS payload (manual file uploads).
	 *
	 * @param string $ics
	 * @param string $feed_id  Stable feed id, or 'manual' for file uploads.
	 * @param string $category Optional category name for imported events.
	 * @param array  $settings Plugin settings.
	 * @param bool   $sweep   When false (manual file uploads) events that are
	 *                        absent from this payload are left alone.
	 * @return array Summary: ok, total, created, updated, skipped, removed, errors, error
	 */
	public static function import_content( $ics, $feed_id, $category, array $settings, $sweep = true ) {
		$utc = new DateTimeZone( 'UTC' );
		$now = new DateTimeImmutable( 'now', $utc );
		$parsed = LibreEvents_Calendar_ICS_Parser::parse( $ics, array(
			'default_tz'   => wp_timezone(),
			'window_start' => $now->modify( '-' . max( 0, (int) $settings['backfill_days'] ) . ' days' ),
			'window_end'   => $now->modify( '+' . max( 1, (int) $settings['horizon_months'] ) . ' months' ),
		) );
		if ( null !== $parsed['error'] ) {
			$error = self::parse_error( $parsed['error'] );
			self::log( $error, 'error' );
			if ( $sweep ) {
				self::save_feed_state( $feed_id, array(), array( 'ok' => 0, 'error' => $error ), true );
			}
			return array(
				'ok'      => 0,
				'total'   => 0,
				'created' => 0,
				'updated' => 0,
				'skipped' => 0,
				'removed' => 0,
				'errors'  => 0,
				'error'   => $error,
			);
		}
		if ( $parsed['warnings'] ) {
			self::log( __( 'Some iCalendar data could not be read.', 'libreevents-calendar' ), 'warning' );
		}
		return self::import_parsed( $parsed['occurrences'], self::incomplete( $parsed ), $parsed['calendar_name'], $feed_id, $category, $settings, $sweep, $parsed['snapshot'] );
	}

	private static function parse_error( $error ) {
		return LibreEvents_Calendar_ICS_Parser::ERROR_LIMIT === $error
			? __( 'This calendar exceeds the processing limits. Try a shorter import window or split the calendar into smaller feeds. No events were changed.', 'libreevents-calendar' )
			: __( 'Expected a complete iCalendar file.', 'libreevents-calendar' );
	}

	private static function incomplete( array $parsed ) {
		return $parsed['truncated'] || ! empty( $parsed['warnings'] );
	}

	/**
	 * Shared import pipeline for parsed occurrences from any source type.
	 *
	 * @param array  $occurrences  Parsed event instances.
	 * @param bool   $truncated    True when the source flagged truncation.
	 * @param string $calendar_name Optional calendar name (category fallback).
	 * @param string $feed_id
	 * @param string $category
	 * @param array  $settings
	 * @param bool   $sweep
	 * @param string $snapshot Optional source revision for repeated reads.
	 * @return array Summary: ok, total, created, updated, skipped, removed, errors, error
	 */
	public static function import_parsed( array $occurrences, $truncated, $calendar_name, $feed_id, $category, array $settings, $sweep = true, $snapshot = '' ) {
		$summary = array(
			'ok'       => 1,
			'total'    => 0,
			'created'  => 0,
			'updated'  => 0,
			'skipped'  => 0,
			'removed'  => 0,
			'errors'   => 0,
			'error'    => '',
		);

		if ( ! post_type_exists( LibreEvents_Calendar_Post_Types::PTYPE ) ) {
			$summary['ok']    = 0;
			$summary['error'] = __( 'Event post type missing.', 'libreevents-calendar' );
			self::log( $summary['error'], 'error' );
			return $summary;
		}

		$utc = new DateTimeZone( 'UTC' );
		$now = new DateTimeImmutable( 'now', $utc );
		$window_start = $now->modify( '-' . max( 0, (int) $settings['backfill_days'] ) . ' days' );
		$window_end   = $now->modify( '+' . max( 1, (int) $settings['horizon_months'] ) . ' months' );

		$state = get_option( self::OPT_STATE, array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		$registry = isset( $state[ $feed_id ]['posts'] ) && is_array( $state[ $feed_id ]['posts'] )
			? $state[ $feed_id ]['posts']
			: array();

		// Category priority: per-source > calendar name > default setting.
		$category = '' !== trim( (string) $category )
			? trim( (string) $category )
			: ( $calendar_name ? $calendar_name : $settings['category_default'] );

		self::$series_cache = array();
		// A moved single event gets a new occurrence key. Resolve it within
		// this feed even if another plugin filters the post out of queries.
		foreach ( $registry as $key => $post_id ) {
			$separator = strrpos( $key, '@' );
			if ( false !== $separator ) {
				$uid = substr( $key, 0, $separator );
				self::$series_cache[ $uid ] = isset( self::$series_cache[ $uid ] ) ? 0 : (int) $post_id;
			}
		}
		$seen  = array();
		$total = 0;

		foreach ( $occurrences as $occ ) {
			$total++;
			$action = self::upsert( $occ, $feed_id, $category, $settings, $registry, $seen );
			if ( 'error' === $action ) {
				$summary['errors']++;
			} elseif ( 'removed' === $action ) {
				$summary['removed']++;
			} else {
				$summary[ $action ]++;
			}
		}
		$summary['total'] = $total;
		if ( $summary['errors'] ) {
			$summary['ok'] = 0;
			$summary['error'] = __( 'Some events could not be saved. No missing events were removed.', 'libreevents-calendar' );
			$sweep = false;
		}

		// Missing items are weaker evidence than explicit STATUS:CANCELLED.
		// Empty, partial, failed and manual runs never advance a withdrawal.
		$pending = array();
		$previous = $state[ $feed_id ]['missing'] ?? array();
		$hold = $truncated || ! $total;
		if ( $sweep && $hold && $registry ) {
			self::log( __( 'Empty or incomplete feed. Missing events kept.', 'libreevents-calendar' ), 'warning' );
		}
		$win_s = $window_start->getTimestamp();
		$win_e = $window_end->getTimestamp();
		$active_ids = array_flip( $seen );
		foreach ( $registry as $key => $post_id ) {
			if ( isset( $seen[ $key ] ) || isset( $active_ids[ $post_id ] ) ) {
				continue;
			}
			if ( ! $sweep || $hold ) {
				// Keep the registry intact across partial, empty and manual imports.
				$seen[ $key ] = $post_id;
				continue;
			}
			$key_ts = self::key_ts( $key );
			if ( null === $key_ts ) {
				continue;
			}
			// Outside the window we no longer manage the occurrence: drop
			// it from the registry without touching the post.
			if ( $key_ts < $win_s || $key_ts > $win_e ) {
				continue;
			}
			$seen[ $key ] = $post_id;
			if ( (int) get_post_meta( $post_id, LibreEvents_Storage::META . 'start_ts', true ) <= $now->getTimestamp() || get_post_meta( $post_id, LibreEvents_Storage::META . 'removed_status', true ) ) {
				continue;
			}
			if ( ! isset( $previous[ $key ] ) || ( '' !== $snapshot && $previous[ $key ] === $snapshot ) ) {
				$pending[ $key ] = $snapshot;
				continue;
			}
			if ( self::remove_post( $post_id, $settings['removal'] ) ) {
				if ( 'trash' === $settings['removal'] ) {
					unset( $seen[ $key ] );
				}
				$summary['removed']++;
			}
		}

		$state[ $feed_id ] = array(
			'posts' => $seen,
			'missing' => $pending,
			'last'  => array(
				't'       => time(),
				'ok'      => $summary['ok'],
				'error'   => $summary['error'],
				'total'   => $summary['total'],
				'created' => $summary['created'],
				'updated' => $summary['updated'],
				'skipped' => $summary['skipped'],
				'removed' => $summary['removed'],
				'errors'  => $summary['errors'],
			),
		);
		update_option( self::OPT_STATE, $state );

		if ( $summary['ok'] && ( $total || $registry ) ) {
			self::log(
				sprintf(
					/* translators: 1: source ID, 2: total, 3: created, 4: updated, 5: unchanged, 6: removed. */
					__( 'Source %1$s: %2$d events in feed - %3$d created, %4$d updated, %5$d unchanged, %6$d removed.', 'libreevents-calendar' ),
					$feed_id,
					$total,
					$summary['created'],
					$summary['updated'],
					$summary['skipped'],
					$summary['removed']
				),
				'info'
			);
		}

		return $summary;
	}

	/**
	 * Create, update or remove a single occurrence.

	 *
	 * @param array  $occ      Parser occurrence payload.
	 * @param string $feed_id
	 * @param string $category
	 * @param array  $settings
	 * @param array  $registry Key => post_id map for this feed (may be modified).
	 * @param array  $seen     Keys handled this run (written back).
	 * @return string created|updated|skipped|removed|error
	 */
	private static function upsert( array $occ, $feed_id, $category, array $settings, array &$registry, array &$seen ) {
		if ( $occ['cancelled'] ) {
			if ( isset( $registry[ $occ['key'] ] ) ) {
				$post_id = (int) $registry[ $occ['key'] ];
				if ( 'trash' !== $settings['removal'] ) {
					$seen[ $occ['key'] ] = $post_id;
				}
				if ( self::remove_post( $post_id, $settings['removal'] ) ) {
					unset( $registry[ $occ['key'] ] );
					self::log( __( 'Removed a cancelled event.', 'libreevents-calendar' ), 'info' );
					return 'removed';
				}
			}
			return 'skipped';
		}

		$existing = 0;
		if ( isset( $registry[ $occ['key'] ] ) ) {
			$post_id = (int) $registry[ $occ['key'] ];
			$post    = get_post( $post_id );
			if ( $post && LibreEvents_Calendar_Post_Types::PTYPE === $post->post_type ) {
				$existing = $post_id;
			} else {
				unset( $registry[ $occ['key'] ] );
			}
		}
		if ( ! $existing ) {
			$existing = self::find_by_key( $feed_id . '|' . $occ['key'] );
		}
		if ( ! $existing && ! empty( $occ['standalone'] ) ) {
			$existing = self::find_series_single( $occ['series'], $feed_id );
		}

		$hash = self::occurrence_hash( $occ, $category );
		if ( $existing ) {
			$seen[ $occ['key'] ] = $existing;
			$same = get_post_meta( $existing, LibreEvents_Storage::META . 'hash', true ) === $hash;
			$modes = LibreEvents_Calendar_Edits::modes( $existing );
			if ( empty( $modes['initialized'] ) && get_post_meta( $existing, LibreEvents_Storage::META . 'hash', true ) ) {
				$modes += self::legacy_edits( $existing, $occ, $category, $same );
				$modes['initialized'] = true;
				update_post_meta( $existing, LibreEvents_Calendar_Edits::META, $modes );
			}
			if ( $same && ! in_array( 'restore', $modes, true ) && ! get_post_meta( $existing, LibreEvents_Storage::META . 'removed_status', true ) ) {
				self::cache_cover( $existing, $occ['image'] ?? '', $settings['image_hosts'] );
				return 'skipped';
			}
			$previous = self::$writing;
			self::$writing = (int) $existing;
			try {
				$post_id = self::write_post( $existing, $occ, $feed_id, $category, $settings, $hash, $modes );
			} finally {
				self::$writing = $previous;
			}
			return $post_id ? 'updated' : 'error';
		}

		$post_id = self::write_post( 0, $occ, $feed_id, $category, $settings, $hash );
		if ( ! $post_id ) {
			return 'error';
		}
		$seen[ $occ['key'] ] = $post_id;
		return 'created';
	}

	/**
	 * Older releases saved one hash for the entire source event. Only compare
	 * against that exact revision. For a moved standalone event the previous
	 * source start survives in the key even when the feed has already changed.
	 * Recurrence keys can instead refer to the original slot of an exception.
	 */
	private static function legacy_edits( $id, array $occ, $category, $same ) {
		$local = array();
		if ( ! $same ) {
			$original = self::key_ts( get_post_meta( $id, LibreEvents_Storage::META . 'key', true ) );
			if ( ! empty( $occ['standalone'] ) && null !== $original && $original !== (int) get_post_meta( $id, LibreEvents_Storage::META . 'start_ts', true ) ) {
				$local['dates'] = 'local';
			}
			return $local;
		}
		$meta = self::event_meta( $occ );
		foreach ( LibreEvents_Calendar_Edits::DATES as $key ) {
			if ( (string) $meta[ $key ] !== get_post_meta( $id, $key, true ) ) {
				$local['dates'] = 'local';
				break;
			}
		}
		if ( $meta[LibreEvents_Storage::META . 'url'] !== get_post_meta( $id, LibreEvents_Storage::META . 'url', true ) ) {
			$local['url'] = 'local';
		}
		$post = get_post( $id );
		if ( wp_specialchars_decode( $post->post_title, ENT_QUOTES ) !== wp_specialchars_decode( self::event_title( $occ ), ENT_QUOTES ) ) {
			$local['post_title'] = 'local';
		}
		if ( $post->post_content !== self::prepare_content( $occ ) ) {
			$local['post_content'] = 'local';
		}
		$terms = array(
			LibreEvents_Storage::VENUE     => trim( $occ['location'] ),
			LibreEvents_Storage::ORGANIZER => self::organizer_name( $occ ),
			LibreEvents_Storage::CATEGORY => trim( (string) $category ),
		);
		foreach ( $terms as $taxonomy => $name ) {
			$current = get_the_terms( $id, $taxonomy );
			if ( is_wp_error( $current ) ) {
				continue;
			}
			$names = $current ? wp_list_pluck( $current, 'name' ) : array();
			if ( array_map( 'wp_specialchars_decode', $names ) !== ( '' === $name ? array() : array( wp_specialchars_decode( $name ) ) ) ) {
				$local[ $taxonomy ] = 'local';
			}
		}
		return $local;
	}

	private static function event_title( array $occ ) {
		$title = sanitize_text_field( $occ['summary'] );
		return '' !== $title ? $title : __( '(untitled)', 'libreevents-calendar' );
	}

	private static function organizer_name( array $occ ) {
		return ! $occ['organizer'] ? '' : ( '' !== $occ['organizer']['name'] ? $occ['organizer']['name'] : $occ['organizer']['email'] );
	}

	/**
	 * Insert or update an event post for an occurrence.
	 *
	 * @param int    $post_id  Existing post id, or 0 to create.
	 * @param array  $occ
	 * @param string $feed_id
	 * @param string $category
	 * @param array  $settings
	 * @param string $hash
	 * @param array  $modes Per-field local overrides and requested restores.
	 * @return int Post id, or 0 on failure.
	 */
	private static function write_post( $post_id, array $occ, $feed_id, $category, array $settings, $hash, array $modes = array() ) {
		$local = array_keys( $modes, 'local', true );
		$restore = array_keys( $modes, 'restore', true );
		$args = array(
			'post_type'    => LibreEvents_Calendar_Post_Types::PTYPE,
			'post_status'  => $settings['post_status'],
			'post_title'   => self::event_title( $occ ),
			'post_content' => self::prepare_content( $occ ),
		);
		if ( $post_id ) {
			$args['ID'] = $post_id;
			unset( $args['post_status'] );
			foreach ( array( 'post_title', 'post_content' ) as $field ) {
				if ( in_array( $field, $local, true ) ) {
					unset( $args[ $field ] );
				}
			}
			$previous = get_post_meta( $post_id, LibreEvents_Storage::META . 'removed_status', true );
			if ( $previous && 'draft' === get_post_status( $post_id ) ) {
				$args['post_status'] = $previous;
			}
		} else {
			$author = get_current_user_id();
			if ( ! $author ) {
				$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ids' ) );
				$author = ! empty( $admins ) ? (int) $admins[0] : 1;
			}
			$args['post_author'] = $author;
		}

		$post_id = $post_id ? self::update_event( $args ) : wp_insert_post( wp_slash( $args ), true );
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			self::log( __( 'Could not save an imported event.', 'libreevents-calendar' ), 'error' );
			return 0;
		}
		$post_id = (int) $post_id;
		delete_post_meta( $post_id, LibreEvents_Storage::META . 'removed_status' );
		if ( ! in_array( LibreEvents_Storage::VENUE, $local, true ) ) {
			update_post_meta( $post_id, LibreEvents_Storage::META . 'import_point', empty( $occ['geo'] ) ? '' : implode( ',', $occ['geo'] ) );
		}

		$meta = self::event_meta( $occ );
		if ( in_array( 'dates', $local, true ) ) {
			$meta = array_diff_key( $meta, array_flip( LibreEvents_Calendar_Edits::DATES ) );
		}
		if ( in_array( 'url', $local, true ) ) {
			unset( $meta[LibreEvents_Storage::META . 'url'] );
		}
		foreach ( $meta as $k => $v ) {
			update_post_meta( $post_id, $k, $v );
		}
		update_post_meta( $post_id, LibreEvents_Storage::META . 'key', $feed_id . '|' . $occ['key'] );
		update_post_meta( $post_id, LibreEvents_Storage::META . 'series', $occ['series'] );
		update_post_meta( $post_id, LibreEvents_Storage::META . 'feed', $feed_id );
		// Only an explicit restore replaces the whole category selection or
		// clears a local assignment when the corresponding source field is empty.
		$terms = array(
			LibreEvents_Storage::VENUE     => array( trim( $occ['location'] ), array(
				'address' => sanitize_text_field( $occ['location'] ),
				'lat'     => $occ['geo'] ? (string) $occ['geo'][0] : '',
				'lng'     => $occ['geo'] ? (string) $occ['geo'][1] : '',
			) ),
			LibreEvents_Storage::ORGANIZER => array( self::organizer_name( $occ ), array( 'email' => sanitize_email( $occ['organizer']['email'] ?? '' ) ) ),
			LibreEvents_Storage::CATEGORY => array( trim( (string) $category ), array() ),
		);
		foreach ( $terms as $taxonomy => list( $name, $details ) ) {
			$reset = in_array( $taxonomy, $restore, true );
			if ( in_array( $taxonomy, $local, true ) || ( '' === $name && ! $reset ) ) {
				continue;
			}
			$ids = array();
			if ( '' !== $name ) {
				$term = self::find_or_create_term( $taxonomy, $name, $details );
				if ( ! $term ) {
					return 0;
				}
				$ids[] = (int) $term->term_id;
			}
			if ( is_wp_error( wp_set_object_terms( $post_id, $ids, $taxonomy, LibreEvents_Storage::CATEGORY === $taxonomy && ! $reset ) ) ) {
				return 0;
			}
		}

		if ( empty( $modes['initialized'] ) || $restore ) {
			$next = array_diff_key( $modes, array_flip( $restore ) );
			$next['initialized'] = true;
			update_post_meta( $post_id, LibreEvents_Calendar_Edits::META, $next, $modes );
		}
		update_post_meta( $post_id, LibreEvents_Storage::META . 'hash', $hash );
		update_post_meta( $post_id, LibreEvents_Storage::META . 'time', time() );
		self::cache_cover( $post_id, $occ['image'] ?? '', $settings['image_hosts'] );

		return $post_id;
	}

	/**
	 * event meta for an occurrence.
	 *
	 * @param array $occ
	 * @return array
	 */
	private static function event_meta( array $occ ) {
		$meta = array();
		if ( $occ['all_day'] ) {
			$end_src = $occ['end']->getTimestamp() > $occ['start']->getTimestamp()
				? $occ['end']->modify( '-1 second' )
				: $occ['start'];
			$start_local = $occ['start']->format( 'Y-m-d' ) . ' 00:00:00';
			$end_local   = $end_src->format( 'Y-m-d' ) . ' 23:59:59';
			$site_tz = wp_timezone();
			$meta[LibreEvents_Storage::META . 'start_ts'] = ( new DateTimeImmutable( $start_local, $site_tz ) )->getTimestamp();
			$meta[LibreEvents_Storage::META . 'end_ts']   = ( new DateTimeImmutable( $end_local, $site_tz ) )->getTimestamp();
			$meta[LibreEvents_Storage::META . 'tz']       = '';
			$meta[LibreEvents_Storage::META . 'all_day']  = '1';
		} else {
			$meta[LibreEvents_Storage::META . 'start_ts']    = $occ['start']->getTimestamp();
			$meta[LibreEvents_Storage::META . 'end_ts']      = $occ['end']->getTimestamp();
			$meta[LibreEvents_Storage::META . 'start_local'] = $occ['start']->format( 'Y-m-d H:i:s' );
			$meta[LibreEvents_Storage::META . 'end_local']   = $occ['end']->format( 'Y-m-d H:i:s' );
			$meta[LibreEvents_Storage::META . 'tz']          = $occ['tzid'];
			$meta[LibreEvents_Storage::META . 'all_day']     = '0';
		}
		if ( $occ['all_day'] ) {
			$meta[LibreEvents_Storage::META . 'start_local'] = $start_local;
			$meta[LibreEvents_Storage::META . 'end_local']   = $end_local;
		}
		$meta[LibreEvents_Storage::META . 'created_by'] = sanitize_text_field( $occ['created_by'] ?? '' );
		$meta[LibreEvents_Storage::META . 'shared_by'] = sanitize_text_field( $occ['shared_by'] ?? '' );
		$meta[LibreEvents_Storage::META . 'image'] = esc_url_raw( $occ['image'] ?? '', array( 'https' ) );
		$meta[LibreEvents_Storage::META . 'url'] = esc_url_raw( $occ['url'], array( 'http', 'https' ) );
		return $meta;
	}

	/**
	 * @param array $occ
	 * @return string
	 */
	private static function prepare_content( array $occ ) {
		if ( $occ['description_html'] ) {
			$allow = array(
				'a'      => array( 'href' => true, 'title' => true, 'target' => true ),
				'br'     => array(),
				'em'     => array(),
				'strong' => array(),
				'b'      => array(),
				'i'      => array(),
				'p'      => array(),
				'ul'     => array(),
				'ol'     => array(),
				'li'     => array(),
				'code'   => array(),
				'pre'    => array(),
				'span'   => array(),
			);
			return wp_kses( $occ['description_html'], $allow );
		}
		$t = trim( $occ['description'] );
		if ( '' === $t ) {
			return '';
		}
		return nl2br( esc_html( $t ) );
	}

	/**
	 * @param array  $occ
	 * @param string $category
	 * @return string
	 */
	private static function occurrence_hash( array $occ, $category ) {
		return md5( implode( '|', array(
			$occ['summary'],
			self::prepare_content( $occ ),
			$occ['start']->format( 'Y-m-d H:i:s' ),
			$occ['end']->format( 'Y-m-d H:i:s' ),
			$occ['all_day'] ? 'allday' : $occ['tzid'],
			$occ['location'],
			$occ['url'],
			$occ['organizer'] ? $occ['organizer']['email'] . '~' . $occ['organizer']['name'] : '',
			(string) $category . ( empty( $occ['geo'] ) ? '' : '|geo:' . implode( ',', $occ['geo'] ) )
				. ( empty( $occ['image'] ) ? '' : '|' . $occ['image'] )
				. ( empty( $occ['created_by'] ) && empty( $occ['shared_by'] ) ? '' : wp_json_encode( array( $occ['created_by'] ?? '', $occ['shared_by'] ?? '' ) ) ),
		) ) );
	}

	// Only enrich an existing, unambiguous public post. Never widen the import or removal window.
	public static function backfill_covers( $history, $hosts ) {
		foreach ( $history as $occ ) {
			if ( $occ['cancelled'] || ! $occ['url'] || ! self::allowed_cover( $occ['image'] ?? '', $hosts ) ) {
				continue;
			}
			$ids = get_posts( array(
				'post_type' => LibreEvents_Calendar_Post_Types::PTYPE, 'post_status' => 'publish', 'has_password' => false,
				'fields' => 'ids', 'numberposts' => 2,
				'meta_query' => array(
					array( 'key' => LibreEvents_Storage::META . 'url', 'value' => array_unique( array( untrailingslashit( $occ['url'] ), trailingslashit( $occ['url'] ) ) ), 'compare' => 'IN' ),
					array( 'key' => LibreEvents_Storage::META . 'start_ts', 'value' => $occ['start']->getTimestamp() ),
				),
			) );
			if ( 1 !== count( $ids ) ) {
				continue;
			}
			self::cache_cover( $ids[0], $occ['image'], $hosts );
			foreach ( array( 'created_by', 'shared_by' ) as $key ) {
				if ( ! empty( $occ[ $key ] ) ) {
					add_post_meta( $ids[0], LibreEvents_Storage::META . $key, sanitize_text_field( $occ[ $key ] ), true );
				}
			}
		}
	}

	public static function allowed_cover( $url, $hosts ) {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['host'] ) || 'https' !== ( $parts['scheme'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['port'] ) ) {
			return false;
		}
		$host = strtolower( $parts['host'] );
		foreach ( array_filter( array_map( 'trim', explode( ',', strtolower( $hosts ) ) ) ) as $domain ) {
			if ( $host === $domain || substr( $host, -strlen( $domain ) - 1 ) === '.' . $domain ) {
				return true;
			}
		}
		return false;
	}

	private static function cache_cover( $id, $url, $hosts ) {
		static $remaining = 12;
		if ( ! $hosts || ! $url || ! self::allowed_cover( $url, $hosts ) || has_post_thumbnail( $id )
			|| 'publish' !== get_post_status( $id ) || '' !== get_post_field( 'post_password', $id, 'raw' ) ) {
			return;
		}
		$source = hash( 'sha256', $url );
		$previous = (int) get_post_meta( $id, LibreEvents_Storage::META . 'cover_id', true );
		if ( $previous && get_post_meta( $id, LibreEvents_Storage::META . 'cover_source', true ) === $source && wp_attachment_is_image( $previous ) ) {
			return;
		}
		if ( $remaining <= 0 ) {
			return;
		}
		$remaining--;
		// Follow only redirects to other explicitly approved image hosts.
		for ( $hop = 0; $hop < 4; $hop++ ) {
			$response = wp_safe_remote_get( $url, array( 'timeout' => 8, 'redirection' => 0, 'limit_response_size' => 5242881 ) );
			$status = wp_remote_retrieve_response_code( $response );
			if ( 200 === $status ) {
				break;
			}
			$url = wp_remote_retrieve_header( $response, 'location' );
			if ( $status < 300 || $status >= 400 || ! is_string( $url ) || ! self::allowed_cover( $url, $hosts ) ) {
				return;
			}
		}
		$bytes = wp_remote_retrieve_body( $response );
		if ( 200 !== $status || ! $bytes || strlen( $bytes ) > 5242880 ) {
			return;
		}
		$info = @getimagesizefromstring( $bytes );
		$extensions = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' );
		if ( ! $info || ! isset( $extensions[ $info['mime'] ] ) || $info[0] * $info[1] > 20000000 ) {
			return;
		}
		$digest = hash( 'sha256', $bytes );
		if ( $previous && wp_attachment_is_image( $previous ) && get_post_meta( $id, LibreEvents_Storage::META . 'cover_digest', true ) === $digest ) {
			update_post_meta( $id, LibreEvents_Storage::META . 'cover_source', $source );
			return;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$name = 'event-' . $id . '.' . $extensions[ $info['mime'] ];
		$tmp = wp_tempnam( $name );
		if ( ! $tmp ) {
			return;
		}
		try {
			if ( file_put_contents( $tmp, $bytes ) !== strlen( $bytes ) ) {
				return;
			}
			$attachment = media_handle_sideload( array( 'name' => $name, 'tmp_name' => $tmp ), $id );
			if ( ! is_wp_error( $attachment ) ) {
				update_post_meta( $id, LibreEvents_Storage::META . 'cover_id', $attachment );
				update_post_meta( $id, LibreEvents_Storage::META . 'cover_digest', $digest );
				update_post_meta( $id, LibreEvents_Storage::META . 'cover_source', $source );
			}
		} finally {
			if ( file_exists( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}
	}

	/**
	 * Find a previously imported post by its unique import key.
	 *
	 * @param string $full_key
	 * @return int
	 */
	private static function find_by_key( $full_key ) {
		$posts = get_posts( array(
			'post_type'              => LibreEvents_Calendar_Post_Types::PTYPE,
			'post_status'            => 'any',
			'numberposts'            => 1,
			'fields'                 => 'ids',
			'meta_key'               => LibreEvents_Storage::META . 'key',
			'meta_value'             => $full_key,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'no_found_rows'          => true,
			'suppress_filters'       => false,
		) );
		return ! empty( $posts ) ? (int) $posts[0] : 0;
	}

	/**
	 * Series-level fallback: when exactly one post exists for a UID, the
	 * occurrence belongs to it (handles moved single events in this feed). Multiple posts mean a recurring series - no adoption.
	 *
	 * @param string $series
	 * @return int
	 */
	private static function find_series_single( $series, $feed_id ) {
		if ( array_key_exists( $series, self::$series_cache ) ) {
			$candidate = self::$series_cache[ $series ];
			return $candidate && LibreEvents_Calendar_Post_Types::PTYPE === get_post_type( $candidate ) && get_post_meta( $candidate, LibreEvents_Storage::META . 'feed', true ) === $feed_id
				? $candidate : 0;
		}
		$posts = get_posts( array(
			'post_type'              => LibreEvents_Calendar_Post_Types::PTYPE,
			'post_status'            => 'any',
			'numberposts'            => 2,
			'fields'                 => 'ids',
			'meta_key'               => LibreEvents_Storage::META . 'series',
			'meta_value'             => $series,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'no_found_rows'          => true,
			'suppress_filters'       => false,
		) );
		$found = ( 1 === count( $posts ) ) ? (int) $posts[0] : 0;
		if ( $found && get_post_meta( $found, LibreEvents_Storage::META . 'feed', true ) !== $feed_id ) {
			$found = 0;
		}
		self::$series_cache[ $series ] = $found;
		return $found;
	}

	/**
	 * Find a taxonomy term by exact name or create it (with term meta).
	 *
	 * Public so the admin migrator can reuse it.
	 *
	 * @param string $taxonomy
	 * @param string $name
	 * @param array  $meta  Written only on creation (address/email/lat/lng).
	 * @return WP_Term|null
	 */
	public static function find_or_create_term( $taxonomy, $name, array $meta = array() ) {
		$term = get_term_by( 'name', $name, $taxonomy );
		if ( $term && ! is_wp_error( $term ) ) {
			return $term;
		}
		$created = wp_insert_term( $name, $taxonomy );
		if ( is_wp_error( $created ) ) {
			self::log( __( 'Could not create an imported event term.', 'libreevents-calendar' ), 'error' );
			return null;
		}
		$term = get_term( (int) $created['term_id'] );
		foreach ( $meta as $key => $value ) {
			if ( '' !== (string) $value ) {
				update_term_meta( (int) $created['term_id'], LibreEvents_Storage::TERM_META . $taxonomy . '_' . $key, $value );
			}
		}
		return $term && ! is_wp_error( $term ) ? $term : null;
	}

	/**
	 * wp_update_post runs *all* columns through the current user's filters.
	 * Anonymous cron would strip an editor's existing rich HTML, even on a
	 * status-only change. Preserve only omitted columns of this exact post.
	 */
	private static function update_event( array $args, $trash = false ) {
		$id = (int) $args['ID'];
		$post = get_post( $id );
		$preserve = static function ( $data, $input ) use ( $id, $args, $post ) {
			if ( (int) ( $input['ID'] ?? 0 ) === $id ) {
				foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) {
					if ( ! isset( $args[ $field ] ) ) {
						$data[ $field ] = wp_slash( $post->$field );
					}
				}
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $preserve, PHP_INT_MAX, 2 );
		try {
			return $trash ? wp_trash_post( $id ) : wp_update_post( wp_slash( $args ), true );
		} finally {
			remove_filter( 'wp_insert_post_data', $preserve, PHP_INT_MAX );
		}
	}

	/**
	 * Draft or trash a post that left the feed.
	 *
	 * @param int    $post_id
	 * @param string $mode leave|draft|trash
	 * @return bool True when the post was removed.
	 */
	private static function remove_post( $post_id, $mode ) {
		$post = get_post( $post_id );
		if ( ! $post || LibreEvents_Calendar_Post_Types::PTYPE !== $post->post_type || 'trash' === $post->post_status ) {
			return false;
		}
		if ( 'draft' === $mode && 'draft' !== $post->post_status ) {
			$result = self::update_event( array( 'ID' => $post_id, 'post_status' => 'draft' ) );
			if ( ! is_wp_error( $result ) && $result ) {
				update_post_meta( $post_id, LibreEvents_Storage::META . 'removed_status', $post->post_status );
				return true;
			}
		}
		if ( 'trash' === $mode ) {
			return (bool) self::update_event( array( 'ID' => $post_id ), true );
		}
		return false;
	}

	/**
	 * Store per-feed state after a run.
	 *
	 * @param string $feed_id
	 * @param array  $posts
	 * @param array  $last
	 * @param bool   $failure
	 */
	private static function save_feed_state( $feed_id, array $posts, array $last, $failure = false ) {
		$state = get_option( self::OPT_STATE, array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		if ( $failure && isset( $state[ $feed_id ]['posts'] ) ) {
			// Keep the existing registry so events are not swept on a
			// transient fetch failure; only refresh the run stamp.
			$posts = $state[ $feed_id ]['posts'];
		}
		$last['t'] = time();
		$state[ $feed_id ] = array( 'posts' => $posts, 'last' => $last );
		update_option( self::OPT_STATE, $state );
	}

	/**
	 * Fetch the same bounded, validated response for previews and imports.
	 *
	 * @param string $url
	 * @return array|WP_Error
	 */
	public static function fetch( $url ) {
		$url = preg_replace( '#^webcal://#i', 'https://', trim( $url ) );
		$response = wp_safe_remote_get( $url, array(
			'timeout'             => 30,
			'redirection'         => 3,
			'user-agent'          => 'LibreEventsCalendar/' . LIBREEVENTS_CALENDAR_VERSION . ' (+WordPress)',
			// Read one extra byte to detect silent truncation by the HTTP transport.
			'limit_response_size' => self::MAX_FEED_BYTES + 1,
		) );
		if ( is_wp_error( $response ) ) {
			// Transport messages can contain a private subscription URL.
			return new WP_Error( 'libreevents_calendar_fetch_failed', __( 'Could not fetch the feed. Check that the URL is accessible from this site.', 'libreevents-calendar' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error(
				'libreevents_calendar_http_status',
				/* translators: %d: HTTP response code. */
				sprintf( __( 'The feed returned HTTP %d.', 'libreevents-calendar' ), $code )
			);
		}
		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > self::MAX_FEED_BYTES ) {
			return new WP_Error( 'libreevents_calendar_too_large', __( 'The feed exceeds the 5 MiB download limit.', 'libreevents-calendar' ) );
		}
		if ( '' === trim( $body ) ) {
			return new WP_Error( 'libreevents_calendar_empty', __( 'The feed returned an empty response.', 'libreevents-calendar' ) );
		}
		return $response;
	}

	/**
	 * Extract the timestamp from an occurrence key ("UID@ts").
	 *
	 * @param string $key
	 * @return int|null
	 */
	private static function key_ts( $key ) {
		$pos = strrpos( $key, '@' );
		if ( false === $pos ) {
			return null;
		}
		$ts = substr( $key, $pos + 1 );
		return is_numeric( $ts ) ? (int) $ts : null;
	}

	/**
	 * Append an entry to the rolling log.
	 *
	 * @param string $msg
	 * @param string $level info|warning|error
	 */
	public static function log( $msg, $level = 'info' ) {
		$log = get_option( self::OPT_LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log[] = array( 't' => time(), 'level' => $level, 'msg' => $msg );
		$log = array_slice( $log, -60 );
		update_option( self::OPT_LOG, $log );
	}
}
