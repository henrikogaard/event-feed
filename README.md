# Event Feed plugins: clean-room replacement for The Events Calendar + Event Aggregator

Two independent WordPress plugins, built from scratch (no code from The Events
Calendar / Modern Tribe). Both include the same RFC 5545 ICS engine:

- **Event Feed Importer** — for keeping The Events Calendar (free, GPL) and
  replacing only the paid Event Aggregator import service.
- **Event Feed Calendar** — the full clean-room rewrite: a complete standalone
  events calendar *with* the automatic ICS import included, plus a one-time
  migrator from The Events Calendar.

Choose ONE:

| Situation | Install |
|---|---|
| You want to keep using The Events Calendar (it stays free forever) | `event-feed-importer.zip` |
| You want out of the vendor ecosystem entirely | `event-feed-calendar.zip` |

## Install

1. WordPress admin → Plugins → Add New → Upload Plugin → pick the zip →
   Activate.
2. (Feed Calendar only) If The Events Calendar was active, deactivate it
   first only if the "events" URL slug collides, or change the slug under
   Events → Feeds & Import. Then run the migration *before* deactivating.

## Google Calendar setup (works with both plugins)

1. Google Calendar → gear → Settings → select the calendar.
2. "Integrate calendar" → **Secret address in iCal format** → copy the URL
   (ends in `basic.ics`).
3. Paste it into the sources box (Events → Feeds & Import):
   - one source per line;
   - optional category prefix: `Concerts :: https://.../basic.ics`
   - `webcal://` links are converted automatically.
4. Use "Test source" to preview, "Run now" to import once, then Save (the
   schedule starts on save).

## Source types (Event Feed Calendar v1.1+)

Each line in the Sources box is one source. Optional `Category ::` prefix
first, then a type and URL:

```
https://calendar.google.com/calendar/ical/.../basic.ics      # ics (default)
Concerts :: ics https://example.com/concerts.ics
fb https://www.facebook.com/SomePage                          # public page
fb https://www.facebook.com/groups/123456789                  # public group
fb https://www.facebook.com/events/987654321                  # single event
html https://example.com/whats-on                             # auto: schema.org JSON-LD
html https://example.com/list {"item":".event","title":"h3 a","start":".start@datetime","end":".end","location":".loc","description":".desc","link":"a@href","tz":"Europe/Stockholm","all_day":true}
```

- **ics** — any ICS URL (Google secret address, Outlook 365 published
  calendars, Apple/CalDAV share links, or your external Facebook scraper's
  ICS output).
- **fb** — fetches the page/group/event with plain HTTP (no login, no
  cookies, standard user agent) and extracts the event data Facebook embeds
  in publicly served responses. Event links found on the page are followed
  (up to 40 per run, throttled). **Honest expectation:** Facebook actively
  restricts logged-out scraping; some URLs will return a login wall, and
  the plugin reports that clearly instead of guessing. When that happens,
  keep your external scraper's ICS feed as a normal `ics` source — it is
  the reliable path.
- **html** — websites. Automatic mode extracts schema.org JSON-LD Event
  blocks (emitted by most event sites for search engines). For sites
  without JSON-LD, add a trailing JSON config with CSS selectors; a
  `selector@attr` suffix reads an attribute (e.g. `.start@datetime` for
  `<time datetime="...">`). All-day date-only values use exclusive ends.

Dedup: scraped events are keyed by source + title + start, so a changed
date creates a new event and drafts the old one. Events that leave a
scraped page follow the same removal behavior as ICS sources (draft by
default).

## What the importer handles

- Timed, all-day and multi-day events; per-event timezones (DST-correct).
- Recurring events: DAILY/WEEKLY/MONTHLY/YEARLY, INTERVAL, COUNT, UNTIL,
  BYDAY (incl. "2nd Tuesday" / "last Friday" ordinals), BYMONTHDAY,
  BYMONTH, BYSETPOS, WKST.
- Exceptions: EXDATE, moved instances (RECURRENCE-ID), cancelled
  instances and cancelled whole series.
- HTML event descriptions (X-ALT-DESC) with safe tags kept; venues,
  organizers, geo coordinates, event websites, categories.
- Dedup: events are matched per calendar UID; unchanged events are not
  rewritten. Deleted/cancelled events become drafts (configurable: draft /
  trash / leave).
