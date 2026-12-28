<?php
/**
 * RFC 5545 (iCalendar) parser and recurrence expander.
 *
 * Pure PHP with no WordPress dependencies, so it can be unit tested from
 * the CLI (see tests/parser-test.php) and reused anywhere.
 *
 * Supported:
 *   - VEVENT: DTSTART / DTEND / DURATION (datetime and DATE-only values)
 *   - SUMMARY, DESCRIPTION, X-ALT-DESC (html), LOCATION, URL, GEO,
 *     ORGANIZER (CN + mailto), STATUS, UID
 *   - TZID parameters, "Z" (UTC) values, naive values via a default timezone
 *   - RRULE: FREQ=DAILY/WEEKLY/MONTHLY/YEARLY, INTERVAL, COUNT, UNTIL,
 *     BYDAY (incl. ordinals), BYMONTHDAY (incl. negative), BYMONTH, BYSETPOS, WKST
 *   - EXDATE (multi-value, TZID or DATE), RECURRENCE-ID overrides,
 *     STATUS:CANCELLED on events, overrides and whole series
 *
 * Not supported (reported as warnings): RDATE, non-standard FREQ values,
 * RANGE=THISANDFUTURE, custom VTIMEZONE rules for TZIDs unknown to PHP.
 */

final class LibreEvents_Calendar_ICS_Parser {

	const WEEKDAYS = array(
		'SU' => 0,
		'MO' => 1,
		'TU' => 2,
		'WE' => 3,
		'TH' => 4,
		'FR' => 5,
		'SA' => 6,
	);

	// Shared across all series in a single calendar.
	const ERROR_LIMIT     = 'Calendar exceeds the event or recurrence limit.';
	const MAX_EVENTS      = 10000;
	const MAX_OCCURRENCES = 5000;
	const MAX_STEPS       = 100000;

	/**
	 * Common Windows / Outlook TZID names mapped to IANA zones.
	 *
	 * @var array<string, string>
	 */
	private static $win_tz = array(
		'GMT Standard Time'             => 'Europe/London',
		'Greenwich Standard Time'       => 'Atlantic/Reykjavik',
		'W. Europe Standard Time'       => 'Europe/Berlin',
		'Central Europe Standard Time' => 'Europe/Prague',
		'Central European Standard Time' => 'Europe/Prague',
		'Romance Standard Time'        => 'Europe/Paris',
		'GTB Standard Time'            => 'Europe/Bucharest',
		'E. Europe Standard Time'      => 'Europe/Bucharest',
		'FLE Standard Time'            => 'Europe/Helsinki',
		'Russian Standard Time'         => 'Europe/Moscow',
		'US Eastern Standard Time'     => 'America/New_York',
		'Eastern Standard Time'        => 'America/New_York',
		'Central Standard Time'        => 'America/Chicago',
		'Mountain Standard Time'       => 'America/Denver',
		'US Mountain Standard Time'    => 'America/Phoenix',
		'Pacific Standard Time'        => 'America/Los_Angeles',
		'Alaskan Standard Time'        => 'America/Anchorage',
		'Hawaiian Standard Time'       => 'Pacific/Honolulu',
		'India Standard Time'          => 'Asia/Kolkata',
		'Arabian Standard Time'        => 'Asia/Dubai',
		'China Standard Time'         => 'Asia/Shanghai',
		'Singapore Standard Time'     => 'Asia/Singapore',
		'Tokyo Standard Time'         => 'Asia/Tokyo',
		'Korea Standard Time'         => 'Asia/Seoul',
		'AUS Eastern Standard Time'   => 'Australia/Sydney',
		'E. Australia Standard Time'  => 'Australia/Brisbane',
		'New Zealand Standard Time'   => 'Pacific/Auckland',
	);

	/** @var array<string, DateTimeZone> */
	private static $tz_cache = array();

