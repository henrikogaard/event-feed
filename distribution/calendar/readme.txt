=== LibreEvents Calendar ===
Contributors: henrikogaard
Tags: events, calendar, ics, rsvp, subscriptions
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Publish events in a searchable list and month calendar. Sync iCalendar (ICS) feeds, collect RSVPs and let visitors subscribe to updates.

== Description ==

Bring several calendars together on one WordPress site. Create events by hand, upload an ICS file or schedule imports from calendar feeds. LibreEvents Calendar works without another calendar plugin or an external account.

* Show upcoming and past events, search by keyword or date, and filter by activity. Each event, category, venue and organizer has its own page.
* Import timed, all-day and multi-day events across time zones. Recurring dates become separate events, including rescheduled occurrences.
* Mark meeting points on a map and publish a photo gallery after an event ends.
* Let visitors download one event or follow the whole calendar in their calendar app.
* Offer email alerts for new events or a weekly digest. Subscribers can also request updates, cancellations and 24-hour reminders.
* Collect attendance confirmations separately from alert subscriptions.

Add `[libreevents_calendar]` to a Shortcode block for a month grid or `[libreevents_list limit="5" days="60"]` for up to five events in the next 60 days. Both accept category and venue slugs, for example `[libreevents_calendar cat="concerts"]`.

== Installation ==

**Upgrading from Event Feed Calendar?** Back up the site and database. Deactivate the old plugin and leave it installed while you activate LibreEvents Calendar in its new folder. Check saved sources, event links, subscribers and RSVP records. Clear cached pages and update any theme overrides in `yourtheme/libreevents-calendar/`. Existing shortcodes remain available on upgraded sites.

1. Install and activate LibreEvents Calendar. You can publish events immediately under **Events > Add Event**.
2. To import a calendar, open **Events > Feeds & Import** as an administrator. Paste a direct ICS URL under **Test a source** to preview up to 12 occurrences.
3. Add one URL per line under **Sources**. To assign a category, use a line like `Concerts :: https://example.org/concerts.ics`.
4. Review **Post status** and **Event leaves the feed**. New events are published by default. Choose **Save settings** to start the schedule, then **Run now** to import immediately.
5. Visit the events archive (usually `/events/`). Check the results before enabling email alerts or sharing the calendar link.

For a one-time import, select a local file under **Import an .ics file** and choose **Import file**.

== Frequently Asked Questions ==

= What if an ICS feed exceeds the processing limits? =

Each feed or file can contain up to 10,000 VEVENT components. All events in that calendar share limits of 5,000 candidate occurrences in the import window and 100,000 recurrence steps. If any limit is exceeded, the import stops before changing events. Split the calendar into smaller feeds or files and try again.

= Can I correct an imported event? =

Yes. Edit its dates and times, title, description, website, venue, organizer or categories in WordPress. Changes stay local to that occurrence. Other fields keep syncing. Cancellations and removals still follow the source policy.

Under **Keep local values**, check a field to protect its current value. Uncheck it and save to replace it with the source value at the next import, even if the source is unchanged. Restoring categories replaces the entire category selection.

On upgrade, review older edits before the first import. If the source has already changed, the previous version may not have enough information to identify every earlier edit.

= Which calendar links work? =

