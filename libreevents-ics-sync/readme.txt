=== LibreEvents ICS Sync for The Events Calendar ===
Contributors: henrikogaard
Tags: events, calendar, ics, icalendar, import
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import iCalendar (ICS) feeds into The Events Calendar on a schedule, or upload a file once. Preview events before importing.

== Description ==

Keep an existing WordPress events calendar up to date from one or more ICS feeds. LibreEvents ICS Sync adds an **ICS Feeds** page to [The Events Calendar](https://wordpress.org/plugins/the-events-calendar/), which displays and manages the imported events.

* Check feeds every 15 minutes to once a day. The default is hourly.
* Choose how far back and ahead to import. The default window covers the past 30 days and the next 12 months.
* Import timed and all-day events, including recurring dates, exceptions and rescheduled occurrences. Each occurrence becomes a separate event.
* Assign a category per feed and choose whether new events are published, saved as drafts or sent for review.
* Check **Feed status** for the last import and **Log** for warnings.

Imports run one way. Edits in WordPress stay on your site. If an event changes in the source calendar, the next import can overwrite local edits to imported fields.

== Installation ==

**Upgrading from Event Feed Importer?** Back up your site and database. Deactivate Event Feed Importer and keep The Events Calendar active. Leave the old importer installed until you have activated LibreEvents ICS Sync and checked your saved feeds, next scheduled run and existing events.

1. Install and activate [The Events Calendar](https://wordpress.org/plugins/the-events-calendar/).
2. Install and activate LibreEvents ICS Sync for The Events Calendar. Open **Events > ICS Feeds** as an administrator.
3. Paste an iCalendar URL into **Test a feed** and select **Test (import nothing)** to preview the first 12 occurrences in the saved import window.
4. Add the URL to **Feed URLs**, one feed per line. To assign a category, use a line like `Concerts :: https://example.org/concerts.ics`.
5. Review **Post status** and **Event leaves the feed** before choosing **Save settings**. Saving starts the schedule. Select **Run now** to import all saved feeds immediately.

For a one-time import, choose an ICS file under **Import an .ics file** and select **Import file**. The file size limit is 2 MiB. Remote feeds can be up to 5 MiB.

== Frequently Asked Questions ==

= What if an ICS feed exceeds the processing limits? =

Each feed or file can contain up to 10,000 VEVENT components. All events in that calendar share limits of 5,000 candidate occurrences in the import window and 100,000 recurrence steps. If any limit is exceeded, the import stops before changing events. Split the calendar into smaller feeds or files and try again.

= How does the importer match existing events? =

It uses the feed URL, event identifier (UID) and occurrence details. It skips unchanged events. Switching to a different URL or importing the same calendar by both URL and file can create duplicates.

= What happens if an event disappears? =

By default, an explicit cancellation or a missing event within the import window moves the event to draft. You can choose to trash it or leave it untouched. A valid, empty calendar counts as a successful import and can affect every event in that feed's window.

Failed downloads and incomplete imports keep missing events. Uploading a file or removing a URL from settings also leaves absent events in place.

= Why has my scheduled import not run yet? =

WordPress checks scheduled tasks on page loads. On a quiet site, the next import may run late. Check **Feed status** for the next run, or ask your host to run WP-Cron regularly.

= Which calendar links work? =

Use a direct ICS feed that your server can download without an interactive login. The importer converts `webcal://` links to HTTPS. For Google Calendar, follow [Google's iCal address instructions](https://support.google.com/calendar/answer/37648). Keep private calendar links out of screenshots and support requests.

== External services ==

When you test a URL, select **Run now** or schedule imports, WordPress requests calendar data from the feed provider. The provider receives the requested URL, including any access token, the server's IP address and HTTP request headers. The provider may redirect the request to another host. Remove the URL and save settings to stop scheduled requests to that feed.

Your choice of feed determines which provider receives these requests. For Google Calendar feeds, see [Google's Terms of Service](https://policies.google.com/terms) and [Privacy Policy](https://policies.google.com/privacy). A local file import needs no feed provider.

== Privacy and data retention ==

Only import data you have permission to publish. New events are published by default. New venue and organizer records can be public even if you import events as drafts. Check locations and organizer email addresses before importing.

WordPress stores saved feed URLs, import settings, event identifiers and a rolling log of up to 60 entries in its database. Site administrators can view private URLs in settings and clear the log. Deactivation stops scheduled imports and keeps settings. Deleting the plugin removes its settings, feed registry and log. Imported events, their metadata, venues, organizers and categories remain on the site.

== Changelog ==

= 1.0.3 =
* Rename Event Feed Importer to LibreEvents ICS Sync for The Events Calendar.
* Migrate settings and import history to the new plugin without duplicating existing events.
* Check recurrence limits across the whole ICS feed before importing or removing events.

= 1.0.2 =
* Declare The Events Calendar as a dependency and use the saved import window for previews.
* Check feed downloads and redirects through WordPress, limit downloads to 5 MiB and keep private feed links out of import reports.
* Keep missing events during incomplete imports, update moved events in place and correct UTC times for all-day events.

= 1.0.1 =
* Applied the configured import window to feeds, restricted requests to private addresses and sanitized imported event links, organizer emails and venue addresses.

= 1.0.0 =
* Added scheduled feed imports and one-time ICS uploads for The Events Calendar.
