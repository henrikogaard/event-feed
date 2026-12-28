<?php
// Run with php tests/limits-test.php, independently of WordPress.
require __DIR__ . '/../libreevents-ics-sync/includes/class-ics-parser.php';
require __DIR__ . '/../libreevents-calendar/includes/class-ics-parser.php';

function limit_event( $uid, $properties = '', $start = '20260101T120000Z' ) {
	return "BEGIN:VEVENT\nUID:$uid\nDTSTART:$start\n$properties\nEND:VEVENT\n";
}

function check_limit_result( $parser, $description, $events, $expected ) {
	$result = $parser::parse(
		"BEGIN:VCALENDAR\nVERSION:2.0\n" . $events . 'END:VCALENDAR',
		array(
			'window_start' => new DateTimeImmutable( '2026-01-01 UTC' ),
			'window_end'   => new DateTimeImmutable( '2034-01-01 UTC' ),
		)
	);
	$ok = null === $expected
		? $parser::ERROR_LIMIT === $result['error'] && $result['truncated'] && array() === $result['occurrences']
		: null === $result['error'] && ! $result['truncated'] && $expected === count( $result['occurrences'] );
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . "$parser $description\n";
	if ( ! $ok ) {
		exit( 1 );
	}
}

foreach ( array( 'LibreEvents_Sync_Parser', 'LibreEvents_Calendar_ICS_Parser' ) as $parser ) {
	// Each series fits on its own. A moved date replaces one slot, even with EXDATE.
	$full = limit_event( 'a', "RRULE:FREQ=DAILY;COUNT=2500\nEXDATE:20260102T120000Z" )
		. limit_event( 'a', 'RECURRENCE-ID:20260102T120000Z', '20260102T130000Z' )
		. limit_event( 'a', 'RECURRENCE-ID:20250101T120000Z' )
		. limit_event( 'b', 'RRULE:FREQ=DAILY;COUNT=2500' );
	check_limit_result( $parser, '5,000 slots with a replacement at capacity', $full, 5000 );
	check_limit_result( $parser, 'a new weekly series exceeds the calendar limit', $full . limit_event( 'c', 'RRULE:FREQ=WEEKLY' ), null );
	check_limit_result( $parser, 'a standalone event also counts', $full . limit_event( 'single' ), null );
	check_limit_result( $parser, 'an unsupported frequency still counts', $full . limit_event( 'hour', 'RRULE:FREQ=HOURLY' ), null );
	check_limit_result( $parser, 'an orphaned override counts', $full . limit_event( 'orphan', 'RECURRENCE-ID:20260601T120000Z' ), null );
	check_limit_result( $parser, 'an extra override counts', $full . limit_event( 'b', 'RECURRENCE-ID:20331201T120000Z' ), null );

	// 10 x 10,000 daily steps before the window. DTSTART is the first of COUNT.
	$history = limit_event( 'visible' );
	for ( $i = 0; $i < 10; $i++ ) {
		$history .= limit_event( "old-$i", 'RRULE:FREQ=DAILY;COUNT=10001', '19980101T120000Z' );
	}
	check_limit_result( $parser, 'exactly 100,000 skipped steps are allowed', $history, 1 );
	check_limit_result( $parser, 'a new series cannot reset the step count', $history . limit_event( 'more', 'RRULE:FREQ=WEEKLY' ), null );

	$sparse = limit_event( 'monthly', 'RRULE:FREQ=MONTHLY;BYMONTH=2;BYMONTHDAY=31', '20260131T120000Z' )
		. limit_event( 'yearly', 'RRULE:FREQ=YEARLY;BYMONTH=2;BYMONTHDAY=31', '20260131T120000Z' );
	check_limit_result( $parser, 'empty months and years stop at the window boundary', $sparse, 2 );
	check_limit_result( $parser, 'too many raw events fail before expansion', str_repeat( limit_event( 'same' ), $parser::MAX_EVENTS + 1 ), null );
	check_limit_result( $parser, 'limits reset for the next calendar', limit_event( 'next' ), 1 );
}
