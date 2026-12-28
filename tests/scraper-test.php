<?php
/**
 * CLI tests for the scraping layers (no WordPress needed):
 *   - LibreEvents_Calendar_DOM     CSS selector engine
 *   - LibreEvents_Calendar_Dates   tolerant date parsing
 *   - LibreEvents_Calendar_Scraper JSON-LD auto mode + custom selector mode
 *   - LibreEvents_Calendar_Facebook embedded event JSON extraction + id discovery
 *
 * Run: php tests/scraper-test.php
 */

error_reporting( E_ALL );
require __DIR__ . '/../libreevents-calendar/includes/class-dom.php';
require __DIR__ . '/../libreevents-calendar/includes/class-dates.php';
require __DIR__ . '/../libreevents-calendar/includes/class-scraper.php';
require __DIR__ . '/../libreevents-calendar/includes/class-facebook.php';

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

function local_fmt( DateTimeImmutable $dt, $tzid ) {
	return $dt->setTimeZone( new DateTimeZone( $tzid ) )->format( 'Y-m-d H:i:s' );
}

function utc_fmt( DateTimeImmutable $dt ) {
	return $dt->setTimeZone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
}

function find_by_summary( array $occs, $summary ) {
	foreach ( $occs as $o ) {
		if ( $o['summary'] === $summary ) {
			return $o;
		}
	}
	return null;
}

$sthlm = new DateTimeZone( 'Europe/Stockholm' );
$utc = new DateTimeZone( 'UTC' );
$now = new DateTimeImmutable( '2026-11-01 12:00:00', $sthlm );

$custom_html = file_get_contents( __DIR__ . '/fixtures/custom-site.html' );
$jsonld_html = file_get_contents( __DIR__ . '/fixtures/jsonld-site.html' );
$fb_event_html = file_get_contents( __DIR__ . '/fixtures/facebook-event.html' );
$fb_listing_html = file_get_contents( __DIR__ . '/fixtures/facebook-listing.html' );

echo "== LibreEvents_Calendar_DOM: selector engine ==\n";
check( '.event selects 3 items', 3 === count( LibreEvents_Calendar_DOM::query( $custom_html, '.event' ) ) );
check( '.event.is-hidden selects 1', 1 === count( LibreEvents_Calendar_DOM::query( $custom_html, '.event.is-hidden' ) ) );
check( '#main .event h3 a (descendants; third h3 has no link)', 2 === count( LibreEvents_Calendar_DOM::query( $custom_html, '#main .event h3 a' ) ) );
check( '.events-list > .event (child combinator)', 3 === count( LibreEvents_Calendar_DOM::query( $custom_html, '.events-list > .event' ) ) );
check( '.event[data-type=concert]', 1 === count( LibreEvents_Calendar_DOM::query( $custom_html, '.event[data-type=concert]' ) ) );
check( '[datetime^=2026] (attr prefix)', 1 === count( LibreEvents_Calendar_DOM::query( $custom_html, '[datetime^=2026]' ) ) );
check( 'a[href$=market] (attr suffix)', 1 === count( LibreEvents_Calendar_DOM::query( $custom_html, 'a[href$=market]' ) ) );
$locs = LibreEvents_Calendar_DOM::query( $custom_html, '.loc' );
check( 'text extraction + entity decoding', ! empty( $locs ) && 'Stortorget, Lund' === LibreEvents_Calendar_DOM::text( $locs[0] ) );
check( 'jsonld fixture .event count', 2 === count( LibreEvents_Calendar_DOM::query( $jsonld_html, '.event' ) ) );
$within = LibreEvents_Calendar_DOM::query( LibreEvents_Calendar_DOM::query( $custom_html, '.events-list' )[0], '.event' );
check( 'context-node query is relative', 3 === count( $within ) );

