<?php
/**
 * CLI tests for LibreEvents_Calendar_Grid (month bucketing logic, no WordPress needed).
 *
 * Run: php tests/grid-test.php
 */

error_reporting( E_ALL );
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

/**
 * Collect which ymd cells received which event titles.
 *
 * @param array $grid Result of LibreEvents_Calendar_Grid::build_month.
 * @return array ymd => list of titles.
 */
function cell_map( array $grid, array $events ) {
	$map = array();
	foreach ( $grid['weeks'] as $week ) {
		foreach ( $week as $cell ) {
			foreach ( $cell['events'] as $idx ) {
				$map[ $cell['ymd'] ][] = $events[ $idx ]['title'];
			}
		}
	}
	return $map;
}

echo "== covered_days ==\n";
check( 'timed single-day',
	array( 'first' => '2026-11-10', 'last' => '2026-11-10' ) === LibreEvents_Calendar_Grid::covered_days( '2026-11-10 14:00:00', '2026-11-10 15:00:00', false ) );
check( 'all-day multi-day spans dates',
	array( 'first' => '2026-11-30', 'last' => '2026-12-02' ) === LibreEvents_Calendar_Grid::covered_days( '2026-11-30 00:00:00', '2026-12-02 23:59:59', true ) );
check( 'midnight end is exclusive',
	array( 'first' => '2026-11-30', 'last' => '2026-11-30' ) === LibreEvents_Calendar_Grid::covered_days( '2026-11-30 22:00:00', '2026-12-01 00:00:00', false ) );
check( 'cross-midnight timed covers two days',
	array( 'first' => '2026-11-30', 'last' => '2026-12-01' ) === LibreEvents_Calendar_Grid::covered_days( '2026-11-30 22:00:00', '2026-12-01 02:00:00', false ) );
check( 'zero-length event covers its day',
	array( 'first' => '2026-11-05', 'last' => '2026-11-05' ) === LibreEvents_Calendar_Grid::covered_days( '2026-11-05 09:00:00', '2026-11-05 09:00:00', false ) );
check( 'all-day same-day',
	array( 'first' => '2026-11-30', 'last' => '2026-11-30' ) === LibreEvents_Calendar_Grid::covered_days( '2026-11-30 00:00:00', '2026-11-30 23:59:59', true ) );

echo "== covers_date ==\n";
check( 'covers mid-day',
	LibreEvents_Calendar_Grid::covers_date( '2026-12-01 08:00:00', '2026-12-01 10:00:00', false, '2026-12-01' ) );
check( 'all-day covers last day',
	LibreEvents_Calendar_Grid::covers_date( '2026-12-01 00:00:00', '2026-12-03 23:59:59', true, '2026-12-03' ) );
check( 'day before start not covered',
	! LibreEvents_Calendar_Grid::covers_date( '2026-12-01 08:00:00', '2026-12-01 10:00:00', false, '2026-11-30' ) );
check( 'midnight end excludes final date',
	! LibreEvents_Calendar_Grid::covers_date( '2026-11-30 22:00:00', '2026-12-01 00:00:00', false, '2026-12-01' ) );

echo "== build_month structure ==\n";
$events = array(
	array( 'title' => 'Board', 's' => '2026-11-10 14:00:00', 'e' => '2026-11-10 15:00:00', 'allday' => false ),
	array( 'title' => 'Spans', 's' => '2026-11-30 00:00:00', 'e' => '2026-12-02 23:59:59', 'allday' => true ),
	array( 'title' => 'LateNight', 's' => '2026-11-30 22:00:00', 'e' => '2026-12-01 02:00:00', 'allday' => false ),
	array( 'title' => 'DecOnly', 's' => '2026-12-05 10:00:00', 'e' => '2026-12-05 12:00:00', 'allday' => false ),
	array( 'title' => 'EarlyNov', 's' => '2026-11-03 09:00:00', 'e' => '2026-11-03 10:00:00', 'allday' => false ),
);

$grid = LibreEvents_Calendar_Grid::build_month( '2026-11', 1, $events );
check( 'valid month accepted', null !== $grid );
if ( $grid ) {
	check( 'week starts on Monday', 'Mon' === $grid['weekdays'][0] );
	check( 'grid begins Mon Oct 26', '2026-10-26' === $grid['weeks'][0][0]['ymd'] );
	check( 'Nov 2026 needs 6 weeks (lead 6, 30 days)', 6 === count( $grid['weeks'] ) );
	check( 'month bounds', '2026-11-01' === $grid['month_start'] && '2026-11-30' === $grid['month_end'] );
	check( 'prev/next links', '2026-10' === $grid['prev'] && '2026-12' === $grid['next'] );
	$first_cell = $grid['weeks'][0][0];
	check( 'leading day is out-of-month', false === $first_cell['in_month'] );
	$map = cell_map( $grid, $events );

	check( 'Nov 10 has Board only', array( 'Board' ) === ( isset( $map['2026-11-10'] ) ? $map['2026-11-10'] : array() ) );
	check( 'Nov 30 has Spans + LateNight (sorted later)',
		isset( $map['2026-11-30'] ) && 2 === count( $map['2026-11-30'] )
		&& in_array( 'Spans', $map['2026-11-30'], true ) && in_array( 'LateNight', $map['2026-11-30'], true ) );
	check( 'all-day spans clamp to month end (no Dec bucket in Nov grid)',
		! isset( $map['2026-12-01'] ) || ! in_array( 'Spans', $map['2026-12-01'], true ) );
	check( 'Dec-only event not bucketed in Nov grid',
		! isset( $map['2026-12-05'] ) );
	check( 'Nov 3 has EarlyNov', isset( $map['2026-11-03'] ) && array( 'EarlyNov' ) === $map['2026-11-03'] );
}

echo "== build_month other layouts ==\n";
$grid_aug = LibreEvents_Calendar_Grid::build_month( '2026-08', 0, array() );
check( 'Aug 2026 (Sunday start, Sat first) accepted', null !== $grid_aug );
if ( $grid_aug ) {
	check( 'Aug grid begins Sun Jul 26', '2026-07-26' === $grid_aug['weeks'][0][0]['ymd'] );
	check( 'weekdays start on Sun', 'Sun' === $grid_aug['weekdays'][0] );
}

$grid_feb = LibreEvents_Calendar_Grid::build_month( '2026-02', 1, array() );
check( 'Feb 2026 accepted', null !== $grid_feb );
if ( $grid_feb ) {
	check( 'Feb 2026 has 5 weeks (lead 6, 28 days)', 5 === count( $grid_feb['weeks'] ) );
	check( 'Feb 2026 starts Jan 26', '2026-01-26' === $grid_feb['weeks'][0][0]['ymd'] );
	check( 'Feb 2026 in-month Feb 1 cell', '2026-02-01' === $grid_feb['weeks'][0][6]['ymd'] );
}

check( 'invalid month rejected (2026-13)', null === LibreEvents_Calendar_Grid::build_month( '2026-13', 1, array() ) );
check( 'invalid month rejected (abc)', null === LibreEvents_Calendar_Grid::build_month( 'abc', 1, array() ) );

echo "\n";
if ( $GLOBALS['fail'] > 0 ) {
	echo "RESULT: {$GLOBALS['fail']} FAILED, {$GLOBALS['pass']} passed\n";
	exit( 1 );
}
echo "RESULT: all {$GLOBALS['pass']} grid checks passed\n";
exit( 0 );
