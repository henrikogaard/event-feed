<?php
/**
 * Facebook public-event extraction.
 *
 * Fetches nothing itself: the importer downloads the page (plain HTTP, no
 * cookies, no login, standard user agent) and this class parses what the
 * response contains. Facebook embeds full event data ("__typename":"Event"
 * JSON nodes) in many publicly served pages; when it instead serves a
 * login wall the caller surfaces a clear error.
 *
 * Pure PHP, no WordPress dependencies - unit tested from the CLI.
 */

final class LibreEvents_Calendar_Facebook {

	/** Cap on scanned JSON chunks per page. */
	const MAX_CHUNKS = 3000;

	/**
	 * Parse a fetched Facebook page into event occurrences.
	 *
	 * @param string   $html
	 * @param array    $opts     { default_tz, now }
	 * @param string[] $warnings Written back.
	 * @return array Occurrences in the ICS-parser payload shape.
	 */
	public static function parse( $html, array $opts = array(), array &$warnings = array() ) {
		$tz = isset( $opts['default_tz'] ) && $opts['default_tz'] instanceof DateTimeZone ? $opts['default_tz'] : new DateTimeZone( 'UTC' );
		$now = isset( $opts['now'] ) && $opts['now'] instanceof DateTimeImmutable ? $opts['now'] : new DateTimeImmutable( 'now', $tz );

		$events = self::extract_events( $html );
		if ( empty( $events ) ) {
			$og = self::parse_og_title( $html );
			if ( '' !== $og ) {
				$warnings[] = 'Facebook page "' . $og . '" contains no machine-readable event data (likely a login wall) - skipped.';
			}
			return array();
		}

		$occurrences = array();
		foreach ( $events as $ev ) {
			$occ = self::to_occurrence( $ev, $tz, $now, $warnings );
			if ( null !== $occ ) {
				$occurrences[] = $occ;
			}
		}
		return $occurrences;
	}

	/**
	 * Event ids referenced by links on a page (for the follow-up fetches).
	 *
	 * @param string $html
	 * @return string[] Unique ids in order of appearance.
	 */
	public static function extract_event_ids( $html ) {
		if ( ! preg_match_all( '#/events/(\d{5,})#', (string) $html, $m ) ) {
			return array();
		}
		$ids = array();
		foreach ( $m[1] as $id ) {
			$ids[ (string) $id ] = true;
		}
		return array_map( 'strval', array_keys( $ids ) );
	}

	/**
	 * Scan the page for balanced JSON chunks containing Event nodes.
	 *
	 * @param string $html
	 * @return array Raw event arrays (unique by id).
	 */
	private static function extract_events( $html ) {
		$events = array();
		$seen = array();
		$pos = 0;
		$chunks = 0;
		$len = strlen( $html );
		while ( $pos < $len && $chunks < self::MAX_CHUNKS ) {
			$open = strpos( $html, '{', $pos );
			if ( false === $open ) {
				break;
			}
			$chunk = self::balanced( $html, $open );
			if ( null === $chunk ) {
				$pos = $open + 1;
				continue;
			}
			$chunks++;
			if ( false !== strpos( $chunk, '"__typename":"Event"' ) || false !== strpos( $chunk, '"__typename": "Event"' ) ) {
				$decoded = json_decode( $chunk, true );
				if ( is_array( $decoded ) ) {
					self::collect_events( $decoded, $events, $seen );
					$pos = $open + strlen( $chunk );
					continue;
				}
				// Not valid JSON as a whole (JS code wrapping the data):
				// rescan inner chunks on the next iterations.
			}
			$pos = $open + 1;
		}
		return $events;
	}

	/**
	 * Extract a brace-balanced substring starting at $start.
	 *
	 * @param string $s
	 * @param int    $start
	 * @return string|null
	 */
	private static function balanced( $s, $start ) {
		$len = strlen( $s );
		$depth = 0;
		$in_str = false;
		$esc = false;
		for ( $i = $start; $i < $len; $i++ ) {
			$c = $s[ $i ];
			if ( $in_str ) {
				if ( $esc ) {
					$esc = false;
				} elseif ( '\\' === $c ) {
					$esc = true;
				} elseif ( '"' === $c ) {
					$in_str = false;
				}
				continue;
			}
			if ( '"' === $c ) {
				$in_str = true;
			} elseif ( '{' === $c ) {
				$depth++;
			} elseif ( '}' === $c ) {
				$depth--;
				if ( 0 === $depth ) {
					return substr( $s, $start, $i - $start + 1 );
				}
			}
			if ( $i - $start > 2000000 ) {
				return null;
			}
		}
		return null;
	}