echo "== LibreEvents_Calendar_Dates: tolerant parsing ==\n";
$d = LibreEvents_Calendar_Dates::parse( '2026-12-12T17:30:00+01:00', $utc );
check( 'ISO with offset -> UTC 16:30', null !== $d && '2026-12-12 16:30:00' === utc_fmt( $d ) );
$d = LibreEvents_Calendar_Dates::parse( '2026-12-12 17:30', $sthlm );
check( 'Y-m-d H:i', null !== $d && '2026-12-12 17:30:00' === local_fmt( $d, 'Europe/Stockholm' ) );
$d = LibreEvents_Calendar_Dates::parse( '12/12/2026 5:30 PM', $sthlm );
check( 'US m/d/Y g:i A', null !== $d && '2026-12-12 17:30:00' === local_fmt( $d, 'Europe/Stockholm' ) );
$d = LibreEvents_Calendar_Dates::parse( '12.12.2026 17:30', $sthlm );
check( 'd.m.Y H:i', null !== $d && '2026-12-12 17:30:00' === local_fmt( $d, 'Europe/Stockholm' ) );
$d = LibreEvents_Calendar_Dates::parse( '14.12.2026', $sthlm );
check( 'd.m.Y date-only', null !== $d && '2026-12-14 00:00:00' === local_fmt( $d, 'Europe/Stockholm' ) );
$d = LibreEvents_Calendar_Dates::parse( 'Sat, 12 Dec 2026 19:00', $sthlm );
check( 'D, j M Y H:i', null !== $d && '2026-12-12 19:00:00' === local_fmt( $d, 'Europe/Stockholm' ) );
$d = LibreEvents_Calendar_Dates::parse( '1765552800', $sthlm );
check( 'unix timestamp', null !== $d && 1765552800 === $d->getTimestamp() );
$d = LibreEvents_Calendar_Dates::parse( 'Dec 12, 7:00 PM', $sthlm, $now );
check( 'year-less "Dec 12, 7:00 PM" -> 2026-12-12', null !== $d && '2026-12-12 19:00:00' === local_fmt( $d, 'Europe/Stockholm' ) );
$d = LibreEvents_Calendar_Dates::parse( 'Jan 5, 7:00 PM', $sthlm, $now );
check( 'year-less "Jan 5" rolls to next year', null !== $d && '2027-01-05 19:00:00' === local_fmt( $d, 'Europe/Stockholm' ) );
check( 'garbage returns null', null === LibreEvents_Calendar_Dates::parse( 'gibberish not a date', $sthlm, $now ) );
check( 'trailing junk rejected', null === LibreEvents_Calendar_Dates::parse( '2026-12-12 17:30 extra junk', $sthlm, $now ) );

echo "== LibreEvents_Calendar_Scraper: JSON-LD auto mode ==\n";
$warnings = array();
$occs = LibreEvents_Calendar_Scraper::parse( $jsonld_html, 'https://example.com/whats-on', array(), array( 'default_tz' => $sthlm, 'now' => $now ), $warnings );
check( '3 events found (Organization and EventVenue excluded)', 3 === count( $occs ) );
$symphony = find_by_summary( $occs, 'Symphony Night' );
check( 'Symphony Night present', null !== $symphony );
if ( $symphony ) {
	check( 'symphony start (offset converted to site tz)', '2026-12-12 19:00:00' === local_fmt( $symphony['start'], 'Europe/Stockholm' ) );
	check( 'symphony end', '2026-12-12 21:30:00' === local_fmt( $symphony['end'], 'Europe/Stockholm' ) );
	check( 'symphony tzid', 'Europe/Stockholm' === $symphony['tzid'] );
	check( 'symphony not all-day', false === $symphony['all_day'] );
	check( 'symphony location name + decoded address', false !== strpos( $symphony['location'], 'Konserthuset' ) && false !== strpos( $symphony['location'], 'Hötorget 8' ) );
	check( 'symphony url kept', 'https://example.com/symphony' === $symphony['url'] );
	check( 'symphony description', 'An evening of strings.' === $symphony['description'] );
}
$poetry = find_by_summary( $occs, 'Poetry Reading' );
check( '@type array handled (Poetry Reading)', null !== $poetry );
if ( $poetry ) {
	check( 'poetry start', '2026-12-14 18:00:00' === local_fmt( $poetry['start'], 'Europe/Stockholm' ) );
	check( 'poetry location name-only', 'Stadsbiblioteket' === $poetry['location'] );
}
$fair = find_by_summary( $occs, 'All-Day Fair' );
check( 'All-Day Fair present', null !== $fair );
if ( $fair ) {
	check( 'fair all-day', true === $fair['all_day'] );
	check( 'fair start midnight', '2026-12-20 00:00:00' === local_fmt( $fair['start'], 'Europe/Stockholm' ) );
	check( 'fair exclusive end (next midnight)', '2026-12-21 00:00:00' === local_fmt( $fair['end'], 'Europe/Stockholm' ) );
}
$series_expected = 'site-' . md5( 'https://example.com/whats-on' );
check( 'series derived from source url', $symphony && $series_expected === $symphony['series'] );

