# LibreEvents for WordPress

Two free, open-source WordPress plugins for publishing and syncing events.
Both use an independently implemented RFC 5545 iCalendar parser.

- **LibreEvents ICS Sync for The Events Calendar** adds scheduled feed
  imports and file uploads to an existing installation of The Events Calendar.
- **LibreEvents Calendar** runs on its own. It includes scheduled imports
  and a one-time migration tool for sites moving from The Events Calendar.

| Situation | Install |
|---|---|
| Keep using The Events Calendar | [ICS Sync ZIP](libreevents-ics-sync.zip) |
| Standalone calendar with ICS, website and Facebook sources | [Full Calendar ZIP](libreevents-calendar.zip) |
| Standalone calendar with ICS sources only | [WordPress.org candidate ZIP](distribution/calendar/libreevents-calendar.zip) |

## Install

If you use Event Feed Importer or Event Feed Calendar, follow the
[upgrade instructions](#upgrading-from-event-feed) first. For a fresh install,
go to **Plugins → Add New → Upload Plugin** and activate the ZIP for your setup.

- **ICS Sync** requires WordPress 6.9+, PHP 7.4+ and an active copy of
  [The Events Calendar](https://wordpress.org/plugins/the-events-calendar/).
  See the [ICS Sync guide](libreevents-ics-sync/readme.txt) for supported feeds,
  removal behavior, privacy and file uploads.
- **Calendar** requires WordPress 6.0+ and PHP 7.4+ in either edition. To
  [copy events from The Events Calendar](#migrating-from-the-events-calendar),
  keep The Events Calendar active during migration and use a spare archive slug.

### Upgrading from Event Feed

1. Back up the site and database. Let queued Calendar notifications finish
   first. Deactivation cancels pending mail batches. Deactivate Event Feed Importer or Event
   Feed Calendar. Leave it installed until you verify the migration. Deleting
   it first removes settings and can erase participation records.
2. Upload and activate **LibreEvents ICS Sync 1.0.3** or **LibreEvents
   Calendar 1.5.0**. Each installs in a new folder and migrates saved options
   on activation. Keep The Events Calendar active if you use ICS Sync.
3. Verify saved sources, the next scheduled run and an unchanged reimport.
   Check that existing event IDs and links still work. For Calendar, also
   check subscribers, RSVPs, waiting lists and your theme overrides. Clear
   cached calendar pages. To roll back, restore the backup including the
   database. Reactivating the old code alone cannot undo the migration.

Retest internal feeds that relied on the retired `efi_fetch_allow_private`
or `efc_fetch_allow_private` filters. Both plugins validate remote requests
and redirects through WordPress and limit downloads to 5 MiB.

### Choosing a Calendar edition

Once you use LibreEvents Calendar, both ZIPs share the `libreevents-calendar`
folder. Choose **Replace current with uploaded** to switch editions in place.
Deleting the plugin through WordPress removes its settings, subscribers and
RSVP records.

- Review older corrections under **Keep local values** before the first
  sync. Calendar compares existing events with the last unchanged source
  revision. If the source has changed since the last import, the old event
  key can still identify a changed start on a standalone event. Other
  older edits may need to be checked manually.
- Sites using Facebook or website sources should install the **full Calendar
  ZIP** before the directory listing goes live. Its Update URI prevents
  WordPress.org from offering the ICS-only edition as an automatic update.
  Update the full edition manually.
- The **directory ZIP** pauses non-ICS sources. Their settings, events and
  import history stay in place. Switching back to the full ZIP resumes
  them. Review **Events → Feeds & Import** after switching.
- Enable forecasts explicitly if you want weather and tide data.
- Themes can use the `libreevents_calendar_event_details` filter to show
  who runs an external event. The callback receives the details array and
  the event post ID. Set `attribution` to plain text and return the array.
  Set `cats` to an empty string to omit category links for that event.
  Both changes affect cards and single pages without changing saved terms.

## Google Calendar setup (works with both plugins)

1. Google Calendar → gear → Settings → select the calendar.
2. "Integrate calendar" → **Secret address in iCal format** → copy the URL
   (ends in `basic.ics`).
3. Open **Events → ICS Feeds** for ICS Sync or **Events → Feeds & Import**
   for Calendar. Paste the URL into the feed list.
   - one source per line
   - optional category prefix: `Concerts :: https://.../basic.ics`
   - `webcal://` links are converted automatically.
4. Preview the source, save the settings to start the schedule, then use
   "Run now". The manual run reads saved sources only.

## Calendar sources

Both editions accept iCalendar URLs and local ICS files. Only the full
edition accepts `fb` and `html` sources. Use public pages only when
you have permission to retrieve and republish their events.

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

Website events without stable IDs may be replaced when their title or
date changes. Facebook events with an ID can follow a moved start time.
LibreEvents Calendar keeps previously imported events if a scrape is incomplete.
See the withdrawal rules below.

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
  rewritten. The removal policy is configurable (draft / trash / leave).
- Import window: 30 days back and 12 months ahead by default (settings).
- Each ICS feed or file can contain up to 10,000 `VEVENT` components.
  All series share limits of 5,000 candidate occurrences in the import
  window and 100,000 recurrence steps per parse. Exceeding any limit stops
  that import before it changes events. Split a large feed at the source.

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

## LibreEvents Calendar specifics

- WordPress edits to the title, description, website, dates and times,
  venue, organizer and categories are protected per occurrence. Dates,
  times, time zone and all-day status stay together. This applies to both
  editions, including file reimports. Other fields continue to update.
- In **Event details → Keep local values**, check a field to protect it
  without changing it. Uncheck a field and save to restore it from the
  next successful import, including an unchanged source. Restoring
  categories replaces the whole selection. A subsequent local edit before
  the next import protects the field again.

- Explicit cancellations apply the removal policy immediately. Missing
  events that have already started stay in the archive. A future event
  must be missing from two consecutive complete, nonempty imports within
  the import window before the policy applies. Manual uploads, partial
  results and empty feeds cannot confirm a withdrawal. A source can flag
  incomplete data with `X-EFC-PARTIAL:TRUE` and supply a numeric
  `X-EFC-SNAPSHOT` calendar property so repeated reads of the same
  snapshot count only once. Without it, two complete imports count.

- Fresh installs use the `libreevents_event` post type. Upgraded sites retain
  `ef_event` and the original taxonomies and metadata so events, venues,
  organizers and category assignments keep their IDs.
- Front end: month grid (`/events/`), day lists, upcoming list, single event
  pages, keyword and date search, category/venue/organizer archives.
  Past events expand in place. Load more results without losing the
  current list, or use ordinary page links without JavaScript. The legacy
  shortcode still shows three recent events if there are no upcoming events.
- Subscribe from the archive using Apple Calendar, Google Calendar, Outlook
  or a copied HTTPS link. The full feed lives at the archive path plus
  `calendar.ics` (plain permalinks use `/?libreevents_calendar_ics=1`). Keep the
  archive slug stable after sharing the URL. The feed includes past and
  upcoming public scheduled posts, including manually added events. Each
  entry links back to WordPress for details. It never hands out import URLs.
  Edits keep the same post-based UID. Withdrawn posts drop out of the next
  snapshot. Refresh and removal times depend on the subscribing app.
  The individual event download is a one-time copy.
- Email alerts are off by default. In **Feeds & Import → Email alerts**,
  enabling delivery adds a signup form to the archive. Visitors do not need
  a WordPress account. They have 24 hours to open the confirmation link
  and press the confirmation button. Each alert includes a link to the
  WordPress event and an unsubscribe link. Both actions require JavaScript
  and a button press, so previewing a link alone has no effect.
- Under **Feeds & Import → Actions**, administrators can send a single
  `[TEST]` email to their own WordPress account address, even with alerts off.
  It uses the most recently published public event or the calendar link if
  there are no events. It never signs anyone up or changes the delivery queue.
  WordPress acceptance does not confirm inbox delivery.
- **Events → Subscribers** is limited to administrators with `manage_options`.
  Search confirmed addresses by email, review confirmation dates, or export
  the entire confirmed list as CSV. Search terms are submitted by POST.
  The export includes email and confirmation time with the site UTC offset.
  It contains personal data. Keep it private.
- **Invite a subscriber** sends the same time-limited opt-in email as public
  signup. The recipient must confirm. The **Pending** tab shows expiration
  times and lets you cancel a request, invalidating its link. Removing a
  confirmed subscriber stops further alerts. Both actions require confirmation.
  Existing subscriptions are preserved. Pending requests created only in an
  external object cache before this update cannot be listed, but their links
  remain valid until expiry.
- **Notification history** records the event ID, latest attempt and acceptance
  times, and counts of accepted and failed attempts across batches. The
  recipient count is the number attempted so far. History starts with the
  first event alert after installation, excludes tests and invitations, and
  contains no email addresses. WordPress acceptance does not prove delivery.
- In **Follow events**, choose calendar sync or email. Email defaults to
  each newly published upcoming event. A subscriber can enter their address
  again, select preferences and confirm by email to replace their choices.
  Empty activity selection matches all events. Existing subscribers keep
  their original frequency and scope. The Monday digest covers the next
  seven days from 08:00 site time. Reminders and change notices are separate
  opt-ins. Hourly processing aims for 22–24 hours before the start and skips
  missed windows. The digest and reminders use the WordPress site clock.
- Changes to an upcoming event's details and withdrawals are checked after a
  90-second delay. A withdrawal means the post is no longer publicly listed.
  A feed configured to leave missing events published cannot indicate their
  cancellation. Repeat imports of unchanged events stay silent.
  Each occurrence is independent. Finish bulk imports before enabling alerts.
  WP-Cron processes up to 20 recipients per batch using individual
  `wp_mail` calls. Timing depends on cron and the site's mail transport.
  Failed deliveries are logged by event ID and are not retried automatically.
- Turning alerts off closes signup and invalidates pending confirmations and
  queued delivery. Confirmed addresses stay in non-autoloaded WordPress
  options with the confirmation time until unsubscribe or plugin deletion.
  Every event alert has a personal unsubscribe link. No login is required,
  and unsubscribing works while delivery is off.
- Public signup uses a hidden bot trap. Confirmation emails are limited to
  one per address per 15 minutes for signup and separately per event for
  attendance. The cap of three messages per address in a rolling 24 hours
  is shared across signup, administrator invitations and RSVPs. The site also
  limits requests by IP. The counters use expiring WordPress transients.
  Clearing the transient cache can reset the limits. Purge cached calendar
  pages after upgrading so the signup form includes the new field.
- Use **Feeds & Import** to configure optional activity filters. For example,
  `walks | Walking | hike, walk` matches titles containing either term, or a
  category named Walking, Hike or Walk. The first field is a stable URL key.
  Leave filters blank for an unfiltered calendar. Category badges can be hidden.
- Add a **Regular activities** heading, schedule lines such as
  `Wednesday | 18:00`, and details with links. This information appears in
  the unfiltered list and optionally under one filter key. It never creates
  events or calendar entries. A blank heading hides it. An optional diving
  illustration can accompany the schedule.
- With email enabled, visitors can RSVP to a future public event. The
  confirmation link expires in 24 hours or when the event begins. Keep the
  original email to withdraw. RSVPs are independent of alert subscriptions.
  Facebook events direct visitors to the organizer for registration.
  Administrators see confirmed addresses in the event editor.
  The hourly job removes them 30 days after the event ends or after deletion.
  Disable attendance confirmations and waiting lists together in settings.
- In the editor for an event created in this calendar, check **Waiting list**
  to replace regular RSVPs with a waiting list. The checkbox is off by
  default. Ending a title with **FULLBOOKET** closes regular RSVPs. The
  title alone never opens a waiting list. Other than Facebook events,
  ordinary imports can still accept RSVPs until full. Waiting lists are
  unavailable on all imported, migrated or Facebook-linked events.
- Administrators see separate lists and counts in confirmation order.
  The same privacy, expiry and withdrawal rules cover both lists.
  Changing signup options preserves confirmed entries and withdrawal links.
  Nobody is promoted automatically. A fresh confirmed RSVP replaces that
  visitor's waiting list entry. Old confirmation links only work for the
  signup type currently offered.
- Set the meeting point as decimal latitude and longitude in the event editor
  to override imported ICS GEO. The map covers upcoming locations on the
  current list page. Opening it loads tiles from [OpenStreetMap](https://www.openstreetmap.org/copyright).
  Single event pages have directions and sharing options. Messenger requires
  a compatible app on mobile. Desktop users paste the copied link in Messenger.
  Choose public images in the editor to display a gallery once an event ends.
- When **Forecasts** is enabled, WordPress requests the nearest
  forecast for events within nine days from [MET Norway](https://api.met.no/weatherapi/locationforecast/2.0/documentation)
  and, in the Norwegian region, daily high and low tide predictions from
  [Kartverket](https://vannstand.kartverket.no/tideapi_no.html). Requests use
  rounded public coordinates, the site URL and, for tides, the date. Results
  are cached for an hour. Unavailable data is omitted. Times use the site
  timezone. Requests are off by default, including on upgrade.
  Review your privacy notice before enabling services that handle visitor data.
- Cards and event pages prefer the featured image. ICS IMAGE and image ATTACH
  can supply covers. By default a remote cover loads in the visitor's browser.
  To copy authorized images into the Media Library, configure their HTTPS
  domains, including any redirect destinations. The plugin accepts JPEG,
  PNG and WebP up to 5 MiB and 20 megapixels. Each request attempts up to
  12 downloads. A missing image leaves the date visible in the list.
- With local imports enabled, **Run now** also looks back one year in the ICS
  source. It can enrich existing public events with a matching event URL and
  start time, without creating older events or changing the removal window.
- ICS extensions `X-EFC-CREATED-BY` and `X-EFC-SHARED-BY` supply distinct
  public credits. Only supply names intended for publication. The event
  editor's public credit overrides these values. A dash hides both.
- Administrators see a warning after a failed import or when the most
  recent run is older than two intervals (at least one hour).
- Use `[libreevents_calendar month="2026-12" cat="slug"]` for the grid or
  `[libreevents_list limit="10" days="60" cat="slug"]` for a list.
  Only upgraded sites support the legacy `[event_calendar]`, `[event_list]`
  and `[eventlist]` tags. Update existing pages to avoid shortcode conflicts.
- Widget: "Upcoming Events (LibreEvents Calendar)".
- Manual events: Events → Add Event (meta box with dates/times/all-day/URL).
- Admin columns sortable by start/end date; per-feed status table; log.
- For theme overrides, copy `templates/archive.php` or
  `templates/single-event.php` to `yourtheme/libreevents-calendar/`.
  Reapply customizations from `yourtheme/event-feed-calendar/` to the new templates.
- Styling: `assets/calendar.css` (CSS variables at the top).

### Migrating from The Events Calendar

1. Back up WordPress. In Events → Feeds & Import choose "Copy events now".
   Keep the browser open through the batches of 50. Verify the copied and
   skipped counts against the originals. Ignored events are excluded.
2. Preview an existing scheduled iCalendar source. Select it again under
   Sources, choose the desired interval and save. Run twice to verify that
   unchanged events stay unchanged. Check the next scheduled import.
3. Verify the temporary archive, then set the archive and optional single
   event slugs to the old paths. Deactivate The Events Calendar and check
   the menu, old event links, list, month, day and downloads while signed out.
4. To roll back, deactivate LibreEvents Calendar and reactivate The Events
   Calendar. Refresh permalinks if needed. The original records are preserved.
   Changes made in the replacement do not sync back to the originals.

Limitation: recurring series created with TEC's own recurrence editor
migrate as single events on their first occurrence. If your recurring events
live in Google Calendar anyway, import them from ICS instead - recurrence
will then be expanded properly.

## Testing (how these were verified)

Pure-PHP logic is CLI-tested in `tests/` (no WordPress needed):

```
php tests/parser-test.php   # 120 checks: RFC 5545 parser, recurrence, tz, overrides
php tests/limits-test.php   # feed-wide limits, exceptions and recovery in both plugins
php tests/grid-test.php     # 31 checks: month grid bucketing math
php tests/scraper-test.php  # 70 checks: CSS selectors, date parsing, JSON-LD, Facebook extraction
```

Integration tests write synthetic posts, options and cron entries. Use
fresh disposable WordPress sites with administrator ID 1 for each suite.

For ICS Sync, activate The Events Calendar and LibreEvents ICS Sync with
default settings. The suite intercepts the test feed and runs WordPress's
uninstall routine at the end.

```sh
EFC_TEST_WP=/path/to/disposable/wordpress php tests/importer-test.php
```

To test an upgrade, use a separate, fresh site with Event Feed Calendar 1.4.0
active. Run the first command, activate the LibreEvents Calendar ZIP in
WordPress, then run the second. The test deactivates the old plugin, runs
its uninstall routine and checks the migrated data.

```sh
EFC_TEST_WP=/path/to/disposable/wordpress php tests/calendar-upgrade-test.php prepare
EFC_TEST_WP=/path/to/disposable/wordpress php tests/calendar-upgrade-test.php verify
```

For the other Calendar tests, activate LibreEvents Calendar alone. The migration test
registers a test post type for the legacy records.

```sh
EFC_TEST_WP=/path/to/disposable/wordpress php tests/wordpress-test.php
EFC_TEST_WP=/path/to/disposable/wordpress php tests/calendar-edits-test.php
EFC_TEST_WP=/path/to/disposable/wordpress php tests/alerts-test.php
EFC_TEST_WP=/path/to/disposable/wordpress php tests/hub-test.php
```

It checks event updates, interrupted imports, migration across batches,
schedule recovery, translation, shortcodes and Oslo daylight saving time.
The alerts and hub suites capture mail through `pre_wp_mail` and exercise
signup, confirmation, publication,
batching, unsubscribe, admin permissions, invitations, search, CSV export,
removal and notification history. They remove test subscriptions at the end.
Use the migration checks above to verify the real theme and feed separately.

Run this extra suite on a fresh site with the **directory ZIP** active.
It exercises mixed settings, scheduled imports, previews, private feed URLs
and interrupted downloads with mocked HTTP responses.

```sh
EFC_TEST_WP=/path/to/disposable/wordpress php tests/calendar-directory-test.php
```

See the [WordPress.org guide](docs/wordpress-org.md#libreevents-calendar)
to build and verify both Calendar ZIPs.

## Uninstalling

Deactivating keeps all data. Deleting the plugin removes only its own
options (settings, feed registry, log, subscriptions and notification history). Events, venues and categories stay
in the database.

## License

Copyright © 2026 Henrik Øgård.

LibreEvents Calendar and LibreEvents ICS Sync for The Events Calendar are licensed under the
[GNU General Public License, version 2 or later](LICENSE).

## Files

```
libreevents-ics-sync/         # ICS auto-import into The Events Calendar
  readme.txt                  # directory listing and usage guide
  libreevents-ics-sync.php    # settings page, cron, actions
  uninstall.php               # remove the plugin's settings and scheduled job
  includes/class-ics-parser.php
  includes/class-importer.php # writes tribe_events + TEC meta
libreevents-calendar/         # full standalone calendar
  libreevents-calendar.php    # full edition loader
  includes/class-plugin.php   # activation, cron, settings, source parsing
  includes/class-web-sources.php # full edition website and Facebook imports
  includes/class-post-types.php
  includes/class-alerts.php   # opt-in subscriptions and event mail queue
  includes/class-subscribers.php # subscriber management, CSV and notification history
  includes/class-grid.php     # pure month-grid math (CLI tested)
  includes/class-ics-parser.php
  includes/class-importer.php # source dispatch (ics/fb/html) and event updates
  includes/class-dom.php      # minimal CSS selector engine (CLI tested)
  includes/class-dates.php    # tolerant date parsing (CLI tested)
  includes/class-scraper.php  # JSON-LD + CSS-selector website scraping (CLI tested)
  includes/class-facebook.php # Facebook public event extraction (CLI tested)
  includes/class-calendar.php # queries, display data, markup
  includes/class-shortcodes.php
  includes/class-widget.php
  includes/class-admin.php    # settings, meta box, columns, TEC migrator
  templates/subscribers.php
  templates/archive.php
  templates/single-event.php
  assets/calendar.css
distribution/calendar/        # ICS-only release
  libreevents-calendar.php    # directory loader
  readme.txt                  # WordPress.org listing
  libreevents-calendar.zip    # submission ZIP
  assets/                     # screenshots for SVN
tests/
  fixtures/google-export.ics  # Google-style ICS fixture with VTIMEZONEs
  fixtures/jsonld-site.html    # schema.org Event fixture
  fixtures/custom-site.html    # CSS-selector fixture
  fixtures/facebook-event.html # embedded Facebook Event JSON fixture
  fixtures/facebook-listing.html
  alerts-test.php
  parser-test.php
  limits-test.php
  grid-test.php
  scraper-test.php
```
