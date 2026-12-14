<?php
/**
 * Importer layer: turns parsed ICS occurrences into ef_event posts, keeps a
 * per-feed registry for deduplication, and applies the removal behavior to
 * events that disappear from a feed.
 *
 * Event meta layout:
 *   _ef_start_ts / _ef_end_ts       UTC timestamps used for queries (all-day
 *                                   events are anchored to site-timezone
 *                                   midnight so range queries stay precise).
 *   _ef_start_local / _ef_end_local Wall-clock "Y-m-d H:i:s" strings.
 *   _ef_tz                          Event timezone id ("" = site/floating).
 *   _ef_all_day                     "1" / "0".
 *   _ef_url                         Event website URL.
 *   _ef_key / _ef_series / _ef_feed / _ef_hash / _ef_time  Import bookkeeping.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class EFC_Importer {

	const OPT_STATE = 'efc_state';
	const OPT_LOG   = 'efc_log';

	/** @var array<string, int> Recent series lookups within the current run. */
	private static $series_cache = array();

	/**
	 * Import all configured sources (ICS feeds, Facebook pages, websites).
	 * Returns a per-source report.
	 *
	 * @return array[] Each entry: { url, category, summary }
	 */
	public static function run_feeds( $manual = false ) {
		$reports  = array();
		$settings = EFC_Plugin::settings();
		foreach ( EFC_Plugin::get_feeds() as $feed ) {
			$report = array(
				'url'      => $feed['url'],
				'category' => $feed['category'],
				'summary'  => array(),
			);

			$warnings = array();
			$source = self::source_occurrences( $feed, $warnings, false, $manual );

			if ( null !== $source['error'] ) {
				self::log( 'Source failed (' . $feed['id'] . '): ' . $source['error'], 'error' );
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
	 * @param bool     $preview  Preview mode caps Facebook sub-requests (8 instead of 40).
	 * @return array { error, occurrences, calendar_name, truncated }
	 */
	public static function source_occurrences( array $feed, array &$warnings = array(), $preview = false, $manual = false ) {
		$result = array(
			'error'         => null,
			'occurrences'   => array(),
			'calendar_name' => null,
			'truncated'     => false,
		);
		$settings = EFC_Plugin::settings();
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
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$body = (string) wp_remote_retrieve_body( $resp );
		if ( 200 !== $code ) {
			$result['error'] = 'HTTP ' . $code;
			return $result;
		}

		if ( 'fb' === $feed['type'] ) {
			$by_key = array();
			foreach ( EFC_Facebook::parse( $body, $opts, $warnings ) as $o ) {
				$by_key[ $o['key'] ] = $o;
			}
			$ids = EFC_Facebook::extract_event_ids( $body );
			$limit = $preview ? 8 : 40;
			$result['truncated'] = count( $ids ) > $limit;
			$ids = array_slice( $ids, 0, $limit );
			foreach ( $ids as $id ) {
				usleep( 150000 );
				$resp = self::fetch( 'https://www.facebook.com/events/' . $id . '/' );
				if ( is_wp_error( $resp ) || 200 !== (int) wp_remote_retrieve_response_code( $resp ) ) {
					$result['truncated'] = true;
					continue;
				}
				$children = EFC_Facebook::parse( (string) wp_remote_retrieve_body( $resp ), $opts, $warnings );
				if ( ! $children ) {
					$result['truncated'] = true;
				}
				foreach ( $children as $o ) {
					$by_key[ $o['key'] ] = $o;
				}
			}
			$result['occurrences'] = array_values( $by_key );
			$result['truncated'] = $result['truncated'] || ! empty( $warnings );
			if ( empty( $result['occurrences'] ) ) {
				$result['error'] = self::facebook_dead_end( $body );
			}
			return $result;
		}

		if ( 'html' === $feed['type'] ) {
			if ( '' === trim( $body ) ) {
				$result['error'] = 'Empty response body.';
				return $result;
			}
			$config = isset( $feed['config'] ) && is_array( $feed['config'] ) ? $feed['config'] : array();
			$result['occurrences'] = EFC_Scraper::parse( $body, $feed['url'], $config, $opts, $warnings );
			$result['truncated'] = ! empty( $warnings );
			if ( empty( $result['occurrences'] ) ) {
				$result['error'] = 'No events found. Pages with schema.org JSON-LD are supported automatically; for others add a JSON selector config to the source line.';
			}
			return $result;
		}

		// Default: ICS.
		if ( '' === trim( $body ) ) {
			$result['error'] = 'Empty response body.';
			return $result;
		}
		$parsed = EFC_ICS_Parser::parse( $body, array(
			'default_tz'   => $opts['default_tz'],
			'window_start' => $opts['window_start'],
			'window_end'   => $opts['window_end'],
		) );
		if ( null !== $parsed['error'] ) {
			$result['error'] = $parsed['error'];
			return $result;
		}
		foreach ( $parsed['warnings'] as $w ) {
			$warnings[] = $w;
		}
		$result['occurrences']   = $parsed['occurrences'];
		if ( $manual && $settings['image_hosts'] && ! $preview && ! $parsed['truncated'] ) {
			$history = EFC_ICS_Parser::parse( $body, array(
				'default_tz' => wp_timezone(),
				'window_start' => $opts['now']->modify( '-1 year' ),
				'window_end' => $opts['window_start']->modify( '-1 second' ),
			) );
			$result['history'] = $history['occurrences'];
		}
		$result['calendar_name'] = $parsed['calendar_name'];
		$result['truncated'] = self::incomplete( $body, $parsed );
		$result['snapshot'] = self::snapshot_id( $body );
		return $result;
	}

	/**
	 * Human-readable explanation when a Facebook source yields nothing.
	 *
	 * @param string $body
	 * @return string
	 */
	private static function facebook_dead_end( $body ) {
		$lower = strtolower( (string) $body );
		$wall_markers = array( 'must log in', 'loginpage', 'log into facebook', 'you must be logged in', 'login to continue' );
		foreach ( $wall_markers as $marker ) {
			if ( false !== strpos( $lower, $marker ) ) {
				return 'No public events found - Facebook served a login wall. Logged-out scraping is blocked for this URL; use the ICS feed from your external Facebook scraper instead (list it as a normal ics source).';
			}
		}
		return 'No public events found on that Facebook URL.';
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
		$parsed = EFC_ICS_Parser::parse( $ics, array(
			'default_tz'   => wp_timezone(),
			'window_start' => $now->modify( '-' . max( 0, (int) $settings['backfill_days'] ) . ' days' ),
			'window_end'   => $now->modify( '+' . max( 1, (int) $settings['horizon_months'] ) . ' months' ),
		) );
		if ( null !== $parsed['error'] ) {
			self::log( 'Parse error: ' . $parsed['error'], 'error' );
			return array(
				'ok'      => 0,
				'total'   => 0,
				'created' => 0,
				'updated' => 0,
				'skipped' => 0,
				'removed' => 0,
				'errors'  => 0,
				'error'   => $parsed['error'],
			);
		}
		foreach ( $parsed['warnings'] as $w ) {
			self::log( $w, 'warning' );
		}
		return self::import_parsed( $parsed['occurrences'], self::incomplete( $ics, $parsed ), $parsed['calendar_name'], $feed_id, $category, $settings, $sweep, self::snapshot_id( $ics ) );
	}

	private static function incomplete( $body, $parsed ) {
		return $parsed['truncated'] || ! empty( $parsed['warnings'] )
			|| preg_match( '/^X-EFC-PARTIAL:TRUE\s*$/mi', $body )
			|| ! preg_match( '/^END:VCALENDAR\s*$/mi', $body );
	}

	private static function snapshot_id( $body ) {
		return preg_match( '/^X-EFC-SNAPSHOT:(\d+)\s*$/mi', $body, $match ) ? $match[1] : '';
	}

	/**
	 * Shared import pipeline for parsed occurrences from any source type.
	 *
	 * @param array  $occurrences  Parser payload shapes (ICS, scraper, Facebook).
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

		if ( ! post_type_exists( EFC_Post_Types::PTYPE ) ) {
			$summary['ok']    = 0;
			$summary['error'] = 'Event post type missing.';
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
			$summary['error'] = 'Some events could not be saved. No missing events were removed.';
			$sweep = false;
		}

		// Missing items are weaker evidence than explicit STATUS:CANCELLED.
		// Empty, partial, failed and manual runs never advance a withdrawal.
		$pending = array();
		$previous = $state[ $feed_id ]['missing'] ?? array();
		$hold = $truncated || ! $total;
		if ( $sweep && $hold && $registry ) {
			self::log( 'Empty or incomplete feed. Missing events kept.', 'warning' );
		}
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
			$seen[ $key ] = $post_id;
			if ( $hold || (int) get_post_meta( $post_id, '_ef_start_ts', true ) <= $now->getTimestamp() ) {
				continue;
			}
			if ( ! isset( $previous[ $key ] ) || ( '' !== $snapshot && $previous[ $key ] === $snapshot ) ) {
				$pending[ $key ] = $snapshot;
				continue;
			}
			if ( self::remove_post( $post_id, $settings['removal'] ) ) {
				unset( $seen[ $key ] );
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
					'Source %1$s: %2$d events in feed - %3$d created, %4$d updated, %5$d unchanged, %6$d removed.',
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
			if ( $post && EFC_Post_Types::PTYPE === $post->post_type ) {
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
			if ( get_post_meta( $existing, '_ef_hash', true ) === $hash && ! get_post_meta( $existing, '_ef_removed_status', true ) ) {
				self::cache_cover( $existing, $occ['image'] ?? '', $settings['image_hosts'] );
				return 'skipped';
			}
			$post_id = self::write_post( $existing, $occ, $feed_id, $category, $settings, $hash );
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
	 * Insert or update an ef_event post for an occurrence.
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
			'post_type'    => EFC_Post_Types::PTYPE,
			'post_status'  => $settings['post_status'],
			'post_title'   => '' !== trim( $occ['summary'] ) ? $occ['summary'] : '(untitled)',
			'post_content' => self::prepare_content( $occ ),
		);
		if ( $post_id ) {
			$args['ID'] = $post_id;
			unset( $args['post_status'] );
			$previous = get_post_meta( $post_id, '_ef_removed_status', true );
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
		delete_post_meta( $post_id, '_ef_removed_status' );
		update_post_meta( $post_id, '_ef_import_point', empty( $occ['geo'] ) ? '' : implode( ',', $occ['geo'] ) );

		foreach ( self::event_meta( $occ ) as $k => $v ) {
			update_post_meta( $post_id, $k, $v );
		}
		self::cache_cover( $post_id, $occ['image'] ?? '', $settings['image_hosts'] );
		update_post_meta( $post_id, '_ef_key', $feed_id . '|' . $occ['key'] );
		update_post_meta( $post_id, '_ef_series', $occ['series'] );
		update_post_meta( $post_id, '_ef_feed', $feed_id );
		update_post_meta( $post_id, '_ef_hash', $hash );
		update_post_meta( $post_id, '_ef_time', time() );

		if ( '' !== trim( $occ['location'] ) ) {
			$term = self::find_or_create_term( 'ef_venue', trim( $occ['location'] ), array(
				'address' => sanitize_text_field( $occ['location'] ),
				'lat'     => $occ['geo'] ? (string) $occ['geo'][0] : '',
				'lng'     => $occ['geo'] ? (string) $occ['geo'][1] : '',
			) );
			if ( $term ) {
				wp_set_object_terms( $post_id, array( (int) $term->term_id ), 'ef_venue', false );
			}
		}
		if ( $occ['organizer'] && ( '' !== $occ['organizer']['name'] || '' !== $occ['organizer']['email'] ) ) {
			$name = '' !== $occ['organizer']['name'] ? $occ['organizer']['name'] : $occ['organizer']['email'];
			$term = self::find_or_create_term( 'ef_organizer', $name, array(
				'email' => sanitize_email( $occ['organizer']['email'] ),
			) );
			if ( $term ) {
				wp_set_object_terms( $post_id, array( (int) $term->term_id ), 'ef_organizer', false );
			}
		}
		if ( '' !== trim( (string) $category ) ) {
			$term = self::find_or_create_term( 'ef_event_cat', trim( (string) $category ), array() );
			if ( $term ) {
				wp_set_object_terms( $post_id, array( (int) $term->term_id ), 'ef_event_cat', true );
			}
		}

		return $post_id;
	}

	/**
	 * ef_event meta for an occurrence.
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
			$meta['_ef_start_ts'] = ( new DateTimeImmutable( $start_local, $site_tz ) )->getTimestamp();
			$meta['_ef_end_ts']   = ( new DateTimeImmutable( $end_local, $site_tz ) )->getTimestamp();
			$meta['_ef_tz']       = '';
			$meta['_ef_all_day']  = '1';
		} else {
			$meta['_ef_start_ts']    = $occ['start']->getTimestamp();
			$meta['_ef_end_ts']      = $occ['end']->getTimestamp();
			$meta['_ef_start_local'] = $occ['start']->format( 'Y-m-d H:i:s' );
			$meta['_ef_end_local']   = $occ['end']->format( 'Y-m-d H:i:s' );
			$meta['_ef_tz']          = $occ['tzid'];
			$meta['_ef_all_day']     = '0';
		}
		if ( $occ['all_day'] ) {
			$meta['_ef_start_local'] = $start_local;
			$meta['_ef_end_local']   = $end_local;
		}
		$meta['_ef_created_by'] = sanitize_text_field( $occ['created_by'] ?? '' );
		$meta['_ef_shared_by'] = sanitize_text_field( $occ['shared_by'] ?? '' );
		$meta['_ef_image'] = esc_url_raw( $occ['image'] ?? '', array( 'https' ) );
		$meta['_ef_url'] = esc_url_raw( $occ['url'] );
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
				'post_type' => EFC_Post_Types::PTYPE, 'post_status' => 'publish', 'has_password' => false,
				'fields' => 'ids', 'numberposts' => 2,
				'meta_query' => array(
					array( 'key' => '_ef_url', 'value' => array_unique( array( untrailingslashit( $occ['url'] ), trailingslashit( $occ['url'] ) ) ), 'compare' => 'IN' ),
					array( 'key' => '_ef_start_ts', 'value' => $occ['start']->getTimestamp() ),
				),
			) );
			if ( 1 !== count( $ids ) ) {
				continue;
			}
			self::cache_cover( $ids[0], $occ['image'], $hosts );
			foreach ( array( 'created_by', 'shared_by' ) as $key ) {
				if ( ! empty( $occ[ $key ] ) ) {
					add_post_meta( $ids[0], '_ef_' . $key, sanitize_text_field( $occ[ $key ] ), true );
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
		$previous = (int) get_post_meta( $id, '_ef_cover_id', true );
		if ( $previous && get_post_meta( $id, '_ef_cover_source', true ) === $source && wp_attachment_is_image( $previous ) ) {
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
		if ( $previous && wp_attachment_is_image( $previous ) && get_post_meta( $id, '_ef_cover_digest', true ) === $digest ) {
			update_post_meta( $id, '_ef_cover_source', $source );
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
				update_post_meta( $id, '_ef_cover_id', $attachment );
				update_post_meta( $id, '_ef_cover_digest', $digest );
				update_post_meta( $id, '_ef_cover_source', $source );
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
			'post_type'              => EFC_Post_Types::PTYPE,
			'post_status'            => 'any',
			'numberposts'            => 1,
			'fields'                 => 'ids',
			'meta_key'               => '_ef_key',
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
			'post_type'              => EFC_Post_Types::PTYPE,
			'post_status'            => 'any',
			'numberposts'            => 2,
			'fields'                 => 'ids',
			'meta_key'               => '_ef_series',
			'meta_value'             => $series,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'no_found_rows'          => true,
			'suppress_filters'       => true,
		) );
		$found = ( 1 === count( $posts ) ) ? (int) $posts[0] : 0;
		if ( $found && get_post_meta( $found, '_ef_feed', true ) !== $feed_id ) {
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
			self::log( 'Could not create ' . $taxonomy . ' "' . $name . '": ' . $created->get_error_message(), 'error' );
			return null;
		}
		$term = get_term( (int) $created['term_id'] );
		foreach ( $meta as $key => $value ) {
			if ( '' !== (string) $value ) {
				update_term_meta( (int) $created['term_id'], '_ef_' . $taxonomy . '_' . $key, $value );
			}
		}
		return $term && ! is_wp_error( $term ) ? $term : null;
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
		if ( ! $post || EFC_Post_Types::PTYPE !== $post->post_type || 'trash' === $post->post_status ) {
			return false;
		}
		if ( 'draft' === $mode && 'draft' !== $post->post_status ) {
			$result = wp_update_post( array( 'ID' => $post_id, 'post_status' => 'draft' ), true );
			if ( ! is_wp_error( $result ) && $result ) {
				update_post_meta( $post_id, '_ef_removed_status', $post->post_status );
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
	 * Fetch a source with a WordPress HTTP helper. Private/internal
	 * addresses are refused unless the site itself runs locally or the
	 * "efc_fetch_allow_private" filter opts in (defense against SSRF-ish
	 * misconfigurations; only admins can add sources anyway).
	 *
	 * @param string $url
	 * @return array|WP_Error
	 */
	private static function fetch( $url ) {
		$url = preg_replace( '#^webcal://#i', 'https://', trim( $url ) );
		if ( ! self::url_allowed( $url ) ) {
			return new WP_Error( 'efc_blocked_url', 'Requests to private or internal addresses are blocked by the importer.' );
		}
		return wp_remote_get( $url, array(
			'timeout'     => 30,
			'redirection' => 3,
			'user-agent'  => 'EventFeedCalendar/1.0 (+WordPress)',
		) );
	}

	/**
	 * Whether the fetcher may request this URL.
	 *
	 * @param string $url
	 * @return bool
	 */
	private static function url_allowed( $url ) {
		if ( apply_filters( 'efc_fetch_allow_private', false ) ) {
			return true;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}
		// The site's own host is always allowed (common for local
		// development, testing and same-origin calendars).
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
