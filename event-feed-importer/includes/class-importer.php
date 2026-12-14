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

final class EFI_Importer {

	const OPT_STATE = 'efi_state';
	const OPT_LOG   = 'efi_log';

	/** @var array<string, int> Recent series lookups within the current run. */
	private static $series_cache = array();

	/**
	 * Import all configured feeds. Returns a per-feed report.
	 *
	 * @return array[] Each entry: { url, category, summary }
	 */
	public static function run_feeds() {
		$settings = EFI_Plugin::get_settings();
		$reports  = array();
		foreach ( EFI_Plugin::get_feeds() as $feed ) {
			$report = array(
				'url'      => $feed['url'],
				'category' => $feed['category'],
				'summary'  => array(),
			);
			$resp = self::fetch( $feed['url'] );
			if ( is_wp_error( $resp ) ) {
				self::log( 'Feed failed (' . $feed['id'] . '): ' . $resp->get_error_message(), 'error' );
				$report['summary'] = array( 'ok' => 0, 'error' => $resp->get_error_message() );
				self::save_feed_state( $feed['id'], array(), $report['summary'], true );
				$reports[] = $report;
				continue;
			}
			$code = (int) wp_remote_retrieve_response_code( $resp );
			$body = (string) wp_remote_retrieve_body( $resp );
			if ( 200 !== $code ) {
				$msg = 'HTTP ' . $code . ' fetching feed.';
				self::log( 'Feed failed (' . $feed['id'] . '): ' . $msg, 'error' );
				$report['summary'] = array( 'ok' => 0, 'error' => $msg );
				self::save_feed_state( $feed['id'], array(), $report['summary'], true );
				$reports[] = $report;
				continue;
			}
			if ( '' === trim( $body ) ) {
				self::log( 'Feed returned an empty body (' . $feed['id'] . ').', 'error' );
				$report['summary'] = array( 'ok' => 0, 'error' => 'Empty response body.' );
				self::save_feed_state( $feed['id'], array(), $report['summary'], true );
				$reports[] = $report;
				continue;
			}
			$report['summary'] = self::import_content( $body, $feed['id'], $feed['category'], $settings );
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
			$summary['ok']     = 0;
			$summary['error']  = 'The Events Calendar plugin is not active.';
			self::log( $summary['error'], 'error' );
			return $summary;
		}

		$utc = new DateTimeZone( 'UTC' );
		$now = new DateTimeImmutable( 'now', $utc );
		$window_start = $now->modify( '-' . max( 0, (int) $settings['backfill_days'] ) . ' days' );
		$window_end   = $now->modify( '+' . max( 1, (int) $settings['horizon_months'] ) . ' months' );

		$parsed = EFI_ICS_Parser::parse( $ics, array(
			'default_tz'   => wp_timezone(),
			'window_start' => $window_start,
			'window_end'   => $window_end,
		) );
		if ( null !== $parsed['error'] ) {
			$summary['ok']    = 0;
			$summary['error'] = $parsed['error'];
			self::log( 'Parse error: ' . $parsed['error'], 'error' );
			return $summary;
		}
		foreach ( $parsed['warnings'] as $w ) {
			self::log( $w, 'warning' );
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
			$summary['error'] = 'Some events could not be saved. No missing events were removed.';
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
				// Manual upload: keep managing everything we ever imported.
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
			if ( $parsed['truncated'] ) {
				// Expansion hit the occurrence cap; assume nothing left the feed.
				$seen[ $key ] = $post_id;
				continue;
			}
			if ( self::remove_post( $post_id, $settings['removal'] ) ) {
				$summary['removed']++;
			}
		}

		unset( $state[ $feed_id ] );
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
					'Feed %1$s: %2$d events in feed - %3$d created, %4$d updated, %5$d unchanged, %6$d removed.',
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
		$full_key = $feed_id . '|' . $occ['key'];

		if ( $occ['cancelled'] ) {
			if ( isset( $registry[ $occ['key'] ] ) ) {
				$post_id = (int) $registry[ $occ['key'] ];
				if ( self::remove_post( $post_id, $settings['removal'] ) ) {
					unset( $registry[ $occ['key'] ] );
					self::log( 'Removed cancelled event "' . $occ['summary'] . '".', 'info' );
					return 'removed';
				}
			}
			return 'skipped';
		}

		$existing = 0;
		if ( isset( $registry[ $occ['key'] ] ) ) {
			$post_id = (int) $registry[ $occ['key'] ];
			$post    = get_post( $post_id );
			if ( $post && 'tribe_events' === $post->post_type ) {
				$existing = $post_id;
			} else {
				unset( $registry[ $occ['key'] ] );
			}
		}
		if ( ! $existing ) {
			$existing = self::find_by_key( $full_key );
		}
		if ( ! $existing && ! empty( $occ['standalone'] ) ) {
			$existing = self::find_series_single( $occ['series'], $feed_id );
		}

		$hash = self::occurrence_hash( $occ, $category );
		if ( $existing ) {
			$seen[ $occ['key'] ] = $existing;
			if ( get_post_meta( $existing, '_efi_hash', true ) === $hash && ! get_post_meta( $existing, '_efi_removed_status', true ) ) {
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
		$args = array(
			'post_type'    => 'tribe_events',
			'post_status'  => $settings['post_status'],
			'post_title'   => '' !== trim( $occ['summary'] ) ? $occ['summary'] : '(untitled)',
			'post_content' => self::prepare_content( $occ ),
		);
		if ( $post_id ) {
			$args['ID'] = $post_id;
			unset( $args['post_status'] );
			$previous = get_post_meta( $post_id, '_efi_removed_status', true );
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
			self::log( 'Could not save event "' . $occ['summary'] . '": ' . ( is_wp_error( $post_id ) ? $post_id->get_error_message() : 'unknown error' ), 'error' );
			return 0;
		}
		$post_id = (int) $post_id;
		delete_post_meta( $post_id, '_efi_removed_status' );

		foreach ( self::event_meta( $occ ) as $k => $v ) {
			update_post_meta( $post_id, $k, $v );
		}
		update_post_meta( $post_id, '_efi_key', $feed_id . '|' . $occ['key'] );
		update_post_meta( $post_id, '_efi_series', $occ['series'] );
		update_post_meta( $post_id, '_efi_feed', $feed_id );
		update_post_meta( $post_id, '_efi_hash', $hash );
		update_post_meta( $post_id, '_efi_time', time() );

		if ( '' !== trim( $occ['location'] ) ) {
			$meta = array( '_VenueAddress' => sanitize_text_field( $occ['location'] ) );
			if ( $occ['geo'] ) {
				$meta['_VenueGeoLat'] = (string) $occ['geo'][0];
				$meta['_VenueGeoLng'] = (string) $occ['geo'][1];
			}
			$venue_id = self::find_or_create_named( 'tribe_venue', trim( $occ['location'] ), $meta );
			if ( $venue_id ) {
				update_post_meta( $post_id, '_EventVenueID', $venue_id );
			}
		}
		if ( $occ['organizer'] && ( '' !== $occ['organizer']['name'] || '' !== $occ['organizer']['email'] ) ) {
			$name = '' !== $occ['organizer']['name'] ? $occ['organizer']['name'] : $occ['organizer']['email'];
			$org_id = self::find_or_create_named( 'tribe_organizer', $name, array( '_OrganizerEmail' => sanitize_email( $occ['organizer']['email'] ) ) );
			if ( $org_id ) {
				update_post_meta( $post_id, '_EventOrganizerID', $org_id );
			}
		}
		if ( '' !== trim( (string) $category ) ) {
			self::assign_category( $post_id, trim( (string) $category ) );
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
		$meta = array();
		if ( $occ['all_day'] ) {
			$end_src = $occ['end']->getTimestamp() > $occ['start']->getTimestamp()
				? $occ['end']->modify( '-1 second' )
				: $occ['start'];
			$site_tz = wp_timezone();
			$meta['_EventStartDate']    = $occ['start']->format( 'Y-m-d' ) . ' 00:00:00';
			$meta['_EventEndDate']     = $end_src->format( 'Y-m-d' ) . ' 23:59:59';
			$meta['_EventStartDateUTC'] = $occ['start']->format( 'Y-m-d' ) . ' 00:00:00';
			$meta['_EventEndDateUTC']   = $end_src->format( 'Y-m-d' ) . ' 23:59:59';
			$meta['_EventTimezone']     = $site_tz->getName();
			$meta['_EventTimezoneAbbr'] = ( new DateTimeImmutable( 'now', $site_tz ) )->format( 'T' );
			$meta['_EventAllDay']       = 'yes';
		} else {
			$utc = new DateTimeZone( 'UTC' );
			$meta['_EventStartDate']    = $occ['start']->format( 'Y-m-d H:i:s' );
			$meta['_EventEndDate']      = $occ['end']->format( 'Y-m-d H:i:s' );
			$meta['_EventStartDateUTC'] = $occ['start']->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
			$meta['_EventEndDateUTC']   = $occ['end']->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
			$meta['_EventTimezone']     = $occ['tzid'];
			$meta['_EventTimezoneAbbr'] = $occ['start']->format( 'T' );
			$meta['_EventAllDay']       = '';
		}
		$meta['_EventURL'] = esc_url_raw( $occ['url'] );
		return $meta;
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

	/**
	 * Find a previously imported post by its unique import key.
	 *
	 * @param string $full_key
	 * @return int
	 */
	private static function find_by_key( $full_key ) {
		$posts = get_posts( array(
			'post_type'              => 'tribe_events',
			'post_status'            => 'any',
			'numberposts'            => 1,
			'fields'                 => 'ids',
			'meta_key'               => '_efi_key',
			'meta_value'             => $full_key,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'no_found_rows'          => true,
			'suppress_filters'       => true,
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
			return self::$series_cache[ $series ];
		}
		$posts = get_posts( array(
			'post_type'              => 'tribe_events',
			'post_status'            => 'any',
			'numberposts'            => 2,
			'fields'                 => 'ids',
			'meta_key'               => '_efi_series',
			'meta_value'             => $series,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'no_found_rows'          => true,
			'suppress_filters'       => true,
		) );
		$found = ( 1 === count( $posts ) ) ? (int) $posts[0] : 0;
		if ( $found && get_post_meta( $found, '_efi_feed', true ) !== $feed_id ) {
			$found = 0;
		}
		self::$series_cache[ $series ] = $found;
		return $found;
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
		$found = get_posts( array(
			'post_type'              => $post_type,
			'post_status'            => 'any',
			'title'                  => $title,
			'numberposts'            => 1,
			'fields'                 => 'ids',
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'no_found_rows'          => true,
			'suppress_filters'       => true,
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
			self::log( 'Could not create ' . $post_type . ' "' . $title . '".', 'error' );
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
				self::log( 'Could not create category "' . $name . '".', 'error' );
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
				update_post_meta( $post_id, '_efi_removed_status', $post->post_status );
				return true;
			}
		}
		if ( 'trash' === $mode ) {
			return (bool) wp_trash_post( $post_id );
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
		if ( $failure ) {
			// Keep the existing registry so events are not swept on a
			// transient fetch failure; only refresh the run stamp.
			if ( isset( $state[ $feed_id ]['posts'] ) ) {
				$posts = $state[ $feed_id ]['posts'];
			}
		}
		$state[ $feed_id ] = array( 'posts' => $posts, 'last' => $last );
		update_option( self::OPT_STATE, $state );
	}

	/**
	 * Fetch a feed with a WordPress HTTP helper. Private/internal
	 * addresses are refused unless the site itself runs locally or the
	 * "efi_fetch_allow_private" filter opts in.
	 *
	 * @param string $url
	 * @return array|WP_Error
	 */
	private static function fetch( $url ) {
		$url = preg_replace( '#^webcal://#i', 'https://', trim( $url ) );
		if ( ! self::url_allowed( $url ) ) {
			return new WP_Error( 'efi_blocked_url', 'Requests to private or internal addresses are blocked by the importer.' );
		}
		return wp_remote_get( $url, array(
			'timeout'     => 30,
			'redirection' => 3,
			'user-agent'  => 'EventFeedImporter/1.0 (+WordPress)',
		) );
	}

	/**
	 * Whether the fetcher may request this URL.
	 *
	 * @param string $url
	 * @return bool
	 */
	private static function url_allowed( $url ) {
		if ( apply_filters( 'efi_fetch_allow_private', false ) ) {
			return true;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}
		// The site's own host is always allowed (local development,
		// testing and same-origin calendars).
		$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' !== $site_host && $host === $site_host ) {
			return true;
		}
		// Local/dev installs: allow everything so developers can test
		// against localhost containers without touching the filter.
		if ( '' !== $site_host && ( 'localhost' === $site_host || preg_match( '/^(127\.|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $site_host ) ) ) {
			return true;
		}
		$ip = filter_var( $host, FILTER_VALIDATE_IP ) ? $host : gethostbyname( $host );
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			// Unresolvable: let the HTTP layer produce the real error.
			return true;
		}
		// Reject loopback/link-local/private/reserved ranges otherwise.
		return (bool) filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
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
