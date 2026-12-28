<?php
/**
 * CLI test harness for the ICS parser (no WordPress needed).
 * Runs the same suite against both shipped copies of the parser:
 *   - LibreEvents_Sync_Parser (libreevents-ics-sync plugin)
 *   - LibreEvents_Calendar_ICS_Parser (libreevents-calendar plugin)
 *
 * Run: php tests/parser-test.php
 */

error_reporting( E_ALL );
require __DIR__ . '/../libreevents-ics-sync/includes/class-ics-parser.php';
require __DIR__ . '/../libreevents-calendar/includes/class-ics-parser.php';
require __DIR__ . '/../libreevents-calendar/includes/class-grid.php';

$GLOBALS['pass'] = 0;
$GLOBALS['fail'] = 0;

function check( $label, $cond ) {
	if ( $cond ) {
		$GLOBALS['pass']++;
		echo "PASS  {$label}\n";
	} else {
		$GLOBALS['fail']++;
		echo "FAIL  {$label}\n";
	}
}

function series_occurrences( array $occs, $series ) {
	$out = array();
	foreach ( $occs as $o ) {
		if ( $o['series'] === $series ) {
			$out[] = $o;
		}
	}
	usort( $out, function ( $a, $b ) {
		return $a['key_ts'] <=> $b['key_ts'];
	} );
	return $out;
}

function find_summary( array $occs, $series, $summary ) {
	foreach ( $occs as $o ) {
		if ( $o['series'] === $series && $o['summary'] === $summary ) {
			return $o;
		}
	}
	return null;
}

function ts_at( $date_str, $tzid ) {
	return ( new DateTimeImmutable( $date_str, new DateTimeZone( $tzid ) ) )->getTimestamp();
}

function local_fmt( DateTimeImmutable $dt, $tzid ) {
	return $dt->setTimeZone( new DateTimeZone( $tzid ) )->format( 'Y-m-d H:i:s' );
}

function utc_fmt( DateTimeImmutable $dt ) {
	return $dt->setTimeZone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
}

/**
 * Run the full parser suite against one class name.
 *
 * @param string $class Parser class (LibreEvents_Sync_Parser or LibreEvents_Calendar_ICS_Parser).
 * @return int Number of failures in this suite.
 */