	/**
	 * Parse an iCalendar blob into a flat list of event occurrences.
	 *
	 * @param string $ics  Raw ICS content.
	 * @param array   $opts {
	 *     @type DateTimeImmutable|null $now          Reference "now" (default: current time).
	 *     @type DateTimeImmutable|null $window_start Earliest occurrence start to emit (default: now - 30 days).
	 *     @type DateTimeImmutable|null $window_end   Latest occurrence start to emit (default: now + 12 months).
	 *     @type DateTimeZone|null      $default_tz    Timezone for naive DATE-TIME values (default: UTC).
	 * }
	 * @return array {
	 *     @type string|null   $error         Fatal error message.
	 *     @type string|null   $calendar_name X-WR-CALNAME value.
	 *     @type array         $occurrences   See class docblock for payload shape.
	 *     @type string[]      $warnings      Non-fatal issues found while parsing.
	 *     @type bool          $truncated     True when the source or parsed events are incomplete.
	 *     @type string        $snapshot      Optional source revision for repeated reads.
	 * }
	 */
	public static function parse( $ics, array $opts = array() ) {
		$result = array(
			'error'         => null,
			'calendar_name' => null,
			'occurrences'   => array(),
			'warnings'      => array(),
			'truncated'     => false,
			'snapshot'      => '',
		);
		// Each source must report its own unknown timezones, even on cache hits.
		self::$tz_cache = array();
		if ( false !== strpos( (string) $ics, "\0" ) ) {
			$result['error'] = 'Invalid iCalendar content.';
			return $result;
		}

		$utc = new DateTimeZone( 'UTC' );
		$now = isset( $opts['now'] ) ? $opts['now'] : new DateTimeImmutable( 'now', $utc );
		$window_start = isset( $opts['window_start'] ) ? $opts['window_start'] : $now->modify( '-30 days' );
		$window_end   = isset( $opts['window_end'] ) ? $opts['window_end'] : $now->modify( '+12 months' );
		$win_s_ts     = $window_start->getTimestamp();
		$win_e_ts     = $window_end->getTimestamp();

		$default_tz = null;
		if ( isset( $opts['default_tz'] ) && $opts['default_tz'] instanceof DateTimeZone ) {
			$default_tz = $opts['default_tz'];
		}

		$raw_events  = array();
		$cal_props   = array();
		$collected   = null; // Currently collected component's props.
		$collect_key = '';
		$collect_at  = 0;   // Depth of the collected component.
		$depth       = 0;

		$lines = self::unfold( trim( preg_replace( '/^\xEF\xBB\xBF/', '', (string) $ics ) ) );
		// Only a complete calendar is authoritative for removing absent events.
		$stack = array();
		foreach ( $lines as $line ) {
			if ( preg_match( '/^(BEGIN|END):(.+)$/i', $line, $match ) ) {
				$component = strtoupper( trim( $match[2] ) );
				if ( 'BEGIN' === strtoupper( $match[1] ) ) {
					$stack[] = $component;
				} elseif ( array_pop( $stack ) !== $component ) {
					$result['error'] = 'Unbalanced iCalendar components.';
					return $result;
				}
			}
		}
		if ( ! $lines || $stack || 0 !== strcasecmp( reset( $lines ), 'BEGIN:VCALENDAR' ) || 0 !== strcasecmp( end( $lines ), 'END:VCALENDAR' ) ) {
			$result['error'] = 'Expected a complete iCalendar file.';
			return $result;
		}

		foreach ( $lines as $line ) {
			$prop = self::parse_line( $line );
			if ( ! $prop ) {
				$result['truncated'] = true;
				continue;
			}
			list( $name, $params, $value ) = $prop;

			// Read withdrawal markers from unfolded content lines, including
			// feeds that repeat a marker within their event components.
			if ( 'X-EFC-PARTIAL' === $name && 0 === strcasecmp( 'TRUE', trim( $value ) ) ) {
				$result['truncated'] = true;
			} elseif ( 'X-EFC-SNAPSHOT' === $name && '' === $result['snapshot'] && preg_match( '/^\d+$/D', trim( $value ) ) ) {
				$result['snapshot'] = trim( $value );
			}

			if ( 'BEGIN' === $name ) {
				$type = strtoupper( $value );
				$depth++;
				if ( null === $collected && ( 'VEVENT' === $type || 'VTIMEZONE' === $type ) ) {
					$collected   = array();
					$collect_key = $type;
					$collect_at  = $depth;
				}
				continue;
			}
			if ( 'END' === $name ) {
				$type = strtoupper( $value );
				if ( null !== $collected && $depth === $collect_at && $type === $collect_key ) {
					if ( 'VEVENT' === $type ) {
						if ( count( $raw_events ) >= self::MAX_EVENTS ) {
							return self::limit_error( $result );
						}
						$raw_events[] = $collected;
					}
					// VTIMEZONE contents are ignored: TZIDs that exist in
					// PHP's zone database are handled natively.
					$collected   = null;
					$collect_key = '';
				}
				$depth--;
				continue;
			}
			if ( null !== $collected && $depth === $collect_at ) {
				$collected[] = array( 'name' => $name, 'params' => $params, 'value' => $value );
			} elseif ( null === $collected ) {
				// Calendar-level property (PRODID, X-WR-CALNAME, ...).
				$cal_props[] = array( 'name' => $name, 'params' => $params, 'value' => $value );
			}
			// Properties inside nested components (VALARM etc.) are dropped.
		}

		// Calendar-level properties.
		$cal_name = null;
		$wr_tzid  = null;
		foreach ( $cal_props as $p ) {
			if ( 'X-WR-CALNAME' === $p['name'] && null === $cal_name ) {
				$cal_name = self::unescape( $p['value'] );
			} elseif ( 'X-WR-TIMEZONE' === $p['name'] && null === $wr_tzid ) {
				$wr_tzid = self::unescape( $p['value'] );
			}
		}
		$result['calendar_name'] = $cal_name;
		if ( null === $default_tz && null !== $wr_tzid ) {
			$default_tz = self::resolve_tz( $wr_tzid, $result['warnings'] );
		}

		// Free raw properties as we group the structured events by UID.
		unset( $lines, $cal_props );
		$groups = array();
		$total  = count( $raw_events );
		for ( $i = 0; $i < $total; $i++ ) {
			$event = self::structure_event( $raw_events[ $i ], $default_tz, $result['warnings'] );
			unset( $raw_events[ $i ] );
			if ( null !== $event ) {
				$groups[ $event['uid'] ][] = $event;
			} else {
				$result['truncated'] = true;
			}
		}

		$remaining = self::MAX_OCCURRENCES;
		$steps     = self::MAX_STEPS;
		foreach ( $groups as $uid => $events ) {
			$bases     = array();
			$overrides = array();
			foreach ( $events as $ev ) {
				if ( null !== $ev['recurrence_id'] ) {
					$overrides[] = $ev;
				} else {
					$bases[] = $ev;
				}
			}

			if ( ! $bases ) {
				// An orphaned override still has a recurrence ID and cannot be matched by UID alone.
				$result['warnings'][] = 'Override(s) for UID "' . $uid . '" have no base event; importing each occurrence separately.';
				foreach ( $overrides as $ov ) {
					if ( self::in_window( $ov['recurrence_id_ts'], $win_s_ts, $win_e_ts ) ) {
						if ( --$remaining < 0 ) {
							return self::limit_error( $result );
						}
						$result['occurrences'][] = self::build_payload( $uid, $ov, $ov['start'], $ov['end'], $ov['recurrence_id_ts'], false, $ov['cancelled'] );
					}
				}
				continue;
			}

			// Multiple bases with one UID: keep the most recently stamped.
			if ( count( $bases ) > 1 ) {
				usort( $bases, function ( $a, $b ) {
					return strcmp( (string) $b['dtstamp_raw'], (string) $a['dtstamp_raw'] );
				} );
				$result['warnings'][] = 'UID "' . $uid . '" appears ' . count( $bases ) . ' times; using the newest copy.';
			}
			$base = $bases[0];

			// Nominal wall-clock duration of a plain occurrence.
			$base_dur = $base['start']->diff( $base['end'] );

			$occs = self::expand_series( $base, $win_s_ts, $win_e_ts, $result['warnings'], $remaining, $steps );
			if ( $remaining < 0 || $steps < 0 ) {
				return self::limit_error( $result );
			}
			$cancelled_base = $base['cancelled'];

			// Match the original slot even when an override moves the event.
			// Only a new in-window slot consumes an additional occurrence.
			foreach ( $overrides as $ov ) {
				$rid_ts = $ov['recurrence_id_ts'];
				if ( ! self::in_window( $rid_ts, $win_s_ts, $win_e_ts ) ) {
					continue;
				}
				if ( ! isset( $occs[ $rid_ts ] ) && --$remaining < 0 ) {
					return self::limit_error( $result );
				}
				$occs[ $rid_ts ] = array(
					'key_ts'    => $rid_ts,
					'start'     => $ov['start'],
					'ov'        => $ov,
					'cancelled' => $ov['cancelled'],
				);
			}

			foreach ( $occs as $o ) {
				if ( null === $o['ov'] && isset( $base['exdates'][ $o['key_ts'] ] ) ) {
					continue;
				}
				$cancelled = $cancelled_base || $o['cancelled'];
				if ( null !== $o['ov'] ) {
					// Replaced or moved instance: use the override's fields.
					$occ = self::build_payload( $uid, $o['ov'], $o['ov']['start'], $o['ov']['end'], $o['key_ts'], empty( $base['rrule'] ) && empty( $overrides ), $cancelled );
				} else {
					$occ = self::build_payload( $uid, $base, $o['start'], $o['start']->add( $base_dur ), $o['key_ts'], empty( $base['rrule'] ) && empty( $overrides ), $cancelled );
				}
				$result['occurrences'][] = $occ;
			}
		}

		return $result;
	}