	/**
	 * Recursive walk collecting Facebook Event nodes.
	 *
	 * @param array     $node
	 * @param array     $events
	 * @param array     $seen
	 * @param int       $depth
	 */
	private static function collect_events( $node, array &$events, array &$seen, $depth = 0 ) {
		if ( ! is_array( $node ) || $depth > 25 ) {
			return;
		}
		if ( isset( $node['__typename'] ) && 'Event' === $node['__typename'] ) {
			$id = isset( $node['id'] ) ? (string) $node['id'] : md5( wp_json_encode_shim( $node ) );
			if ( ! isset( $seen[ $id ] ) ) {
				$seen[ $id ] = true;
				$events[] = $node;
			}
		}
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				self::collect_events( $value, $events, $seen, $depth + 1 );
			}
		}
	}

	/**
	 * Map a raw Facebook event node to an occurrence.
	 *
	 * @param array        $ev
	 * @param DateTimeZone $tz
	 * @param DateTimeImmutable $now
	 * @param string[]     $warnings
	 * @return array|null
	 */
	private static function to_occurrence( array $ev, DateTimeZone $tz, DateTimeImmutable $now, array &$warnings ) {
		$name = '';
		foreach ( array( 'name', 'title' ) as $field ) {
			if ( ! empty( $ev[ $field ] ) && is_string( $ev[ $field ] ) ) {
				$name = trim( $ev[ $field ] );
				break;
			}
		}
		if ( '' === $name ) {
			return null;
		}

		$start = null;
		if ( isset( $ev['startTimestamp'] ) && is_numeric( $ev['startTimestamp'] ) ) {
			$start = ( new DateTimeImmutable( '@' . (int) $ev['startTimestamp'] ) )->setTimezone( $tz );
		} elseif ( ! empty( $ev['start_time'] ) ) {
			$start = LibreEvents_Calendar_Dates::parse( (string) $ev['start_time'], $tz, $now );
		}
		if ( null === $start ) {
			$warnings[] = 'Skipped Facebook event "' . $name . '": no usable start time.';
			return null;
		}

		$all_day = ! empty( $ev['is_date_only'] );
		$end = null;
		if ( isset( $ev['endTimestamp'] ) && is_numeric( $ev['endTimestamp'] ) ) {
			$end = ( new DateTimeImmutable( '@' . (int) $ev['endTimestamp'] ) )->setTimezone( $tz );
		} elseif ( ! empty( $ev['end_time'] ) ) {
			$end = LibreEvents_Calendar_Dates::parse( (string) $ev['end_time'], $tz, $now );
		}
		if ( $all_day ) {
			$start = $start->setTime( 0, 0, 0 );
			$end_day = null === $end ? $start : $end->setTime( 0, 0, 0 );
			// Date-only ends land on the following midnight (exclusive).
			$end = $end_day <= $start ? $start->modify( '+1 day' ) : $end_day;
		} elseif ( null === $end || $end < $start ) {
			$end = $start;
		}

		$place = '';
		if ( isset( $ev['place']['name'] ) && is_string( $ev['place']['name'] ) ) {
			$place = trim( $ev['place']['name'] );
		} elseif ( isset( $ev['location']['name'] ) && is_string( $ev['location']['name'] ) ) {
			$place = trim( $ev['location']['name'] );
		}

		$description = '';
		if ( isset( $ev['event_description']['text'] ) && is_string( $ev['event_description']['text'] ) ) {
			$description = $ev['event_description']['text'];
		} elseif ( isset( $ev['description']['text'] ) && is_string( $ev['description']['text'] ) ) {
			$description = $ev['description']['text'];
		} elseif ( isset( $ev['description'] ) && is_string( $ev['description'] ) ) {
			$description = $ev['description'];
		}

		$id = isset( $ev['id'] ) ? (string) $ev['id'] : '';
		$uid = '' !== $id ? 'fbev-' . $id : 'fbev-' . md5( $name . '|' . $start->getTimestamp() );
		$url = '' !== $id ? 'https://www.facebook.com/events/' . $id . '/' : '';

		return array(
			'series'           => $uid,
			'key'              => $uid . '@' . $start->getTimestamp(),
			'key_ts'           => $start->getTimestamp(),
			'cancelled'        => isset( $ev['event_cancelled_status'] ) && ( 'CANCELLED' === $ev['event_cancelled_status'] || 'CANCELED' === $ev['event_cancelled_status'] ),
			'standalone'       => true,
			'all_day'          => $all_day,
			'tz'               => $tz,
			'tzid'             => $tz->getName(),
			'start'            => $start,
			'end'              => $end,
			'summary'          => $name,
			'description'      => $description,
			'description_html' => null,
			'location'         => $place,
			'url'              => $url,
			'image'            => $ev['cover_photo']['photo']['image']['uri'] ?? $ev['cover_photo']['image']['uri'] ?? '',
			'geo'              => null,
			'organizer'        => null,
			'status'           => 'CONFIRMED',
		);
	}

	/**
	 * Best-effort og:title for clearer error messages.
	 *
	 * @param string $html
	 * @return string
	 */
	private static function parse_og_title( $html ) {
		if ( preg_match( '#<meta[^>]*property=["\']og:title["\'][^>]*content=["\']([^"\']*)["\']#i', (string) $html, $m ) ) {
			return trim( $m[1] );
		}
		if ( preg_match( '#<title[^>]*>(.*?)</title>#is', (string) $html, $m ) ) {
			return trim( preg_replace( '/\s+/', ' ', strip_tags( $m[1] ) ) );
		}
		return '';
	}
}

/**
 * Standalone JSON shim (no WordPress in CLI tests).
 *
 * @param mixed $data
 * @return string
 */
if ( ! function_exists( 'wp_json_encode_shim' ) ) {
	function wp_json_encode_shim( $data ) {
		$encoded = json_encode( $data );
		return false === $encoded ? '' : $encoded;
	}
}