function run_parser_suite( $class ) {
	$fail_before = $GLOBALS['fail'];

	$utc_tz = new DateTimeZone( 'UTC' );
	$opts = array(
		'window_start' => new DateTimeImmutable( '2026-11-01 00:00:00', $utc_tz ),
		'window_end'   => new DateTimeImmutable( '2027-06-30 23:59:59', $utc_tz ),
	);

	$fixture = file_get_contents( __DIR__ . '/fixtures/google-export.ics' );
	$res = $class::parse( $fixture, $opts );
	$occs = $res['occurrences'];

	echo "\n===== Parser suite: {$class} =====\n";
	echo "== Fixture parse ==\n";
	check( 'no fatal error', null === $res['error'] );
	check( 'calendar name is "Test Calendar"', 'Test Calendar' === $res['calendar_name'] );
	check( 'no truncation flag', false === $res['truncated'] );
	check( 'total occurrences = 513 (got ' . count( $occs ) . ')', 513 === count( $occs ) );

	// A: weekly team meeting, COUNT=8, one EXDATE, one moved override, one cancelled override.
	$a = series_occurrences( $occs, 'mtg-1@google.com' );
	echo "== Weekly series with override/EXDATE/cancel ==\n";
	check( 'series A count = 7 (got ' . count( $a ) . ')', 7 === count( $a ) );
	check( 'series A cancelled = 1', 1 === count( array_filter( $a, function ( $o ) { return $o['cancelled']; } ) ) );
	$first = $a[0];
	check( 'first occurrence Nov 4 14:00 Stockholm', '2026-11-04 14:00:00' === local_fmt( $first['start'], 'Europe/Stockholm' ) );
	check( 'first occurrence UTC 13:00', '2026-11-04 13:00:00' === utc_fmt( $first['start'] ) );
	check( 'folded DESCRIPTION unfolded', false !== strpos( $first['description'], 'continues here.' ) );
	check( 'escaped \\n in DESCRIPTION', false !== strpos( $first['description'], "Line one.\nLine two" ) );
	$moved = find_summary( $occs, 'mtg-1@google.com', 'Team Meeting (moved)' );
	check( 'moved override exists', null !== $moved );
	if ( $moved ) {
		check( 'moved override starts Nov 19 10:00', '2026-11-19 10:00:00' === local_fmt( $moved['start'], 'Europe/Stockholm' ) );
		check( 'moved override keyed by original Nov 18 slot', 'mtg-1@google.com@' . ts_at( '2026-11-18 14:00', 'Europe/Stockholm' ) === $moved['key'] );
	}
	$cancelled = array_values( array_filter( $a, function ( $o ) { return $o['cancelled']; } ) );
	if ( $cancelled ) {
		$cancelled = $cancelled[0];
		check( 'cancelled override keyed by Dec 2 slot', 'mtg-1@google.com@' . ts_at( '2026-12-02 14:00', 'Europe/Stockholm' ) === $cancelled['key'] );
		check( 'cancelled override is Dec 2 14:00', '2026-12-02 14:00:00' === local_fmt( $cancelled['start'], 'Europe/Stockholm' ) );
	}

	// B: all-day, two days.
	echo "== All-day multi-day ==\n";
	$b = series_occurrences( $occs, 'allday-2@google.com' );
	check( 'all-day count = 1', 1 === count( $b ) );
	if ( $b ) {
		$b = $b[0];
		check( 'flagged all-day', true === $b['all_day'] );
		check( 'starts 2026-12-10', '2026-12-10' === $b['start']->format( 'Y-m-d' ) );
		check( 'ends 2026-12-12 (exclusive)', '2026-12-12' === $b['end']->format( 'Y-m-d' ) );
		check( 'zero time on all-day start', '2026-12-10 00:00:00' === utc_fmt( $b['start'] ) );
	}

	// C: NYC timezone.
	echo "== Foreign timezone ==\n";
	$c = series_occurrences( $occs, 'nyc-3@google.com' );
	check( 'nyc count = 1', 1 === count( $c ) );
	if ( $c ) {
		$c = $c[0];
		check( 'nyc tzid kept', 'America/New_York' === $c['tzid'] );
		check( 'nyc local 18:30', '2026-12-05 18:30:00' === local_fmt( $c['start'], 'America/New_York' ) );
		check( 'nyc utc 23:30 (DST-aware)', '2026-12-05 23:30:00' === utc_fmt( $c['start'] ) );
	}

	// D: monthly 2nd Tuesday, COUNT=6.
	echo "== Monthly BYDAY ordinal ==\n";
	$d = series_occurrences( $occs, 'board-4@google.com' );
	$dates = array();
	foreach ( $d as $o ) {
		$dates[] = local_fmt( $o['start'], 'Europe/Stockholm' );
	}
	$expected_d = array(
		'2026-11-10 09:00:00',
		'2026-12-08 09:00:00',
		'2027-01-12 09:00:00',
		'2027-02-09 09:00:00',
		'2027-03-09 09:00:00',
		'2027-04-13 09:00:00',
	);
	check( '2nd-Tuesday series has 6 occurrences', 6 === count( $d ) );
	check( '2nd-Tuesday dates exact: ' . implode( ', ', $dates ), $expected_d === $dates );

	// E: weekly with UNTIL and multi-value EXDATE.
	echo "== UNTIL + multi EXDATE ==\n";
	$e = series_occurrences( $occs, 'winter-5@google.com' );
	$dates = array();
	foreach ( $e as $o ) {
		$dates[] = local_fmt( $o['start'], 'Europe/Stockholm' );
	}
	$expected_e = array(
		'2026-11-21 10:00:00',
		'2026-12-12 10:00:00',
		'2026-12-19 10:00:00',
		'2026-12-26 10:00:00',
	);
	check( 'until+exdate dates exact (got ' . count( $e ) . ')', $expected_e === $dates );

	// F: UTC values.
	echo "== UTC values ==\n";
	$f = series_occurrences( $occs, 'utc-6@google.com' );
	check( 'utc count = 1', 1 === count( $f ) );
	if ( $f ) {
		$f = $f[0];
		check( 'utc tzid', 'UTC' === $f['tzid'] );
		check( 'utc start', '2026-12-15 12:00:00' === utc_fmt( $f['start'] ) );
	}

	// G: X-ALT-DESC and escaped characters.
	echo "== HTML description / escaping ==\n";
	$g = series_occurrences( $occs, 'xalt-7@google.com' );
	check( 'xalt count = 1', 1 === count( $g ) );
	if ( $g ) {
		$g = $g[0];
		check( 'escaped comma in summary', 'Tea, Talk' === $g['summary'] );
		check( 'html description preferred', null !== $g['description_html'] && false !== strpos( $g['description_html'], '<a href="https://example.com/">' ) );
		check( 'plain description unescaped', false !== strpos( $g['description'], 'Second line' ) );
	}

	// H: location / geo / organizer / url.
	echo "== Location / geo / organizer ==\n";
	$h = series_occurrences( $occs, 'loc-8@google.com' );
	check( 'loc count = 1', 1 === count( $h ) );
	if ( $h ) {
		$h = $h[0];
		check( 'escaped location', 'Kungsgatan 1, Stockholm' === $h['location'] );
		check( 'geo parsed', null !== $h['geo'] && 59.33258 === $h['geo'][0] && 18.0649 === $h['geo'][1] );
		check( 'organizer name from quoted CN', null !== $h['organizer'] && 'Acme Corp, Inc' === $h['organizer']['name'] );
		check( 'organizer email', null !== $h['organizer'] && 'events@acme.example' === $h['organizer']['email'] );
		check( 'url kept', 'https://acme.example/launch' === $h['url'] );
	}

	// I: cancelled standalone event.
	echo "== Cancelled standalone ==\n";
	$i = series_occurrences( $occs, 'cancel-9@google.com' );
	check( 'cancelled event present with flag', 1 === count( $i ) && $i[0]['cancelled'] );

	// J: monthly last Friday via BYSETPOS=-1.
	echo "== BYSETPOS ==\n";
	$j = series_occurrences( $occs, 'lastfriday-10@google.com' );
	$dates = array();
	foreach ( $j as $o ) {
		$dates[] = local_fmt( $o['start'], 'Europe/Stockholm' );
	}
	$expected_j = array(
		'2026-11-27 18:00:00',
		'2026-12-25 18:00:00',
		'2027-01-29 18:00:00',
	);
	check( 'last-Friday dates exact (got ' . count( $j ) . ')', $expected_j === $dates );

	// K: daily COUNT=800 started 2025-06-01 -> 242 in window.
	echo "== Long daily series (COUNT absolute) ==\n";
	$k = series_occurrences( $occs, 'daily-11@google.com' );
	check( 'daily count = 242 (got ' . count( $k ) . ')', 242 === count( $k ) );
	if ( $k ) {
		check( 'first in window Nov 1', '2026-11-01 08:00:00' === local_fmt( $k[0]['start'], 'Europe/Stockholm' ) );
		check( 'last in window Jun 30', '2027-06-30 08:00:00' === local_fmt( $k[ count( $k ) - 1 ]['start'], 'Europe/Stockholm' ) );
	}

	// M: unknown TZID falls back to UTC with a warning.
	echo "== Unknown timezone ==\n";
	$m = series_occurrences( $occs, 'badtz-13@google.com' );
	check( 'badtz count = 1', 1 === count( $m ) );
	if ( $m ) {
		$m = $m[0];
		check( 'badtz falls back to UTC', 'UTC' === $m['tzid'] && '2026-12-20 10:00:00' === utc_fmt( $m['start'] ) );
	}
	$has_tz_warning = false;
	foreach ( $res['warnings'] as $w ) {
		if ( false !== strpos( $w, 'Mars/Phobos' ) ) {
			$has_tz_warning = true;
		}
	}
	check( 'warning emitted for unknown TZID', $has_tz_warning );

	// N: daily since 2000 with huge COUNT.
	echo "== Very long series performance/caps ==\n";
	$n = series_occurrences( $occs, 'daily-14@google.com' );
	check( 'millennium series in-window count = 242 (got ' . count( $n ) . ')', 242 === count( $n ) );
	check( 'not truncated', false === $res['truncated'] );
	if ( $n ) {
		check( 'millennium first Nov 1', '2026-11-01 08:00:00' === local_fmt( $n[0]['start'], 'Europe/Stockholm' ) );
	}

	// O: no DTEND -> zero length.
	echo "== Missing DTEND ==\n";
	$o = series_occurrences( $occs, 'noend-15@google.com' );
	check( 'noend count = 1', 1 === count( $o ) );
	if ( $o ) {
		$o = $o[0];
		check( 'noend end == start', $o['end']->getTimestamp() === $o['start']->getTimestamp() );
	}

	// P: UID-less event gets a synthesized UID.
	echo "== UID-less ==\n";
	$p = null;
	foreach ( $occs as $occ ) {
		if ( 0 === strpos( (string) $occ['series'], 'no-uid-' ) ) {
			$p = $occ;
			break;
		}
	}
	check( 'uid-less event imported with synthesized uid', null !== $p );
	check( 'uid-less summary kept', null !== $p && 'UID-less Event' === $p['summary'] );

	echo "== Robustness ==\n";
	$crlf = str_replace( "\n", "\r\n", $fixture );
	$res_crlf = $class::parse( $crlf, $opts );
	check( 'CRLF input parses identically', 513 === count( $res_crlf['occurrences'] ) );

	$res_empty = $class::parse( '', $opts );
	check( 'empty input rejected', null !== $res_empty['error'] && 0 === count( $res_empty['occurrences'] ) );

	$not_ics = $class::parse( "random text\nnot a calendar", $opts );
	check( 'non-ICS response rejected', null !== $not_ics['error'] );

	$partial = $class::parse( "BEGIN:VCALENDAR\nBEGIN:VEVENT\nEND:VCALENDAR", $opts );
	check( 'incomplete event rejected', null !== $partial['error'] );
	$empty_calendar = $class::parse( "BEGIN:VCALENDAR\nVERSION:2.0\nEND:VCALENDAR", $opts );
	check( 'explicit empty calendar accepted', null === $empty_calendar['error'] && ! $empty_calendar['occurrences'] );

	return $GLOBALS['fail'] - $fail_before;
}

$fail_efi = run_parser_suite( 'LibreEvents_Sync_Parser' );
$fail_efc = run_parser_suite( 'LibreEvents_Calendar_ICS_Parser' );

echo "\n";
if ( $fail_efi > 0 || $fail_efc > 0 ) {
	echo "RESULT: parser suites FAILED (EFI: {$fail_efi}, EFC: {$fail_efc}), {$GLOBALS['pass']} checks passed\n";
	exit( 1 );
}
echo "RESULT: all {$GLOBALS['pass']} parser checks passed across both plugin copies\n";
exit( 0 );
