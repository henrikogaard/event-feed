# Publishing Event Feed on WordPress.org

Submit **Event Feed Importer** first. Its job is narrow and easy to verify on
a site running The Events Calendar. **Event Feed Calendar** is a separate,
standalone plugin with additional privacy and data-source decisions. Prepare
it in parallel and submit it once the first review closes. WordPress.org
[normally accepts one pending submission per author](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/).

## Prepare each listing

### Event Feed Importer

- Aim for `event-feed-importer`. The [submission form](https://wordpress.org/plugins/developers/add/)
  derives the slug from the plugin name. Move “ICS” from the current name
  into the description to match the existing folder and text domain. Check
  the proposed slug before approval, when it becomes permanent.
- Add a plugin-level `readme.txt` covering setup, scheduled sync, how to
  protect private feed URLs, duplicate handling and what happens when an
  event disappears. Explain that it imports into The Events Calendar.
- Declare [`Requires Plugins: the-events-calendar`](https://make.wordpress.org/core/2024/03/05/introducing-plugin-dependencies-in-wordpress-6-5/)
  and retain the runtime check for missing dependencies. Reconcile the
  advertised WordPress 6.0 minimum with [The Events Calendar](https://wordpress.org/plugins/the-events-calendar/),
  which requires 6.9 as of December 2026. Test the actual combination.

### Event Feed Calendar

- Aim for `event-feed-calendar`. Rewrite [the listing](../event-feed-calendar/readme.txt)
  around the standalone calendar, ICS sync, subscriptions and RSVPs. Add
  screenshots and update the changelog to reflect the current interface.
- Start with ICS for external event feeds in the directory release. The
  [review FAQ](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/)
  flags scraping tools, and [Meta requires permission](https://about.fb.com/news/2021/04/how-we-combat-scraping/)
  for automated Facebook collection. Omit Facebook and generic website
  scraping unless the relevant permissions and directory eligibility are
  clear. Before an upgrade, warn sites using those sources and preserve their
  settings and events. A skipped feed must never trigger event removal.
- Make weather and tide requests opt-in. They currently send coordinates
  and the site URL by default for eligible events. Follow the
  [external service and consent guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/).
  For MET Norway, Kartverket, OpenStreetMap and remote image hosts, explain
  which requests come from the server or the visitor's browser, what triggers
  them, what data they send and how to disable them.
  Link to provider terms and privacy policies. Explain email confirmation,
  unsubscribe, RSVP withdrawal, retention and deletion.

## Check the candidate ZIP

1. Confirm the maintainer's WordPress.org username, monitored email and
   [two-factor authentication](https://make.wordpress.org/plugins/2024/10/01/plugin-check-and-2fa-now-mandatory-for-new-plugin-submissions/).
   Use the account's exact username for [`Contributors`](https://developer.wordpress.org/plugins/wordpress-org/how-your-readme-txt-works/)
   and keep Henrik Øgård as the plugin author.
2. Review [common submission issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/),
   including the short `EFI` and `EFC` prefixes. Preserve existing settings,
   scheduled jobs and event records through any naming changes. Check that
   all bundled assets may be redistributed under GPL-compatible terms.
3. Get approval for a version higher than the last distributed ZIP. Match
   the PHP header, version constant, changelog and `Stable tag`. Set
   `Tested up to` only to a verified version. Build one
   ZIP per plugin with a single slug folder containing its runtime files,
   `readme.txt` and a copy of the root [LICENSE](../LICENSE).
4. Run the [repository tests](../README.md#testing-how-these-were-verified).
   On disposable sites, install the ZIP from scratch and upgrade from the
   previous ZIP. Test the stated minimum and [current stable WordPress](https://wordpress.org/download/releases/).
   Verify activation, duplicate-free reimports, scheduled sync, deactivation
   and uninstall. Test Importer with and without its dependency. Test
   Calendar's subscriptions, RSVP and external-service choices with captured
   mail and synthetic events.
5. Validate the final
   [readme](https://wordpress.org/plugins/developers/readme-validator/) and run
   [Plugin Check](https://wordpress.org/plugins/plugin-check/) on the packaged
   plugin, including runtime checks. Clear submission errors, review warnings
   and record the Git commit, ZIP checksum and test results.

## Submit and publish

1. With approval to submit, upload the verified ZIP through
   [Add your plugin](https://wordpress.org/plugins/developers/add/). Confirm
   the assigned slug immediately. Handle corrections in the same review
   thread and retest each replacement ZIP.
2. After acceptance, prepare the [WordPress.org SVN checkout](https://developer.wordpress.org/plugins/wordpress-org/how-to-use-subversion/)
   with the approved plugin folder's **contents** directly in `trunk/`.
   Keep runtime assets in `trunk/assets/` and listing art in top-level
   `assets/`. Copy trunk to `tags/<version>/` using SVN. Verify the diff
   against the reviewed package. Check that `Stable tag` in both readmes
   matches the tag directory and PHP version header.
3. Get explicit approval to publish before committing to SVN. Complete any
   release confirmation, then verify the public listing, download, author,
   version and upgrade path on a disposable site. Keep development in Git
   and use a new, approved version and SVN tag for each subsequent release.
