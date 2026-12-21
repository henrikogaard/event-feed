# Publishing Event Feed on WordPress.org

Submit **Event Feed Importer** first. Its job is narrow and easy to verify on
a site running The Events Calendar. **Event Feed Calendar** is a separate,
standalone plugin with additional privacy and data-source decisions. Prepare
it in parallel and submit it once the first review closes. WordPress.org
[normally accepts one pending submission per author](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/).

## Prepare each listing

### Event Feed Importer

The [Importer listing](../event-feed-importer/readme.txt) targets
`event-feed-importer`. WordPress 6.9 or later and an active copy of
[The Events Calendar](https://wordpress.org/plugins/the-events-calendar/)
are required. The plugin declares this [dependency](https://make.wordpress.org/core/2024/03/05/introducing-plugin-dependencies-in-wordpress-6-5/)
in its PHP header and checks for the events post type at runtime.

On 21 December 2026, [henrikogaard](https://profiles.wordpress.org/henrikogaard/)
submitted version 1.0.2. WordPress.org assigned the initial slug
`event-feed-importer` and the automated scan passed. The submission is
awaiting manual review. Use the [existing submission](https://wordpress.org/plugins/developers/add/)
for any corrections. The slug becomes permanent on approval.

The submitted [ZIP](../event-feed-importer.zip) was built from commit
`4f3756b` and has SHA-256
`5ee55fa799cbce4ae9c78b8f60398f6715ccba6bd6250302c5c42ba655427fb0`.

To rebuild the Importer ZIP from the repository root, run the following
command with Python 3.8 or later. It uses an explicit list of runtime files,
includes the root license and prints the SHA-256 checksum. Update the file
list in [the packaging script](../tools/package-importer.py) when adding
runtime files.

```sh
python3 tools/package-importer.py event-feed-importer.zip
```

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
   including legacy `efi_` identifiers and the short `EFC` prefix. Preserve existing settings,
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