Use a direct ICS link that your server can download without an interactive login. The plugin converts `webcal://` links to HTTPS. For Google Calendar, see [Google's iCal address instructions](https://support.google.com/calendar/answer/37648). Keep private links out of screenshots and support requests.

= Can I switch from an installation that imports web pages? =

Back up your site and check **Sources** first. The WordPress.org package imports ICS only. Your events and settings remain in place, but Facebook and website sources stop updating. Replace them with ICS feeds where available. Deleting the plugin through WordPress removes its settings.

= When do events update? =

By default, WordPress checks feeds hourly for events from 30 days ago through the next 12 months. WP-Cron depends on site traffic, so quiet sites can run late. Remote feeds are limited to 5 MiB.

Imports run one way. Events are matched by source, identifier and occurrence. Changing a feed URL or importing the same calendar by file and URL can create duplicates.

= What happens if an event disappears? =

Explicit cancellations take effect immediately. Otherwise, a future event must be missing from two consecutive complete, nonempty feed imports within the import window. File uploads never remove missing events. Events that have started stay in the archive if missing.

The default action moves the event to draft. You can choose to trash it or leave it untouched.

= How do calendar subscriptions work? =

**Follow events** offers a public ICS feed of past and upcoming events. Private import URLs stay in WordPress. Keep the archive address stable once you share it. Each calendar app decides when to refresh. **Add to calendar** downloads a one-time copy of one event.

= How do visitors confirm or cancel? =

Enable email alerts under **Feeds & Import** to offer signups and RSVPs. You can disable RSVPs and waiting lists together. Visitors follow an email link and press a button within 24 hours to confirm. Both lists close at the event start. Each alert includes an unsubscribe link. Attendees can withdraw using their original RSVP email. These actions require JavaScript.

= Can I migrate from The Events Calendar? =

Back up your site, choose an unused archive slug and keep The Events Calendar active. Select **Copy events now** under **Feeds & Import**. Verify the copy before deactivating the old plugin. Originals stay intact. For series created in its recurrence editor, only the first occurrence is copied. Use an ICS feed for those series.

== Screenshots ==

1. Upcoming events, search and calendar subscriptions in list view.
2. Month view with calendar navigation.

== External services ==

= Calendar feeds and images =

On preview, manual import or scheduled import, WordPress sends the feed provider the requested URL (including any access token), server IP address and HTTP headers. Requests may follow redirects. Remove the URL and save settings to stop scheduled requests.

If a feed supplies a remote cover and the event has no featured image or local copy, the visitor's browser loads it from the image host. That host receives the visitor's IP address, image URL and browser headers, which may include the referring page. Set a featured image to override the cover.

To copy covers into the Media Library during import, list authorized HTTPS domains under **Local cover imports**, including any redirect destinations. Those hosts receive the image URL, server IP address and request headers. Leave the field empty to disable copying. Review your chosen providers' terms and privacy policies before importing.

= Weather and tides =

Forecasts are off by default. If enabled in **Feeds & Import**, viewing an event starting in the next nine days can trigger server requests to MET Norway for weather and, in the Norwegian region, to Kartverket for tides. Both receive the meeting point rounded to four decimal places, server IP address, plugin version and site URL. Kartverket also receives the date range. Results are cached for one hour.

* MET Norway provides weather data under its [API terms](https://docs.api.met.no/doc/TermsOfService.html). See its [privacy policy](https://www.met.no/en/About-us/privacy).
* The Norwegian Mapping Authority, Hydrographic Service (Kartverket) provides [tide data](https://www.kartverket.no/en/api-and-data/tides-and-water-level-data) under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). See its [privacy policy](https://www.kartverket.no/en/about-kartverket/data-protection-policy).

= Maps, subscriptions and sharing =

When visitors open the map, their browser requests tiles for the visible area from OpenStreetMap. A location link sends coordinates to OpenStreetMap or a place name, address or coordinates to Google Maps. External websites receive the visitor's IP address and browser headers, which may include the referring page.

* OpenStreetMap provides the map tiles. See its [terms](https://osmfoundation.org/wiki/Terms_of_Use), [tile usage policy](https://operations.osmfoundation.org/policies/tiles/) and [privacy policy](https://osmfoundation.org/wiki/Privacy_Policy).
* Google provides [Maps](https://www.google.com/help/terms_maps/) and Calendar. See [Google's terms](https://policies.google.com/terms) and [privacy policy](https://policies.google.com/privacy).

Choosing a subscription link passes the public calendar URL to Google Calendar, Outlook or the visitor's calendar app. Outlook also receives the site name. The chosen service can periodically fetch public events until the visitor unsubscribes in the app.

* See [Microsoft's terms](https://www.microsoft.com/en-us/servicesagreement/) and [privacy statement](https://privacy.microsoft.com/en-us/privacystatement) for Outlook.
* The Apple Calendar link opens the device's calendar app. If using iCloud, see [Apple's terms](https://www.apple.com/legal/internet-services/icloud/) and [privacy policy](https://www.apple.com/legal/privacy/).

Choosing WhatsApp or Messenger passes the event link to the selected app. On desktop, visitors paste the copied link in Messenger. Facebook links open the original event when selected.

* See [WhatsApp's terms](https://www.whatsapp.com/legal/terms-of-service) and [privacy policy](https://www.whatsapp.com/legal/privacy-policy).
* See [Meta's terms](https://www.facebook.com/terms.php) and [privacy policy](https://www.facebook.com/privacy/policy/) for Facebook and Messenger.

== Privacy and data retention ==

Import only material you have permission to publish. Check organizer contacts, addresses, coordinates and images. Venues and organizers can be public even when events are drafts. WordPress stores feed URLs, settings, import history and a rolling log of up to 60 entries.

Email alerts are off by default. WordPress uses your site's mail service to send confirmations, invitations, test messages and alerts. The service receives recipient addresses and message contents. Review its policies and update your site's privacy notice before enabling email.

Administrators can manage and export subscribers under **Events > Subscribers**. WordPress keeps confirmed addresses, preferences and confirmation times until unsubscribe or administrator removal, even if alerts are turned off. To limit requests, the plugin keeps hashed IP addresses for 15 minutes and hashed email addresses for up to 24 hours.

Deactivation stops scheduled tasks and keeps data. Deleting the plugin removes settings, import logs, subscriptions, attendance records, waiting lists and notification history. Events, their metadata, categories, venues, organizers and copied images remain on the site.

== Waiting lists ==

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
* Introduces the ICS-only WordPress.org package with list and month views, calendar subscriptions, optional email alerts and RSVPs.
* Adds activity filters, meeting points, maps, galleries and optional weather and tide information.
* Keeps missing future events until two complete imports confirm their absence.

== Upgrade Notice ==

= 1.5.0 =
Back up your site and deactivate Event Feed Calendar before installing LibreEvents Calendar. Check the migration before removing the old plugin. This edition imports ICS only.

= 1.4.0 =
Back up your site before switching. This package imports ICS only. Existing settings and events remain in place, but Facebook and website sources stop updating. Clear cached calendar pages after upgrading. Enable waiting lists individually on eligible events.
