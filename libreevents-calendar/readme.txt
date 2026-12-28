=== LibreEvents Calendar ===
Tags: calendar, events, ical, import, facebook
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Standalone events calendar with automatic ICS / Google Calendar import and best-effort Facebook + website scraping.

== Description ==

LibreEvents Calendar is a free, open-source events calendar with built-in imports. It runs without another calendar plugin or a subscription.

Features:

* Month grid, day lists, upcoming list, single event pages, category/venue/organizer archives
* Automatic import from ICS sources: Google Calendar (secret iCal address), Outlook, CalDAV share links, webcal URLs, uploaded .ics files
* Supported RFC 5545 recurrence rules include COUNT, UNTIL, BYDAY (incl. ordinals), BYMONTHDAY, BYMONTH, BYSETPOS, WKST, EXDATE, RECURRENCE-ID overrides, cancelled events
* Per-event timezones with correct DST handling, all-day and multi-day events
* Best-effort scraping of public Facebook pages/groups/events and of websites (schema.org JSON-LD automatically, or your own CSS selectors)
* Deduplication by source UID - unchanged events are never rewritten
* Events that disappear from a source become drafts (configurable: draft / trash / leave)
* Shortcodes [libreevents_calendar] and [libreevents_list], an upcoming-events widget, an "Add to calendar" .ics download and schema.org Event markup on event pages
* One-time migrator from The Events Calendar (events, venues, organizers, categories)
* A minimal CSS selector engine and a tolerant date parser are built in - no third-party libraries

This standalone distribution includes website and Facebook sources. Update it with the full ZIP. The WordPress.org edition uses the same plugin folder and pauses non-ICS sources.

Your server contacts configured sources and linked public event pages during previews and imports. Visitors may load remote cover images. You can allow specific hosts for local copies. Forecasts are off by default. Enabling them sends meeting coordinates and a site identifier to MET Norway and Kartverket for weather and tide data. Only import events and images you have permission to publish.

== Installation ==

**Upgrading from Event Feed Calendar?** Back up the site and database. Deactivate the old plugin and leave it installed while you activate LibreEvents Calendar in its new folder. Check saved sources, event links, subscribers and RSVP records. Clear cached pages and update any theme overrides in `yourtheme/libreevents-calendar/`. Existing shortcodes remain available on upgraded sites.

1. Upload the zip via Plugins → Add New → Upload Plugin, then activate.
2. Add sources under Events → Feeds & Import (one per line; optional "Category ::" prefix, type prefixes ics / fb / html).
   Example: `https://calendar.google.com/calendar/ical/…/basic.ics`
3. Test the source, save the settings, then use "Run now" to import saved sources.
4. Show the calendar on the archive page (default /events/) or via the [libreevents_calendar] and [libreevents_list] shortcodes.

WP-Cron drives the schedule; on low-traffic sites trigger it from a system cron as described in the repository README.

== Frequently Asked Questions ==

= What if an ICS feed exceeds the processing limits? =

Each feed or file can contain up to 10,000 VEVENT components. All events in that calendar share limits of 5,000 candidate occurrences in the import window and 100,000 recurrence steps. If any limit is exceeded, the import stops before changing events. Split the calendar into smaller feeds or files and try again.

= Can I correct an imported event? =

Yes. Edit its dates and times, title, description, website, venue, organizer or categories in WordPress. Changes stay local to that occurrence. Other fields keep syncing. Cancellations and removals still follow the source policy.

Under **Keep local values**, check a field to protect its current value. Uncheck it and save to replace it with the source value at the next import, even if the source is unchanged. Restoring categories replaces the entire category selection.

On upgrade, review older edits before the first import. If the source has already changed, the previous version may not have enough information to identify every earlier edit.

= Why does a Facebook source report a login wall? =
Facebook restricts logged-out scraping for many URLs. The plugin only fetches publicly served pages - no login, no cookies, no bot impersonation. When Facebook refuses, use an ICS feed from your own scraper as a normal `ics` source instead.

= Does it import events from The Events Calendar? =
Yes. Keep The Events Calendar active while copying events under Events → Feeds & Import. Verify the copied count and the new archive before deactivating the old plugin. Recurring series built with The Events Calendar's recurrence editor migrate as single events on their first occurrence; re-import those from ICS to expand them fully.

= What happens when an event is deleted from the source? =
By default the imported event becomes a draft (so nothing is lost silently). You can switch that to trash or "leave untouched" in the settings.

= How can I offer a waiting list? =

With email alerts and RSVPs enabled, edit an event created in this WordPress calendar. Check **Waiting list** and save the event. This replaces regular RSVPs, even without a title change. The checkbox is off by default. Ending a title with FULLBOOKET closes regular RSVPs. It never opens a waiting list by itself.

Facebook events direct visitors to the organizer for registration. Other imported and migrated events can still accept ordinary RSVPs unless full. No imported or migrated event can use a waiting list. Existing confirmations and withdrawal links remain valid. Nobody is promoted automatically. A new confirmed RSVP replaces that person's waiting list entry.

Only administrators see the two lists in the event editor. The waiting list follows confirmation order. People can leave either list using their original email. Scheduled cleanup removes both lists after event deletion or 30 days after the event ends.

== Changelog ==

= 1.5.0 =
* Renames Event Feed Calendar to LibreEvents Calendar and migrates settings while preserving existing events and subscriptions.
* Adds `[libreevents_calendar]` and `[libreevents_list]` and prefixes stored settings and actions to prevent conflicts with other plugins.
* Checks recurrence limits across the entire ICS feed before changing events.

= 1.4.0 =
* Protects local corrections to imported events and lets editors return individual fields to the source.

= 1.3.3 =
* Shows the complete date on event cards and omits duplicate venue addresses.
* Allows themes to label external events on cards and event pages.

= 1.3.2 =
* Limits waiting lists to events created in WordPress with the Waiting list option checked.
* Disables local registration for Facebook events. Existing attendees and waiting list members can still withdraw.

= 1.3.1 =
* Adds waiting lists for events marked FULLBOOKET. Existing attendees keep their places and withdrawal links.

= 1.3.0 =
* Adds calendar subscriptions, attendance confirmations, optional email alerts, galleries, search and recurring activity notices.
* Requires explicit opt-in for weather and tides, including on upgrade.
* Uses the WordPress safe HTTP API for sources, retires the efc_fetch_allow_private filter and limits downloads to 5 MiB. Incomplete imports preserve events.
* Keeps website and Facebook sources in this standalone distribution.

= 1.2.1 =
* Hardening: the HTML parser now sets LIBXML_NONET and restores the previous libxml error mode instead of changing global state.
* The Events Calendar import window (backfill/horizon settings) is now honored by the feed import fetch for parity with the standalone plugin.

= 1.2.0 =
* Security: imported URLs, organizer emails and venue addresses are sanitized on write; private/internal addresses are no longer fetched (filterable via `efc_fetch_allow_private`); fixed rewrite flush when changing the events slug.
* UX: "Today" button in the month grid, month filter on the admin events list, a source summary notice when saving settings.
* New: "Add to calendar" .ics download on event pages, schema.org Event JSON-LD on single event pages.

= 1.1.0 =
* Facebook public page/group/event sources, website scraping (schema.org JSON-LD auto mode + custom CSS selectors), tolerant date parsing, custom CSS selector engine.

= 1.0.0 =
* Initial release: events post type, month grid/list/single views, shortcodes, widget, automatic ICS import with full recurrence support, one-time migrator from The Events Calendar.
