<?php
/**
 * Tolerant date-string parsing for scraped event pages.
 *
 * Pure PHP, no WordPress dependencies - unit tested from the CLI.
 */

final class LibreEvents_Calendar_Dates {

	/** @var string[] Explicit formats that include a year and a time. */
	private static $fmt_year_time = array(
		'Y-m-d H:i:s',
		'Y-m-d H:i',
		'Y-m-d\TH:i:sP',
		'Y-m-d\TH:i:s',
		'Y-m-d\TH:iP',
		'Y-m-d\TH:i',
		'd.m.Y H:i',
		'd.m.Y H:i:s',
		'd/m/Y H:i',
		'm/d/Y g:i A',
		'm/d/Y H:i',
		'n/j/Y g:i A',
		'j M Y, H:i',
		'j M Y H:i',
		'j M Y g:i A',
		'j F Y, H:i',
		'j F Y H:i',
		'j F Y g:i A',
		'D, j M Y H:i',
		'D j M Y H:i',
		'l, j F Y g:i A',
		'l, j F Y H:i',
		'F j, Y g:i A',
		'F j, Y H:i',
		'F jS, Y g:i A',
		'M j, Y g:i A',
		'Y-m-d, H:i',
	);

	/** @var string[] Explicit formats with a year, date only. */
	private static $fmt_year_date = array(
		'Y-m-d',
		'd.m.Y',
		'd/m/Y',
		'm/d/Y',
		'n/j/Y',
		'j M Y',
		'j F Y',
		'D, j M Y',
		'l, j F Y',
		'F j, Y',
		'F jS, Y',
		'M j, Y',
	);

	/** @var string[] Formats without a year but with a time. */
	private static $fmt_no_year_time = array(
		'j M, H:i',
		'j M H:i',
		'j M, g:i A',
		'j M g:i A',
		'j F, H:i',
		'j F H:i',
		'j F, g:i A',
		'j F g:i A',
		'M j, g:i A',
		'M j, H:i',
		'g:i A',
		'H:i',
	);

	/** @var string[] Formats without a year and without a time. */
	private static $fmt_no_year_date = array(
		'j M',
		'j F',
		'M j',
		'j/n',
	);

	/**
	 * Parse a human-written date/time string.
	 *
	 * @param string            $value
	 * @param DateTimeZone      $tz  Timezone for values without an offset.
	 * @param DateTimeImmutable|null $now Reference for year-less values.
	 * @return DateTimeImmutable|null
	 */
	public static function parse( $value, DateTimeZone $tz, DateTimeImmutable $now = null ) {
		$value = trim( (string) $value );
		$value = trim( preg_replace( '/\s+/u', ' ', $value ) );
		if ( '' === $value ) {
			return null;
		}
		if ( null === $now ) {
			$now = new DateTimeImmutable( 'now', $tz );
		} else {
			$now = $now->setTimeZone( $tz );
		}

		// Unix timestamps (seconds or milliseconds).
		if ( preg_match( '/^(\d{10})(?:\.0)?$/', $value, $m ) ) {
			return ( new DateTimeImmutable( '@' . $m[1] ) )->setTimezone( $tz );
		}
		if ( preg_match( '/^(\d{13})$/', $value, $m ) ) {
			return ( new DateTimeImmutable( '@' . (int) ( $m[1] / 1000 ) ) )->setTimezone( $tz );
		}

		// Explicit formats with year.
		foreach ( self::$fmt_year_time as $fmt ) {
			$dt = DateTimeImmutable::createFromFormat( $fmt, $value, $tz );
			if ( $dt instanceof DateTimeImmutable && self::format_roundtrip( $dt, $fmt, $value, $tz ) ) {
				return $dt;
			}
		}
		foreach ( self::$fmt_year_date as $fmt ) {
			$dt = DateTimeImmutable::createFromFormat( '!' . $fmt, $value, $tz );
			if ( $dt instanceof DateTimeImmutable ) {
				return $dt->setTime( 0, 0, 0 );
			}
		}

		// Formats without a year run first: they pick the closest sensible
		// year, which the constructor fallback below cannot do.
		foreach ( self::$fmt_no_year_time as $fmt ) {
			$dt = DateTimeImmutable::createFromFormat( '!' . $fmt . '|', $value, $tz );
			if ( $dt instanceof DateTimeImmutable ) {
				return self::pick_year( $dt, $now );
			}
		}
		foreach ( self::$fmt_no_year_date as $fmt ) {
			$dt = DateTimeImmutable::createFromFormat( '!' . $fmt . '|', $value, $tz );
			if ( $dt instanceof DateTimeImmutable ) {
				return self::pick_year( $dt, $now );
			}
		}

		// ISO 8601 and other constructor-friendly values.
		try {
			$dt = new DateTimeImmutable( $value, $tz );
			// Guard against absurd defaults for things like "gibberish"
			// (constructor throws for those, but stay strict on year).
			if ( $dt instanceof DateTimeImmutable && (int) $dt->format( 'Y' ) >= 1990 ) {
				return $dt;
			}
		} catch ( Exception $e ) {
			// fall through
		}

		// Last resort: strtotime semantics.
		$ts = @strtotime( $value );
		if ( false !== $ts && $ts > 0 ) {
			return ( new DateTimeImmutable( '@' . $ts ) )->setTimezone( $tz );
		}
		return null;
	}

	/**
	 * Guard against partial-match false positives (e.g. "12/12/2026"
	 * parsed by 'd.m.Y' leftovers). Round-trips the parsed value through
	 * the same format; formats with commas are normalized for comparison.
	 *
	 * @param DateTimeImmutable $dt
	 * @param string            $fmt
	 * @param string            $value
	 * @param DateTimeZone      $tz
	 * @return bool
	 */
	private static function format_roundtrip( DateTimeImmutable $dt, $fmt, $value, DateTimeZone $tz ) {
		$rendered = $dt->setTimeZone( $tz )->format( $fmt );
		$norm = function ( $s ) {
			return strtolower( preg_replace( '/[\s,]+/', ' ', trim( $s ) ) );
		};
		return $norm( $rendered ) === $norm( $value );
	}

	/**
	 * Choose the year for a year-less date: the next occurrence of that
	 * day (with a week of grace for events that started days ago).
	 * Rebuilds via setDate so it works no matter which year the format
	 * parser defaulted to.
	 *
	 * @param DateTimeImmutable $dt
	 * @param DateTimeImmutable $now
	 * @return DateTimeImmutable
	 */
	private static function pick_year( DateTimeImmutable $dt, DateTimeImmutable $now ) {
		$grace = $now->modify( '-7 days' );
		$limit = $now->modify( '+18 months' );
		$year_now = (int) $now->format( 'Y' );
		$month = (int) $dt->format( 'n' );
		$day = (int) $dt->format( 'j' );
		$candidates = array();
		for ( $y = $year_now - 1; $y <= $year_now + 2; $y++ ) {
			$dim = (int) ( new DateTimeImmutable( $y . '-' . sprintf( '%02d', $month ) . '-01', $dt->getTimezone() ) )->format( 't' );
			try {
				$candidate = $dt->setDate( $y, $month, min( $day, $dim ) );
			} catch ( Exception $e ) {
				continue;
			}
			if ( $candidate >= $grace && $candidate <= $limit ) {
				$candidates[] = $candidate;
			}
		}
		if ( $candidates ) {
			// Earliest plausible future occurrence wins.
			return min( $candidates );
		}
		return $dt;
	}
}
