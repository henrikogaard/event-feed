<?php
/**
 * WordPress importer layer: turns parsed ICS occurrences into The Events
 * Calendar events, keeps a per-feed registry for deduplication, and
 * applies the configured removal behavior to events that disappear from
 * a feed.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LibreEvents_Sync_Importer {

	const OPT_STATE = 'libreevents_sync_state';
	const OPT_LOG   = 'libreevents_sync_log';
	const MAX_FEED_BYTES = 5242880;

	/** @var array<string, int> Recent series lookups within the current run. */
	private static $series_cache = array();

	// Never echo parser diagnostics that could include private event details.
	public static function parse_error( $error ) {
		return LibreEvents_Sync_Parser::ERROR_LIMIT === $error
			? __( 'This calendar exceeds the processing limits. Try a shorter import window or split the calendar into smaller feeds. No events were changed.', 'libreevents-ics-sync' )
			: __( 'Expected a complete iCalendar file.', 'libreevents-ics-sync' );
	}

	/**
	 * Import all configured feeds. Returns a per-feed report.
	 *
	 * @return array[] Each entry: { label, category, summary }
	 */
	public static function run_feeds() {
		$settings = LibreEvents_Sync_Plugin::get_settings();
		$reports  = array();
		foreach ( LibreEvents_Sync_Plugin::get_feeds() as $feed ) {
			$report = array(
				'label'    => LibreEvents_Sync_Plugin::feed_label( $feed ),
				'category' => $feed['category'],
				'summary'  => array(),
			);
			$resp = post_type_exists( 'tribe_events' )
				? self::fetch( $feed['url'] )
				: new WP_Error( 'libreevents_sync_dependency', __( 'The Events Calendar plugin is not active.', 'libreevents-ics-sync' ) );
			if ( is_wp_error( $resp ) ) {
				$report['summary'] = array( 'ok' => 0, 'error' => $resp->get_error_message() );
				self::record_failure( $feed['id'], $report['summary'] );
			} else {
				$report['summary'] = self::import_content( wp_remote_retrieve_body( $resp ), $feed['id'], $feed['category'], $settings );
			}
			$reports[] = $report;
		}
		return $reports;
	}

	/**
	 * Import one ICS payload under a given feed identity.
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

		if ( ! post_type_exists( 'tribe_events' ) ) {
			$summary['ok']    = 0;
			$summary['error'] = __( 'The Events Calendar plugin is not active.', 'libreevents-ics-sync' );
			self::record_failure( $feed_id, $summary );
			return $summary;
		}

		$utc = new DateTimeZone( 'UTC' );
		$now = new DateTimeImmutable( 'now', $utc );
		$window_start = $now->modify( '-' . max( 0, (int) $settings['backfill_days'] ) . ' days' );
		$window_end   = $now->modify( '+' . max( 1, (int) $settings['horizon_months'] ) . ' months' );

		$parsed = LibreEvents_Sync_Parser::parse( $ics, array(
			'default_tz'   => wp_timezone(),
			'window_start' => $window_start,
			'window_end'   => $window_end,
		) );
		if ( null !== $parsed['error'] ) {
			$summary['ok']    = 0;
			$summary['error'] = self::parse_error( $parsed['error'] );
			self::record_failure( $feed_id, $summary );
			return $summary;
		}
		// Parser diagnostics can include private feed data. Keep them out of the log.
		if ( $parsed['truncated'] || $parsed['warnings'] || preg_match( '/^X-EFC-PARTIAL:TRUE\s*$/mi', $ics ) ) {
			$sweep = false;
			self::log( __( 'The calendar is incomplete or has parsing warnings. Missing events were kept.', 'libreevents-ics-sync' ), 'warning' );
		}

		$state = get_option( self::OPT_STATE, array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		$registry = isset( $state[ $feed_id ]['posts'] ) && is_array( $state[ $feed_id ]['posts'] )
			? $state[ $feed_id ]['posts']
			: array();

		// Category priority: per-feed > calendar name > default setting.
		$category = '' !== trim( (string) $category )
			? trim( (string) $category )
			: ( $parsed['calendar_name'] ? $parsed['calendar_name'] : $settings['category_default'] );

		self::$series_cache = array();
		// A moved single event gets a new occurrence key. Use the saved feed
		// registry first, even before TEC has indexed the original post.
		foreach ( $registry as $key => $post_id ) {
			$separator = strrpos( $key, '@' );
			if ( false !== $separator ) {
				$uid = substr( $key, 0, $separator );
				self::$series_cache[ $uid ] = isset( self::$series_cache[ $uid ] ) ? 0 : (int) $post_id;
			}
		}
		$seen   = array();
		$total  = 0;

		foreach ( $parsed['occurrences'] as $occ ) {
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
			$summary['error'] = __( 'Some events could not be saved. No missing events were removed.', 'libreevents-ics-sync' );
			$sweep = false;
		}

		// Sweep: registry keys inside the emission window that were not
		// seen in this run correspond to events that left the feed.
		$win_s = $window_start->getTimestamp();
		$win_e = $window_end->getTimestamp();
		$active_ids = array_flip( $seen );
		foreach ( $registry as $key => $post_id ) {
			if ( isset( $seen[ $key ] ) || isset( $active_ids[ $post_id ] ) ) {
				continue;
			}
			if ( ! $sweep ) {
				// Preserve the registry for manual uploads and incomplete runs.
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
			if ( ! self::matches_event( $post_id, $feed_id, $key ) ) {
				continue;
			}
			// TEC listings can exclude drafts. Keep a direct reference so a
			// returning occurrence restores the same post, even on the next sync.
			if ( get_post_meta( $post_id, '_libreevents_sync_removed_status', true ) ) {
				$seen[ $key ] = $post_id;
				continue;
			}
			if ( self::remove_post( $post_id, $settings['removal'] ) ) {
				$summary['removed']++;
			}
			if ( 'trash' !== $settings['removal'] && 'tribe_events' === get_post_type( $post_id ) ) {
				$seen[ $key ] = $post_id;
			}
		}

		$state[ $feed_id ] = array(
			'posts' => $seen,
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

		if ( $summary['ok'] && $total > 0 ) {
			self::log(
				sprintf(
					/* translators: 1: feed ID, 2: total, 3: new, 4: updated, 5: unchanged, 6: removed. */
					__( 'Feed %1$s: %2$d events in feed - %3$d created, %4$d updated, %5$d unchanged, %6$d removed.', 'libreevents-ics-sync' ),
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
		$existing = (int) ( $registry[ $occ['key'] ] ?? 0 );
		if ( $existing && ! self::matches_event( $existing, $feed_id, $occ['key'] ) ) {
			unset( $registry[ $occ['key'] ] );
			$existing = 0;
		}

		if ( $occ['cancelled'] ) {
			if ( $existing ) {
				if ( 'trash' !== $settings['removal'] ) {
					$seen[ $occ['key'] ] = $existing;
				}
				if ( self::remove_post( $existing, $settings['removal'] ) ) {
					unset( $registry[ $occ['key'] ] );
					self::log( __( 'Removed a cancelled event.', 'libreevents-ics-sync' ), 'info' );
					return 'removed';
				}
			}
			return 'skipped';
		}

		if ( ! $existing && ! empty( $occ['standalone'] ) ) {
			$candidate = self::$series_cache[ $occ['series'] ] ?? 0;
			if ( $candidate && self::matches_event( $candidate, $feed_id )
				&& get_post_meta( $candidate, '_libreevents_sync_series', true ) === (string) $occ['series'] ) {
				$existing = $candidate;
			}
		}
		if ( ! $existing ) {
			$existing = self::find_event( $feed_id, 'key', $occ['key'] );
		}
		if ( ! $existing && ! empty( $occ['standalone'] ) && ! isset( self::$series_cache[ $occ['series'] ] ) ) {
			$existing = self::find_event( $feed_id, 'series', $occ['series'] );
		}

		$hash = self::occurrence_hash( $occ, $category );
		if ( $existing ) {
			$seen[ $occ['key'] ] = $existing;
			if ( get_post_meta( $existing, '_libreevents_sync_hash', true ) === $hash && ! get_post_meta( $existing, '_libreevents_sync_removed_status', true ) ) {
				return 'skipped';
			}
			$post_id = self::write_post( $existing, $occ, $feed_id, $category, $settings, $hash );
			if ( ! $post_id ) {
				return 'error';
			}
			return 'updated';
		}

		$post_id = self::write_post( 0, $occ, $feed_id, $category, $settings, $hash );
		if ( ! $post_id ) {
			return 'error';
		}
		$seen[ $occ['key'] ] = $post_id;
		return 'created';
	}

	/**
	 * Insert or update a tribe_events post for an occurrence.
	 *
	 * @param int    $post_id  Existing post id, or 0 to create.
	 * @param array  $occ
	 * @param string $feed_id
	 * @param string $category
	 * @param array  $settings
	 * @param string $hash
	 * @return int Post id, or 0 on failure.
	 */
	private static function write_post( $post_id, array $occ, $feed_id, $category, array $settings, $hash ) {
		$title = sanitize_text_field( $occ['summary'] );
		$args = array(
			'post_type'    => 'tribe_events',
			'post_status'  => $settings['post_status'],
			'post_title'   => '' !== $title ? $title : __( '(untitled)', 'libreevents-ics-sync' ),
			'post_content' => self::prepare_content( $occ ),
		);
		if ( $post_id ) {
			$args['ID'] = $post_id;
			unset( $args['post_status'] );
			$previous = get_post_meta( $post_id, '_libreevents_sync_removed_status', true );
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

		$post_id = $post_id ? wp_update_post( wp_slash( $args ), true ) : wp_insert_post( wp_slash( $args ), true );
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			self::log( __( 'Could not save an event.', 'libreevents-ics-sync' ), 'error' );
			return 0;
		}
		$post_id = (int) $post_id;
		delete_post_meta( $post_id, '_libreevents_sync_removed_status' );

		foreach ( self::event_meta( $occ ) as $k => $v ) {
			update_post_meta( $post_id, $k, $v );
		}
		update_post_meta( $post_id, '_libreevents_sync_key', wp_slash( $feed_id . '|' . $occ['key'] ) );
		update_post_meta( $post_id, '_libreevents_sync_series', wp_slash( (string) $occ['series'] ) );
		update_post_meta( $post_id, '_libreevents_sync_feed', $feed_id );
		update_post_meta( $post_id, '_libreevents_sync_hash', $hash );
		update_post_meta( $post_id, '_libreevents_sync_time', time() );

		$location = sanitize_text_field( $occ['location'] );
		if ( '' !== $location ) {
			$meta = array( '_VenueAddress' => $location );
			if ( $occ['geo'] ) {
				$meta['_VenueGeoLat'] = (string) $occ['geo'][0];
				$meta['_VenueGeoLng'] = (string) $occ['geo'][1];
			}
			$venue_id = self::find_or_create_named( 'tribe_venue', $location, $meta );
			if ( $venue_id ) {
				update_post_meta( $post_id, '_EventVenueID', $venue_id );
			}
		}
		if ( $occ['organizer'] ) {
			$email = sanitize_email( $occ['organizer']['email'] );
			$name  = sanitize_text_field( $occ['organizer']['name'] );
			$org_id = self::find_or_create_named( 'tribe_organizer', '' !== $name ? $name : $email, array( '_OrganizerEmail' => $email ) );
			if ( $org_id ) {
				update_post_meta( $post_id, '_EventOrganizerID', $org_id );
			}
		}
		$category = sanitize_text_field( $category );
		if ( '' !== $category ) {
			self::assign_category( $post_id, $category );
		}

		return $post_id;
	}

	/**
	 * The Events Calendar post meta for an occurrence.
	 *
	 * @param array $occ
	 * @return array
	 */
	private static function event_meta( array $occ ) {
		$utc   = new DateTimeZone( 'UTC' );
		$start = $occ['start'];
		$end   = $occ['end'];
		if ( $occ['all_day'] ) {
			// ICS dates have no timezone and an exclusive end. TEC stores inclusive
			// site-local dates alongside the corresponding UTC instants.
			$zone  = wp_timezone();
			$start = new DateTimeImmutable( $start->format( 'Y-m-d' ), $zone );
			$end   = new DateTimeImmutable( $end->format( 'Y-m-d' ), $zone );
			$end   = $end > $start ? $end->modify( '-1 second' ) : $start->setTime( 23, 59, 59 );
		} else {
			$end = $end->setTimezone( $start->getTimezone() );
		}
		return array(
			'_EventStartDate'    => $start->format( 'Y-m-d H:i:s' ),
			'_EventEndDate'      => $end->format( 'Y-m-d H:i:s' ),
			'_EventStartDateUTC' => $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			'_EventEndDateUTC'   => $end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ),
			'_EventDuration'     => $end->getTimestamp() - $start->getTimestamp(),
			'_EventTimezone'     => $start->getTimezone()->getName(),
			'_EventTimezoneAbbr' => $start->format( 'T' ),
			'_EventAllDay'       => $occ['all_day'] ? 'yes' : '',
			'_EventURL'          => esc_url_raw( $occ['url'], array( 'http', 'https' ) ),
		);
	}

	/**
	 * @param array $occ
	 * @return string
	 */
	private static function prepare_content( array $occ ) {
		if ( $occ['description_html'] ) {
			$allow = array(
				'a'       => array( 'href' => true, 'title' => true, 'target' => true ),
				'br'      => array(),
				'em'      => array(),
				'strong'  => array(),
				'b'       => array(),
				'i'       => array(),
				'p'       => array(),
				'ul'      => array(),
				'ol'      => array(),
				'li'      => array(),
				'code'    => array(),
				'pre'     => array(),
				'span'    => array(),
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
		$utc = new DateTimeZone( 'UTC' );
		return md5( implode( '|', array(
			$occ['summary'],
			self::prepare_content( $occ ),
			$occ['start']->setTimezone( $utc )->format( 'Ymd\THis' ),
			$occ['end']->setTimezone( $utc )->format( 'Ymd\THis' ),
			$occ['all_day'] ? 'allday' : $occ['tzid'],
			$occ['location'],
			$occ['url'],
			$occ['organizer'] ? $occ['organizer']['email'] . '~' . $occ['organizer']['name'] : '',
			(string) $category,
		) ) );
	}

	// Adopt matching Event Feed Importer metadata on demand. The new key is
	// authoritative, even after a restoration has cleared removed_status.
	private static function matches_event( $post_id, $feed_id, $key = null ) {
		if ( 'tribe_events' !== get_post_type( $post_id ) ) {
			return false;
		}
		$legacy = ! metadata_exists( 'post', $post_id, '_libreevents_sync_key' );
		$prefix = $legacy ? '_efi_' : '_libreevents_sync_';
		$stored = get_post_meta( $post_id, $prefix . 'key', true );
		if ( get_post_meta( $post_id, $prefix . 'feed', true ) !== $feed_id
			|| ! is_string( $stored ) || 0 !== strpos( $stored, $feed_id . '|' )
			|| ( null !== $key && $stored !== $feed_id . '|' . $key ) ) {
			return false;
		}
		if ( $legacy ) {
			foreach ( array( 'feed', 'series', 'time', 'hash', 'removed_status', 'key' ) as $name ) {
				if ( metadata_exists( 'post', $post_id, '_efi_' . $name ) ) {
					$value = get_post_meta( $post_id, '_efi_' . $name, true );
					update_post_meta( $post_id, '_libreevents_sync_' . $name, wp_slash( $value ) );
				}
			}
		}
		return true;
	}

	// Rebuild a missing registry entry from either generation of metadata.
	// A moved single event must have exactly one candidate in this feed.
	private static function find_event( $feed_id, $field, $value ) {
		$match = 'key' === $field ? $feed_id . '|' . $value : (string) $value;
		$query = array( 'relation' => 'OR' );
		foreach ( array( '_libreevents_sync_', '_efi_' ) as $prefix ) {
			$group = array( array( 'key' => $prefix . $field, 'value' => $match ) );
			if ( 'series' === $field ) {
				$group[] = array( 'key' => $prefix . 'feed', 'value' => $feed_id );
			}
			if ( '_efi_' === $prefix ) {
				$group[] = array( 'key' => '_libreevents_sync_key', 'compare' => 'NOT EXISTS' );
			}
			$query[] = $group;
		}
		$posts = get_posts( array(
			'post_type'              => 'tribe_events',
			'post_status'            => 'any',
			'numberposts'            => 2,
			'fields'                 => 'ids',
			'meta_query'             => $query,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'no_found_rows'          => true,
			'suppress_filters'       => false,
		) );
		if ( 1 !== count( $posts ) || ! self::matches_event( $posts[0], $feed_id, 'key' === $field ? $value : null ) ) {
			return 0;
		}
		return get_post_meta( $posts[0], '_libreevents_sync_' . $field, true ) === $match ? (int) $posts[0] : 0;
	}

	/**
	 * Find a venue/organizer by exact title or create it.
	 *
	 * @param string $post_type tribe_venue|tribe_organizer
	 * @param string $title
	 * @param array  $meta     Written only on creation.
	 * @return int
	 */
	private static function find_or_create_named( $post_type, $title, array $meta = array() ) {
		if ( '' === $title ) {
			return 0;
		}
		$found = get_posts( array(
			'post_type'              => $post_type,
			'post_status'            => 'any',
			'title'                  => $title,
			'numberposts'            => 1,
			'fields'                 => 'ids',
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'no_found_rows'          => true,
			'suppress_filters'       => false,
		) );
		if ( ! empty( $found ) ) {
			return (int) $found[0];
		}
		$post_id = wp_insert_post( wp_slash( array(
			'post_type'   => $post_type,
			'post_status' => 'publish',
			'post_title'  => $title,
		) ), true );
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			self::log( __( 'Could not create a venue or organizer.', 'libreevents-ics-sync' ), 'error' );
			return 0;
		}
		foreach ( $meta as $k => $v ) {
			update_post_meta( $post_id, $k, $v );
		}
		return (int) $post_id;
	}

	/**
	 * Assign (and create if needed) an event category.
	 *
	 * @param int    $post_id
	 * @param string $name
	 */
	private static function assign_category( $post_id, $name ) {
		$term = get_term_by( 'name', $name, 'tribe_events_cat' );
		if ( ! $term ) {
			$created = wp_insert_term( $name, 'tribe_events_cat' );
			if ( is_wp_error( $created ) ) {
				self::log( __( 'Could not create an event category.', 'libreevents-ics-sync' ), 'error' );
				return;
			}
			$term = get_term( (int) $created['term_id'] );
		}
		if ( $term && ! is_wp_error( $term ) ) {
			wp_set_object_terms( $post_id, array( (int) $term->term_id ), 'tribe_events_cat', true );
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
		if ( ! $post || 'tribe_events' !== $post->post_type || 'trash' === $post->post_status ) {
			return false;
		}
		if ( 'draft' === $mode && 'draft' !== $post->post_status ) {
			$result = wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ), true );
			if ( ! is_wp_error( $result ) && $result ) {
				update_post_meta( $post_id, '_libreevents_sync_removed_status', $post->post_status );
				return true;
			}
		}
		if ( 'trash' === $mode ) {
			return (bool) wp_trash_post( $post_id );
		}
		return false;
	}

	/**
	 * Record a failed attempt without discarding any existing event mapping.
	 *
	 * @param string $feed_id
	 * @param array  $summary
	 */
	private static function record_failure( $feed_id, array $summary ) {
		$state = get_option( self::OPT_STATE, array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		$state[ $feed_id ]['last'] = array( 't' => time() ) + $summary;
		update_option( self::OPT_STATE, $state );
		self::log(
			sprintf(
				/* translators: 1: feed ID, 2: error message. */
				__( 'Feed %1$s failed. %2$s', 'libreevents-ics-sync' ),
				$feed_id,
				$summary['error']
			),
			'error'
		);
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
			'user-agent'          => 'LibreEventsICSSync/' . LIBREEVENTS_SYNC_VERSION . ' (+WordPress)',
			// Read one extra byte to detect silent truncation by the HTTP transport.
			'limit_response_size' => self::MAX_FEED_BYTES + 1,
		) );
		if ( is_wp_error( $response ) ) {
			// Transport messages can contain a private subscription URL.
			return new WP_Error( 'libreevents_sync_fetch_failed', __( 'Could not fetch the feed. Check that the URL is accessible from this site.', 'libreevents-ics-sync' ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error(
				'libreevents_sync_http_status',
				/* translators: %d: HTTP response code. */
				sprintf( __( 'The feed returned HTTP %d.', 'libreevents-ics-sync' ), $code )
			);
		}
		$body = wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > self::MAX_FEED_BYTES ) {
			return new WP_Error( 'libreevents_sync_too_large', __( 'The feed exceeds the 5 MiB download limit.', 'libreevents-ics-sync' ) );
		}
		if ( '' === trim( $body ) ) {
			return new WP_Error( 'libreevents_sync_empty', __( 'The feed returned an empty response.', 'libreevents-ics-sync' ) );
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
