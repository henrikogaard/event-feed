<?php
/**
 * Pure month-grid math for the calendar view. No WordPress dependencies,
 * so it is unit tested from the CLI (see tests/grid-test.php).
 *
 * Date strings are local wall-clock "Y-m-d H:i:s" values as stored by the
 * importer and the admin meta box:
 *   - timed events:   start = first instant, end = last instant.
 *   - all-day events: start = "Y-m-d 00:00:00", end = "Y-m-d 23:59:59"
 *                     of the last covered day (inclusive display form).
 */

final class LibreEvents_Calendar_Grid {

	/**
	 * Covered day range for an event.
	 *
	 * @param string $s       Start "Y-m-d H:i:s".
	 * @param string $e       End "Y-m-d H:i:s".
	 * @param bool   $all_day
	 * @return array|null { first: "Y-m-d", last: "Y-m-d" }
	 */
	public static function covered_days( $s, $e, $all_day ) {
		if ( strlen( $s ) < 10 || strlen( $e ) < 10 ) {
			return null;
		}
		$first = substr( $s, 0, 10 );
		$last  = substr( $e, 0, 10 );
		if ( ! $all_day && '00:00:00' === substr( $e, 11, 8 ) && $last > $first ) {
			// Ends exactly at midnight: the final day is not covered.
			$dt = DateTimeImmutable::createFromFormat( '!Y-m-d', $last );
			if ( $dt ) {
				$last = $dt->modify( '-1 day' )->format( 'Y-m-d' );
			}
		}
		if ( $last < $first ) {
			return null;
		}
		return array( 'first' => $first, 'last' => $last );
	}

	/**
	 * Whether an event covers a specific date.
	 *
	 * @param string $s
	 * @param string $e
	 * @param bool   $all_day
	 * @param string $ymd
	 * @return bool
	 */
	public static function covers_date( $s, $e, $all_day, $ymd ) {
		$range = self::covered_days( $s, $e, $all_day );
		if ( null === $range ) {
			return false;
		}
		return $ymd >= $range['first'] && $ymd <= $range['last'];
	}

	/**
	 * Build the weeks/cells of a month and bucket events into day cells.
	 *
	 * @param string $ym         "YYYY-MM".
	 * @param int    $week_start 0 = Sunday, 1 = Monday.
	 * @param array  $events     List of event arrays; each must carry
	 *                           's', 'e', 'allday'. Other keys are preserved
	 *                           in the bucketed cell entries.
	 * @return array|null {
	 *     'month', 'month_start', 'month_end', 'prev', 'next',
	 *     'weekdays' => ['Mon', ...] (7 labels),
	 *     'weeks'    => [ [ 'ymd', 'in_month', 'today', 'events' => [] ] * 7 ] * rows
	 * }
	 */
	public static function build_month( $ym, $week_start, array $events ) {
		if ( ! preg_match( '/^(20\d{2})-(0[1-9]|1[0-2])$/', $ym ) ) {
			return null;
		}
		$week_start = (int) $week_start;
		$first = DateTimeImmutable::createFromFormat( '!Y-m-d', $ym . '-01' );
		if ( ! $first ) {
			return null;
		}
		$days_in_month = (int) $first->format( 't' );
		$month_start   = $first->format( 'Y-m-d' );
		$month_end     = $first->modify( '+' . ( $days_in_month - 1 ) . ' days' )->format( 'Y-m-d' );

		// Grid including leading/trailing days of adjacent months.
		$lead = ( (int) $first->format( 'w' ) - $week_start + 7 ) % 7;
		$grid_first = $first->modify( '-' . $lead . ' days' );
		$rows = (int) ceil( ( $lead + $days_in_month ) / 7 );
		$rows = max( $rows, 1 );

		// Bucket events by covered date.
		$buckets = array();
		foreach ( $events as $idx => $ev ) {
			$range = self::covered_days( $ev['s'], $ev['e'], ! empty( $ev['allday'] ) );
			if ( null === $range ) {
				continue;
			}
			$lo = max( $range['first'], $month_start );
			$hi = min( $range['last'], $month_end );
			if ( $lo > $hi ) {
				continue;
			}
			$d = DateTimeImmutable::createFromFormat( '!Y-m-d', $lo );
			$end = DateTimeImmutable::createFromFormat( '!Y-m-d', $hi );
			if ( ! $d || ! $end ) {
				continue;
			}
			while ( $d <= $end ) {
				$buckets[ $d->format( 'Y-m-d' ) ][] = $idx;
				$d = $d->modify( '+1 day' );
			}
		}

		// Weekday header labels starting at $week_start.
		$weekdays = array();
		$names = array( 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' );
		for ( $i = 0; $i < 7; $i++ ) {
			$weekdays[] = $names[ ( $week_start + $i ) % 7 ];
		}

		// Assemble week rows.
		$cursor = $grid_first;
		$weeks = array();
		for ( $r = 0; $r < $rows; $r++ ) {
			$week = array();
			for ( $i = 0; $i < 7; $i++ ) {
				$ymd = $cursor->format( 'Y-m-d' );
				$week[] = array(
					'ymd'      => $ymd,
					'in_month' => ( substr( $ymd, 0, 7 ) === $ym ),
					'events'   => isset( $buckets[ $ymd ] ) ? $buckets[ $ymd ] : array(),
				);
				$cursor = $cursor->modify( '+1 day' );
			}
			$weeks[] = $week;
		}

		return array(
			'month'       => $ym,
			'month_start' => $month_start,
			'month_end'   => $month_end,
			'prev'        => $first->modify( '-1 month' )->format( 'Y-m' ),
			'next'        => $first->modify( '+1 month' )->format( 'Y-m' ),
			'weekdays'    => $weekdays,
			'weeks'       => $weeks,
		);
	}
}