- Import window: 30 days back and 12 months ahead by default (settings).
- Hard caps for pathological feeds (5,000 occurrences per series,
  100,000 expansion steps) with warnings in the log.

Not supported: Meetup/Facebook/Eventbrite (vendor services), OAuth Google
Calendar access (the secret iCal address replaces it), RDATE,
RANGE=THISANDFUTURE.

## Cron

Imports run via WP-Cron on your chosen interval. On low-traffic sites,
trigger it from the system crontab instead (recommended):

```
*/15 * * * * wget -q -O - https://yoursite.example/wp-cron.php?doing_wp_cron >/dev/null 2>&1
```

and add `define( 'DISABLE_WP_CRON', true );` in `wp-config.php` if you like.

## Event Feed Calendar specifics

- Custom post type `ef_event`, taxonomies: event categories, venues,
  organizers (venues/organizers carry address/email/geo as term meta).
- Front end: month grid (`/events/`), day lists, upcoming list, single event
  pages, category/venue/organizer archives.
- Shortcodes: `[event_calendar month="2026-12" cat="slug"]`,
  `[event_list limit="10" days="60" cat="slug"]`.
- Widget: "Upcoming Events (Event Feed Calendar)".
- Manual events: Events → Add Event (meta box with dates/times/all-day/URL).
- Admin columns sortable by start/end date; per-feed status table; log.
- Theme overrides: copy `templates/archive.php` /
  `templates/single-event.php` to `yourtheme/event-feed-calendar/`.
- Styling: `assets/calendar.css` (CSS variables at the top).

### Migrating from The Events Calendar

Events → Feeds & Import → "Copy events now". Copies events, venues,
organizers and categories in batches of 50 (runs in the browser, resumable).
Nothing in TEC is modified or deleted; deactivating TEC afterwards is safe.

Limitation: recurring series created with TEC's own recurrence editor
migrate as single events on their first occurrence. If your recurring events
live in Google Calendar anyway, import them from ICS instead - recurrence
will then be expanded properly.

## Testing (how these were verified)

Pure-PHP logic is CLI-tested in `tests/` (no WordPress needed):

```
php tests/parser-test.php   # 116 checks: RFC 5545 parser, recurrence, tz, overrides
php tests/grid-test.php     # 31 checks: month grid bucketing math
php tests/scraper-test.php  # 70 checks: CSS selectors, date parsing, JSON-LD, Facebook extraction
```

All suites pass (PHP 8.2). The WordPress-facing layers (post writes, admin
screens, templates, live network fetches against Facebook or event sites)
follow documented WP/TEC conventions but were not executed against a live
WordPress install or live Facebook in this environment - run "Test source"
+ "Run now" on staging first.

## Uninstalling

Deactivating keeps all data. Deleting the plugin removes only its own
options (settings, feed registry, log); events, venues and categories stay
in the database.

## Files

```
event-feed-importer/          # ICS auto-import into The Events Calendar
  event-feed-importer.php     # bootstrap: settings page, cron, actions
  includes/class-ics-parser.php
  includes/class-importer.php # writes tribe_events + TEC meta
event-feed-calendar/          # full standalone rewrite
  event-feed-calendar.php     # bootstrap, activation, cron, settings, source parsing
  includes/class-post-types.php
  includes/class-grid.php     # pure month-grid math (CLI tested)
  includes/class-ics-parser.php
  includes/class-importer.php # source dispatch (ics/fb/html) + ef_event writes
  includes/class-dom.php      # minimal CSS selector engine (CLI tested)
  includes/class-dates.php    # tolerant date parsing (CLI tested)
  includes/class-scraper.php  # JSON-LD + CSS-selector website scraping (CLI tested)
  includes/class-facebook.php # Facebook public event extraction (CLI tested)
  includes/class-calendar.php # queries, display data, markup
  includes/class-shortcodes.php
  includes/class-widget.php
  includes/class-admin.php    # settings, meta box, columns, TEC migrator
  templates/archive.php
  templates/single-event.php
  assets/calendar.css
tests/
  fixtures/google-export.ics  # Google-style ICS fixture with VTIMEZONEs
  fixtures/jsonld-site.html    # schema.org Event fixture
  fixtures/custom-site.html    # CSS-selector fixture
  fixtures/facebook-event.html # embedded Facebook Event JSON fixture
  fixtures/facebook-listing.html
  parser-test.php
  grid-test.php
  scraper-test.php
```