	// An incomplete calendar must never authorize partial writes or removals.
	private static function limit_error( array $result ) {
		$result['error']       = self::ERROR_LIMIT;
		$result['truncated']   = true;
		$result['occurrences'] = array();
		return $result;
	}

	/**
	 * Unfold physical lines into logical iCalendar content lines.
	 *
	 * @param string $ics
	 * @return string[]
	 */
	private static function unfold( $ics ) {
		$ics = str_replace( array( "\r\n", "\r" ), "\n", $ics );
		$out = array();
		foreach ( explode( "\n", $ics ) as $line ) {
			if ( '' === $line ) {
				continue;
			}
			$c = $line[0];
			if ( ( ' ' === $c || "\t" === $c ) && ! empty( $out ) ) {
				$out[ count( $out ) - 1 ] .= substr( $line, 1 );
			} else {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * Split a content line into name, params and value.
	 *
	 * @param string $line
	 * @return array|null [name, params, value]
	 */
	private static function parse_line( $line ) {
		$len = strlen( $line );
		$in_q = false;
		$pos = $len;
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $line[ $i ];
			if ( '"' === $c ) {
				$in_q = ! $in_q;
			} elseif ( ':' === $c && ! $in_q ) {
				$pos = $i;
				break;
			}
		}
		if ( $pos >= $len ) {
			return null;
		}
		$head  = substr( $line, 0, $pos );
		$value = substr( $line, $pos + 1 );

		$parts = array();
		$buf   = '';
		$in_q  = false;
		$hlen  = strlen( $head );
		for ( $j = 0; $j < $hlen; $j++ ) {
			$c = $head[ $j ];
			if ( '"' === $c ) {
				$in_q = ! $in_q;
				continue;
			}
			if ( ';' === $c && ! $in_q ) {
				$parts[] = $buf;
				$buf     = '';
				continue;
			}
			$buf .= $c;
		}
		$parts[] = $buf;

		$name = strtoupper( array_shift( $parts ) );
		$params = array();
		foreach ( $parts as $p ) {
			if ( '' === $p ) {
				continue;
			}
			$eq = strpos( $p, '=' );
			if ( false === $eq ) {
				$params[ strtoupper( $p ) ] = '';
			} else {
				$params[ strtoupper( substr( $p, 0, $eq ) ) ] = substr( $p, $eq + 1 );
			}
		}
		return array( $name, $params, $value );
	}

	/**
	 * Unescape iCalendar TEXT escapes in a single pass.
	 *
	 * @param string $s
	 * @return string
	 */
	private static function unescape( $s ) {
		$out = '';
		$len = strlen( $s );
		for ( $i = 0; $i < $len; $i++ ) {
			$c = $s[ $i ];
			if ( '\\' === $c && $i + 1 < $len ) {
				$n = $s[ ++$i ];
				if ( 'n' === $n || 'N' === $n ) {
					$out .= "\n";
				} elseif ( ',' === $n || ';' === $n || '\\' === $n ) {
					$out .= $n;
				} else {
					$out .= '\\' . $n;
				}
			} else {
				$out .= $c;
			}
		}
		return $out;
	}

	/**
	 * Resolve a TZID to a DateTimeZone (with Windows TZID fallbacks).
	 * Falls back to UTC and adds a warning when unknown.
	 *
	 * @param string   $tzid
	 * @param string[] $warnings
	 * @return DateTimeZone
	 */
	private static function resolve_tz( $tzid, array &$warnings ) {
		$tzid = trim( $tzid );
		$have = self::$tz_cache;
		if ( isset( $have[ $tzid ] ) ) {
			return $have[ $tzid ];
		}
		$zone = null;
		try {
			$zone = new DateTimeZone( $tzid );
		} catch ( Exception $e ) {
			$zone = null;
		}
		if ( null === $zone && isset( self::$win_tz[ $tzid ] ) ) {
			try {
				$zone = new DateTimeZone( self::$win_tz[ $tzid ] );
			} catch ( Exception $e ) {
				$zone = null;
			}
		}
		if ( null === $zone ) {
			$warnings[] = 'Unknown timezone "' . $tzid . '"; those events fall back to UTC.';
			$zone = new DateTimeZone( 'UTC' );
		}
		self::$tz_cache[ $tzid ] = $zone;
		return $zone;
	}

	/**
	 * Parse a DATE or DATE-TIME property value.
	 *
	 * @param string          $value
	 * @param array           $params
	 * @param DateTimeZone|null $default_tz
	 * @param string[]        $warnings
	 * @return array|null [DateTimeImmutable, bool $is_date_only, DateTimeZone, string $tzid]
	 */
	private static function parse_dt( $value, array $params, $default_tz, array &$warnings ) {
		$value = trim( $value );
		if ( '' === $value ) {
			return null;
		}
		$is_date = ( isset( $params['VALUE'] ) && 'DATE' === strtoupper( $params['VALUE'] ) ) || preg_match( '/^\d{8}$/', $value );
		if ( $is_date ) {
			$dt = DateTimeImmutable::createFromFormat( 'Ymd', $value, new DateTimeZone( 'UTC' ) );
			if ( ! $dt ) {
				$warnings[] = 'Unparseable DATE value "' . $value . '".';
				return null;
			}
			return array( $dt->setTime( 0, 0, 0 ), true, new DateTimeZone( 'UTC' ), 'UTC' );
		}
		if ( 'Z' === substr( $value, -1 ) ) {
			$dt = DateTimeImmutable::createFromFormat( 'Ymd\THis', substr( $value, 0, 15 ), new DateTimeZone( 'UTC' ) );
			if ( ! $dt ) {
				$warnings[] = 'Unparseable DATE-TIME value "' . $value . '".';
				return null;
			}
			return array( $dt, false, new DateTimeZone( 'UTC' ), 'UTC' );
		}
		$tzid = isset( $params['TZID'] ) ? $params['TZID'] : null;
		$zone = null !== $tzid ? self::resolve_tz( $tzid, $warnings ) : ( null !== $default_tz ? $default_tz : new DateTimeZone( 'UTC' ) );
		$dt = DateTimeImmutable::createFromFormat( 'Ymd\THis', $value, $zone );
		if ( ! $dt ) {
			$warnings[] = 'Unparseable DATE-TIME value "' . $value . '".';
			return null;
		}
		// Canonical zone name: also covers TZID fallbacks (unknown or
		// Windows-style names resolve to a real PHP zone).
		return array( $dt, false, $zone, $zone->getName() );
	}

	/**
	 * Parse an ISO 8601 DURATION value (RFC 5545 format).
	 *
	 * @param string $value
	 * @return DateInterval|null
	 */
	private static function parse_duration( $value ) {
		$value = trim( $value );
		if ( ! preg_match( '/^([+-])?P(\d+W)?(\d+D)?(?:T(\d+H)?(\d+M)?(\d+S)?)?$/', $value, $m ) ) {
			return null;
		}
		$spec = 'P';
		$spec .= isset( $m[2] ) ? $m[2] : '';
		$spec .= isset( $m[3] ) ? $m[3] : '';
		$spec .= ( isset( $m[4] ) || isset( $m[5] ) || isset( $m[6] ) ) ? 'T' : '';
		$spec .= isset( $m[4] ) ? $m[4] : '';
		$spec .= isset( $m[5] ) ? $m[5] : '';
		$spec .= isset( $m[6] ) ? $m[6] : '';
		if ( 'PT0S' === $spec ) {
			return new DateInterval( 'PT0S' );
		}
		try {
			$iv = new DateInterval( $spec );
			if ( isset( $m[1] ) && '-' === $m[1] ) {
				$iv->invert = 1;
			}
			return $iv;
		} catch ( Exception $e ) {
			return null;
		}
	}

	/**
	 * Parse an RRULE value into a normalized rule set.
	 *
	 * @param string   $value
	 * @param string[] $warnings
	 * @return array
	 */
	private static function parse_rrule( $value, array &$warnings ) {
		$raw = array();
		foreach ( explode( ';', strtoupper( trim( $value ) ) ) as $part ) {
			$kv = explode( '=', $part, 2 );
			if ( 2 === count( $kv ) && '' !== $kv[1] ) {
				$raw[ $kv[0] ] = $kv[1];
			}
		}
		$rr = array(
			'freq'       => isset( $raw['FREQ'] ) ? $raw['FREQ'] : '',
			'interval'   => isset( $raw['INTERVAL'] ) ? max( 1, (int) $raw['INTERVAL'] ) : 1,
			'count'      => isset( $raw['COUNT'] ) ? (int) $raw['COUNT'] : 0,
			'byday'      => isset( $raw['BYDAY'] ) ? array_map( 'trim', explode( ',', $raw['BYDAY'] ) ) : array(),
			'bymonthday' => isset( $raw['BYMONTHDAY'] ) ? array_map( 'trim', explode( ',', $raw['BYMONTHDAY'] ) ) : array(),
			'bymonth'    => isset( $raw['BYMONTH'] ) ? array_map( 'trim', explode( ',', $raw['BYMONTH'] ) ) : array(),
			'bysetpos'   => isset( $raw['BYSETPOS'] ) ? array_map( 'trim', explode( ',', $raw['BYSETPOS'] ) ) : array(),
			'wkst'       => isset( $raw['WKST'] ) ? $raw['WKST'] : 'MO',
			'until_dt'   => null,
		);
		if ( isset( $raw['UNTIL'] ) ) {
			$u = $raw['UNTIL'];
			$dt = null;
			if ( 8 === strlen( $u ) ) {
				$dt = DateTimeImmutable::createFromFormat( 'Ymd', $u, new DateTimeZone( 'UTC' ) );
				if ( $dt ) {
					$dt = $dt->setTime( 23, 59, 59 );
				}
			} else {
				$dt = DateTimeImmutable::createFromFormat( 'Ymd\THis', rtrim( $u, 'Z' ), new DateTimeZone( 'UTC' ) );
			}
			if ( $dt ) {
				$rr['until_dt'] = $dt;
			} else {
				$warnings[] = 'Could not parse RRULE UNTIL "' . $raw['UNTIL'] . '".';
			}
		}
		return $rr;
	}

	/**
	 * Convert a VEVENT's raw properties into a structured event array.
	 *
	 * @param array            $props
	 * @param DateTimeZone|null $default_tz
	 * @param string[]         $warnings
	 * @return array|null
	 */
	private static function structure_event( array $props, $default_tz, array &$warnings ) {
		$first = array();
	$exdate_props = array();
		foreach ( $props as $p ) {
			if ( 'EXDATE' === $p['name'] ) {
				$exdate_props[] = $p;
				continue;
			}
			if ( ! array_key_exists( $p['name'], $first ) ) {
				$first[ $p['name'] ] = $p;
			}
		}

		$ev = array(
			'uid'                => null,
			'summary'            => '',
			'description'        => '',
			'description_html'   => null,
			'location'           => '',
			'url'                => '',
			'status'             => 'CONFIRMED',
			'all_day'            => false,
			'start'               => null,
			'end'                => null,
			'tz'                 => null,
			'tzid'               => 'UTC',
			'rrule'              => null,
			'exdates'            => array(),
			'recurrence_id'      => null,
			'recurrence_id_ts'   => null,
			'geo'                => null,
			'organizer'          => null,
			'cancelled'          => false,
			'dtstamp_raw'        => '',
		);

		if ( isset( $first['UID'] ) ) {
			$ev['uid'] = trim( $first['UID']['value'] );
		}
		if ( isset( $first['DTSTAMP'] ) ) {
			$ev['dtstamp_raw'] = trim( $first['DTSTAMP']['value'] );
		}
		if ( isset( $first['SUMMARY'] ) ) {
			$ev['summary'] = self::unescape( $first['SUMMARY']['value'] );
		}
		if ( isset( $first['DESCRIPTION'] ) ) {
			$ev['description'] = self::unescape( $first['DESCRIPTION']['value'] );
		}
		if ( isset( $first['X-ALT-DESC'] ) ) {
			$fmt = isset( $first['X-ALT-DESC']['params']['FMTTYPE'] ) ? strtolower( $first['X-ALT-DESC']['params']['FMTTYPE'] ) : 'text/html';
			if ( false !== strpos( $fmt, 'html' ) ) {
				$ev['description_html'] = self::unescape( $first['X-ALT-DESC']['value'] );
			}
		}
		if ( isset( $first['LOCATION'] ) ) {
			$ev['location'] = self::unescape( $first['LOCATION']['value'] );
		}
		if ( isset( $first['URL'] ) ) {
			$ev['url'] = trim( $first['URL']['value'] );
		}
		foreach ( array( 'created_by', 'shared_by' ) as $key ) {
			$property = 'X-EFC-' . strtoupper( str_replace( '_', '-', $key ) );
			$ev[ $key ] = self::unescape( $first[ $property ]['value'] ?? '' );
		}
		$ev['image'] = '';
		foreach ( array( 'IMAGE', 'ATTACH' ) as $prop ) {
			$field = $first[ $prop ] ?? array();
			if ( 'ATTACH' === $prop && 0 !== stripos( $field['params']['FMTTYPE'] ?? '', 'image/' ) ) {
				continue;
			}
			if ( preg_match( '#^https://#i', $field['value'] ?? '' ) ) {
				$ev['image'] = trim( $field['value'] );
				break;
			}
		}
		if ( isset( $first['GEO'] ) ) {
			$parts = explode( ';', trim( $first['GEO']['value'] ) );
			if ( 2 === count( $parts ) && is_numeric( $parts[0] ) && is_numeric( $parts[1] ) ) {
				$ev['geo'] = array( (float) $parts[0], (float) $parts[1] );
			}
		}
		if ( isset( $first['ORGANIZER'] ) ) {
			$p    = $first['ORGANIZER'];
			$name = isset( $p['params']['CN'] ) ? trim( $p['params']['CN'] ) : '';
			$mail = trim( $p['value'] );
			if ( 0 === stripos( $mail, 'mailto:' ) ) {
				$mail = substr( $mail, 7 );
			}
			if ( '' !== $name || '' !== $mail ) {
				$ev['organizer'] = array( 'name' => $name, 'email' => $mail );
			}
		}
		if ( isset( $first['STATUS'] ) ) {
			$ev['status'] = strtoupper( trim( $first['STATUS']['value'] ) );
		}
		if ( 'CANCELLED' === $ev['status'] ) {
			$ev['cancelled'] = true;
		}

		if ( ! isset( $first['DTSTART'] ) ) {
			$warnings[] = 'Skipping an event without DTSTART' . ( $ev['uid'] ? ' (UID "' . $ev['uid'] . '")' : '' ) . '.';
			return null;
		}
		$parsed = self::parse_dt( $first['DTSTART']['value'], $first['DTSTART']['params'], $default_tz, $warnings );
		if ( null === $parsed ) {
			return null;
		}
		list( $ev['start'], $ev['all_day'], $ev['tz'], $ev['tzid'] ) = $parsed;

		if ( isset( $first['DTEND'] ) ) {
			$parsed = self::parse_dt( $first['DTEND']['value'], $first['DTEND']['params'], $default_tz, $warnings );
			if ( null !== $parsed ) {
				$ev['end'] = $parsed[0];
			}
		} elseif ( isset( $first['DURATION'] ) ) {
			$iv = self::parse_duration( $first['DURATION']['value'] );
			if ( null !== $iv ) {
				$ev['end'] = $ev['start']->add( $iv );
			}
		}
		if ( null === $ev['end'] ) {
			$ev['end'] = $ev['all_day'] ? $ev['start']->modify( '+1 day' ) : $ev['start'];
		}

		if ( isset( $first['RRULE'] ) ) {
			$ev['rrule'] = self::parse_rrule( $first['RRULE']['value'], $warnings );
		}

		foreach ( $exdate_props as $p ) {
			foreach ( explode( ',', $p['value'] ) as $v ) {
				$v = trim( $v );
				if ( '' === $v ) {
					continue;
				}
				$parsed = self::parse_dt( $v, $p['params'], $default_tz, $warnings );
				if ( null !== $parsed ) {
					$ev['exdates'][ $parsed[0]->getTimestamp() ] = true;
				}
			}
		}

		if ( isset( $first['RECURRENCE-ID'] ) ) {
			$parsed = self::parse_dt( $first['RECURRENCE-ID']['value'], $first['RECURRENCE-ID']['params'], $ev['tz'], $warnings );
			if ( null === $parsed ) {
				// Never turn a broken override into a replacement for the series.
				return null;
			}
			$ev['recurrence_id']    = $parsed[0];
			$ev['recurrence_id_ts'] = $parsed[0]->getTimestamp();
			if ( isset( $first['RECURRENCE-ID']['params']['RANGE'] ) ) {
				$warnings[] = 'RECURRENCE-ID RANGE=THISANDFUTURE is not supported; importing "' . $ev['summary'] . '" as a single override.';
			}
		}

		if ( isset( $first['RDATE'] ) ) {
			$warnings[] = 'RDATE is not supported; extra dates for "' . $ev['summary'] . '" are ignored.';
		}

		if ( null === $ev['uid'] || '' === $ev['uid'] ) {
			$ev['uid'] = 'no-uid-' . md5( $ev['summary'] . '|' . $ev['start']->getTimestamp() . '|' . $ev['end']->getTimestamp() );
		}

		return $ev;
	}

	/**
	 * Expand an event into slots keyed by the original start timestamp.
	 * COUNT includes dates before the window. Only in-window slots are stored.
	 *
	 * @param array    $base
	 * @param int      $win_s_ts
	 * @param int      $win_e_ts
	 * @param string[] $warnings
	 * @param int      $remaining In-window slots left in the calendar.
	 * @param int      $steps     Expansion steps left, including skipped periods.
	 * @return array
	 */
	private static function expand_series( array $base, $win_s_ts, $win_e_ts, array &$warnings, &$remaining, &$steps ) {
		$start = $base['start'];
		$tz    = $base['tz'];
		$rr    = $base['rrule'];
		$freq  = $rr['freq'] ?? '';
		if ( $rr && ! in_array( $freq, array( 'DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY' ), true ) ) {
			$warnings[] = 'Unsupported RRULE FREQ "' . $freq . '" for "' . $base['summary'] . '"; importing only the first instance.';
			$rr = null;
		}

		$count    = $rr['count'] ?? 0;
		$until_ts = isset( $rr['until_dt'] ) ? min( $win_e_ts, $rr['until_dt']->getTimestamp() ) : $win_e_ts;
		$occs     = array();
		$idx      = 0;

		// All events, including DTSTART and unsupported rules, use this path.
		$push = function ( DateTimeImmutable $dt ) use ( &$idx, &$remaining, $count, $until_ts, $win_s_ts, &$occs ) {
			$ts = $dt->getTimestamp();
			if ( $ts > $until_ts ) {
				return false;
			}
			if ( $ts >= $win_s_ts && ! isset( $occs[ $ts ] ) ) {
				if ( --$remaining < 0 ) {
					return false;
				}
				$occs[ $ts ] = array( 'key_ts' => $ts, 'start' => $dt, 'ov' => null, 'cancelled' => false );
			}
			$idx++;
			return ! $count || $idx < $count;
		};

		$guard = function () use ( &$steps ) {
			return --$steps >= 0;
		};

		if ( $push( $start ) && $rr ) {
			$iv     = $rr['interval'];
			$byday  = $rr['byday'];
			$months = array_unique( self::int_list( $rr['bymonth'] ) );
			switch ( $freq ) {
				case 'DAILY':
					$wdays = $byday ? self::byday_indices( $byday, $warnings ) : array();
					for ( $n = $iv; $guard(); $n += $iv ) {
						$dt = $start->modify( '+' . $n . ' days' );
						$ts = $dt->getTimestamp();
						if ( $ts > $until_ts ) {
							break;
						}
						if ( $wdays && ! in_array( (int) $dt->format( 'w' ), $wdays, true ) ) {
							continue;
						}
						if ( $months && ! in_array( (int) $dt->format( 'n' ), $months, true ) ) {
							continue;
						}
						if ( false === $push( $dt ) ) {
							break;
						}
					}
					break;

				case 'WEEKLY':
					$wkst  = isset( self::WEEKDAYS[ $rr['wkst'] ] ) ? self::WEEKDAYS[ $rr['wkst'] ] : 1;
					$wdays = $byday ? self::byday_indices( $byday, $warnings ) : array( (int) $start->format( 'w' ) );
					$sw    = (int) $start->format( 'w' );
					$week0 = $start->setTime( 0, 0, 0 )->modify( '-' . ( ( $sw - $wkst + 7 ) % 7 ) . ' days' );
					$outer_stop = false;
					for ( $k = 0; ! $outer_stop && $guard(); $k += $iv ) {
						$ws = $week0->modify( '+' . ( $k * 7 ) . ' days' );
						for ( $o = 0; $o < 7; $o++ ) {
							$d = $ws->modify( '+' . $o . ' days' );
							if ( $d->getTimestamp() <= $start->getTimestamp() ) {
								continue;
							}
							$dt = self::at_time( $d, $start, $tz );
							$ts = $dt->getTimestamp();
							if ( $ts > $until_ts ) {
								$outer_stop = true;
								break;
							}
							if ( ! in_array( (int) $dt->format( 'w' ), $wdays, true ) ) {
								continue;
							}
							if ( $months && ! in_array( (int) $dt->format( 'n' ), $months, true ) ) {
								continue;
							}
							if ( false === $push( $dt ) ) {
								$outer_stop = true;
								break;
							}
						}
					}
					break;

				case 'MONTHLY':
				case 'YEARLY':
					$yearly = 'YEARLY' === $freq;
					$first  = $start->modify( 'first day of this month' )->setTime( 0, 0, 0 );
					if ( $yearly ) {
						$first  = $first->setDate( (int) $first->format( 'Y' ), 1, 1 );
						$months = $months ?: array( (int) $start->format( 'n' ) );
						sort( $months );
					}
					$outer_stop = false;
					for ( $k = 0; ! $outer_stop && $guard(); $k += $iv ) {
						// Stop even when filters produce no candidate days in a period.
						$period = $first->modify( '+' . $k . ( $yearly ? ' years' : ' months' ) );
						if ( $period->getTimestamp() > $until_ts ) {
							break;
						}
						$year = (int) $period->format( 'Y' );
						$mset = $yearly ? $months : array( (int) $period->format( 'n' ) );
						foreach ( $mset as $mn ) {
							// A single period may also process many months and day selectors.
							$steps -= count( $byday ) + count( $rr['bymonthday'] ) + count( $rr['bysetpos'] ) + ( $yearly ? 1 : 0 );
							if ( $steps < 0 ) {
								return array();
							}
							$mm = DateTimeImmutable::createFromFormat( 'Y-n-j H:i:s', $year . '-' . $mn . '-01 00:00:00', $tz );
							if ( ! $mm ) {
								continue;
							}
							if ( ! $yearly && $months && ! in_array( (int) $mm->format( 'n' ), $months, true ) ) {
								continue;
							}
							foreach ( self::month_days( $rr, $mm, $start, $warnings ) as $d ) {
								if ( $d->getTimestamp() <= $start->getTimestamp() ) {
									continue;
								}
								$dt = self::at_time( $d, $start, $tz );
								$ts = $dt->getTimestamp();
								if ( $ts > $until_ts ) {
									$outer_stop = true;
									break;
								}
								if ( false === $push( $dt ) ) {
									$outer_stop = true;
									break;
								}
							}
							if ( $outer_stop ) {
								break;
							}
						}
					}
					break;
			}
		}

		return $occs;
	}

	/**
	 * Candidate days (as 00:00 DateTimeImmutable objects) within one month
	 * according to BYMONTHDAY / BYDAY / BYSETPOS, defaulting to the
	 * DTSTART day-of-month.
	 *
	 * @param array    $rr
	 * @param DateTimeImmutable $m0 First day of the month at 00:00 in the event timezone.
	 * @param DateTimeImmutable $start Series DTSTART.
	 * @param string[] $warnings
	 * @return DateTimeImmutable[]
	 */
	private static function month_days( array $rr, DateTimeImmutable $m0, DateTimeImmutable $start, array &$warnings ) {
		$dim   = (int) $m0->format( 't' );
		$mdays = array();
		$bdays = array();

		foreach ( self::int_list( $rr['bymonthday'] ) as $v ) {
			$day = ( $v > 0 ) ? $v : $dim + 1 + $v;
			if ( $day >= 1 && $day <= $dim ) {
				$mdays[ $day ] = true;
			}
		}

		if ( $rr['byday'] ) {
			foreach ( $rr['byday'] as $spec ) {
				$pair = self::split_byday( $spec );
				if ( null === $pair ) {
					$warnings[] = 'Unsupported BYDAY entry "' . $spec . '".';
					continue;
				}
				list( $ord, $wd ) = $pair;
				$wi   = self::WEEKDAYS[ $wd ];
				$first = 1 + ( $wi - (int) $m0->format( 'w' ) + 7 ) % 7;
				$hits  = range( $first, $dim, 7 );
				if ( $ord > 0 ) {
					if ( isset( $hits[ $ord - 1 ] ) ) {
						$bdays[ $hits[ $ord - 1 ] ] = true;
					}
				} elseif ( $ord < 0 ) {
					$i = count( $hits ) + $ord;
					if ( $i >= 0 && $i < count( $hits ) ) {
						$bdays[ $hits[ $i ] ] = true;
					}
				} else {
					foreach ( $hits as $h ) {
						$bdays[ $h ] = true;
					}
				}
			}
		}

		if ( $mdays && $bdays ) {
			$days = array_keys( array_intersect_key( $mdays, $bdays ) );
		} elseif ( $mdays ) {
			$days = array_keys( $mdays );
		} elseif ( $bdays ) {
			$days = array_keys( $bdays );
		} else {
			$d0 = (int) $start->format( 'j' );
			$days = ( $d0 <= $dim ) ? array( $d0 ) : array();
		}

		$setpos = self::int_list( $rr['bysetpos'] );
		if ( $setpos && ( $mdays || $bdays ) ) {
			sort( $days, SORT_NUMERIC );
			$picked = array();
			$n = count( $days );
			foreach ( $setpos as $p ) {
				$i = ( $p > 0 ) ? $p - 1 : $n + $p;
				if ( $i >= 0 && $i < $n ) {
					$picked[ $days[ $i ] ] = true;
				}
			}
			$days = array_keys( $picked );
		}

		sort( $days, SORT_NUMERIC );
		$out = array();
		foreach ( $days as $day ) {
			$out[] = $m0->modify( '+' . ( $day - 1 ) . ' days' );
		}
		return $out;
	}

	/**
	 * Build the flat occurrence payload handed to the importer.
	 *
	 * @param string            $uid
	 * @param array             $src        Event (base or override) supplying the descriptive fields.
	 * @param DateTimeImmutable $start      This occurrence's start.
	 * @param DateTimeImmutable $end        This occurrence's end.
	 * @param int               $key_ts     Stable key timestamp (rid ts for overrides).
	 * @param bool              $standalone True for a non-recurring event that can move by UID.
	 * @param bool              $cancelled
	 * @return array
	 */
	private static function build_payload( $uid, array $src, DateTimeImmutable $start, DateTimeImmutable $end, $key_ts, $standalone, $cancelled ) {
		return array(
			'series'           => $uid,
			'key'              => $uid . '@' . $key_ts,
			'key_ts'           => $key_ts,
			'cancelled'        => $cancelled,
			'standalone'       => $standalone,
			'all_day'          => $src['all_day'],
			'tz'               => $src['tz'],
			'tzid'             => $src['tzid'],
			'start'            => $start,
			'end'              => $end,
			'summary'          => $src['summary'],
			'description'      => $src['description'],
			'description_html' => $src['description_html'],
			'location'         => $src['location'],
			'url'              => $src['url'],
			'image'            => $src['image'] ?? '',
			'created_by'       => $src['created_by'] ?? '',
			'shared_by'        => $src['shared_by'] ?? '',
			'geo'              => $src['geo'],
			'organizer'        => $src['organizer'],
			'status'           => $src['status'],
		);
	}

	/**
	 * Place a candidate date at the series' local time.
	 *
	 * @param DateTimeImmutable $day
	 * @param DateTimeImmutable $proto
	 * @param DateTimeZone      $tz
	 * @return DateTimeImmutable
	 */
	private static function at_time( DateTimeImmutable $day, DateTimeImmutable $proto, DateTimeZone $tz ) {
		return new DateTimeImmutable( $day->format( 'Y-m-d' ) . ' ' . $proto->format( 'H:i:s' ), $tz );
	}

	/**
	 * @param string $spec e.g. "2TU", "-1FR", "MO"
	 * @return array|null [int $ordinal, string $weekday]
	 */
	private static function split_byday( $spec ) {
		if ( preg_match( '/^([+-]?\d+)?(MO|TU|WE|TH|FR|SA|SU)$/', strtoupper( trim( $spec ) ), $m ) ) {
			return array( (int) $m[1], $m[2] );
		}
		return null;
	}

	/**
	 * Plain weekday indices for DAILY/WEEKLY BYDAY filters.
	 *
	 * @param array    $byday
	 * @param string[] $warnings
	 * @return int[]
	 */
	private static function byday_indices( array $byday, array &$warnings ) {
		$out = array();
		foreach ( $byday as $spec ) {
			$pair = self::split_byday( $spec );
			if ( null === $pair ) {
				$warnings[] = 'Unsupported BYDAY entry "' . $spec . '".';
				continue;
			}
			if ( 0 !== $pair[0] ) {
				$warnings[] = 'Ignoring ordinal in BYDAY "' . $spec . '" for this frequency.';
			}
			$out[] = self::WEEKDAYS[ $pair[1] ];
		}
		return array_unique( $out );
	}

	/**
	 * @param array $list
	 * @return int[]
	 */
	private static function int_list( array $list ) {
		$out = array();
		foreach ( $list as $v ) {
			if ( is_numeric( $v ) ) {
				$out[] = (int) $v;
			}
		}
		return $out;
	}

	/**
	 * @param int $ts
	 * @param int $win_s_ts
	 * @param int $win_e_ts
	 * @return bool
	 */
	private static function in_window( $ts, $win_s_ts, $win_e_ts ) {
		return $ts >= $win_s_ts && $ts <= $win_e_ts;
	}
}