echo "== LibreEvents_Calendar_Scraper: custom selectors ==\n";
$warnings = array();
$config = array(
	'item'        => '.event',
	'title'       => 'h3 a',
	'start'       => '.start@datetime',
	'end'         => '.end',
	'location'    => '.loc',
	'description' => '.desc',
	'link'        => 'h3 a@href',
	'tz'          => 'Europe/Stockholm',
);
$occs = LibreEvents_Calendar_Scraper::parse( $custom_html, 'https://example.com/events/', $config, array( 'default_tz' => $sthlm, 'now' => $now ), $warnings );
check( '2 valid events from custom page', 2 === count( $occs ) );
check( 'broken entry produced a warning', ! empty( $warnings ) );
$market = find_by_summary( $occs, 'Winter Market' );
check( 'Winter Market present', null !== $market );
if ( $market ) {
	check( 'market start from @datetime attr', '2026-12-12 17:30:00' === local_fmt( $market['start'], 'Europe/Stockholm' ) );
	check( 'market end from text', '2026-12-12 20:30:00' === local_fmt( $market['end'], 'Europe/Stockholm' ) );
	check( 'market location', 'Stortorget, Lund' === $market['location'] );
	check( 'market description', 'Glögg and local crafts.' === $market['description'] );
	check( 'root-relative link resolved against origin', 'https://example.com/winter-market' === $market['url'] );
}
$board = find_by_summary( $occs, 'Board Game Day' );
check( 'Board Game Day present', null !== $board );
if ( $board ) {
	check( 'board start d.m.Y text', '2026-12-14 00:00:00' === local_fmt( $board['start'], 'Europe/Stockholm' ) );
	check( 'board end defaults to start', $board['end']->getTimestamp() === $board['start']->getTimestamp() );
	check( 'board relative filename resolved', 'https://example.com/events/board-day.html' === $board['url'] );
}

echo "== LibreEvents_Calendar_Facebook: listing discovery ==\n";
$ids = LibreEvents_Calendar_Facebook::extract_event_ids( $fb_listing_html );
check( 'event ids discovered and deduped', array( '660001', '660002' ) === $ids );
$warnings = array();
$occs = LibreEvents_Calendar_Facebook::parse( $fb_listing_html, array( 'default_tz' => $sthlm, 'now' => $now ), $warnings );
$embedded = find_by_summary( $occs, 'Embedded Happening' );
check( 'embedded event extracted from listing', null !== $embedded );
if ( $embedded ) {
	check( 'embedded key from fb id', 'fbev-660003@1765560000' === $embedded['key'] );
	check( 'embedded series from fb id', 'fbev-660003' === $embedded['series'] );
	check( 'embedded place name', 'Kulturhuset' === $embedded['location'] );
	check( 'embedded event url built', 'https://www.facebook.com/events/660003/' === $embedded['url'] );
}

echo "== LibreEvents_Calendar_Facebook: event page extraction ==\n";
$warnings = array();
$occs = LibreEvents_Calendar_Facebook::parse( $fb_event_html, array( 'default_tz' => $sthlm, 'now' => $now ), $warnings );
check( '2 events extracted (one from JS-wrapped chunk)', 2 === count( $occs ) );
$concert = find_by_summary( $occs, 'Page Concert' );
check( 'Page Concert present', null !== $concert );
if ( $concert ) {
	check( 'concert key', 'fbev-555001@1765552800' === $concert['key'] );
	check( 'concert start localized to default tz', local_fmt( $concert['start'], 'Europe/Stockholm' ) === ( new DateTimeImmutable( '@1765552800' ) )->setTimeZone( $sthlm )->format( 'Y-m-d H:i:s' ) );
	check( 'concert end ts', 1765563600 === $concert['end']->getTimestamp() );
	check( 'concert place', 'Nalen' === $concert['location'] );
	check( 'concert description', 'Live music night.' === $concert['description'] );
	check( 'concert not cancelled', false === $concert['cancelled'] );
	check( 'concert tzid', 'Europe/Stockholm' === $concert['tzid'] );
}
$gig = find_by_summary( $occs, 'JS Wrapped Gig' );
check( 'JS-wrapped event recovered', null !== $gig );
if ( $gig ) {
	check( 'gig key', 'fbev-666002@1765560000' === $gig['key'] );
	check( 'gig place', 'Debaser' === $gig['location'] );
}

echo "== LibreEvents_Calendar_Facebook: login wall behavior ==\n";
$wall = '<html><meta property="og:title" content="Some Page"><body>You must log in to continue.</body></html>';
$warnings = array();
$occs = LibreEvents_Calendar_Facebook::parse( $wall, array( 'default_tz' => $sthlm, 'now' => $now ), $warnings );
check( 'login wall yields no occurrences', 0 === count( $occs ) );
check( 'login wall yields a warning', ! empty( $warnings ) && false !== strpos( $warnings[0], 'login wall' ) );

echo "\n";
if ( $GLOBALS['fail'] > 0 ) {
	echo "RESULT: {$GLOBALS['fail']} FAILED, {$GLOBALS['pass']} passed\n";
	exit( 1 );
}
echo "RESULT: all {$GLOBALS['pass']} scraper checks passed\n";
exit( 0 );
