# Publishing LibreEvents on WordPress.org

**Event Feed Importer** is on hold for corrections. Its proposed replacement
is **LibreEvents ICS Sync for The Events Calendar**. Neither LibreEvents
candidate has been submitted or approved. Wait for the existing review to close
before submitting **LibreEvents Calendar**. WordPress.org
[normally accepts one pending submission per author](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/).

## Prepare each listing

### LibreEvents ICS Sync for The Events Calendar

The [ICS Sync listing](../libreevents-ics-sync/readme.txt) targets
`libreevents-ics-sync`. WordPress 6.9 or later and an active copy of
[The Events Calendar](https://wordpress.org/plugins/the-events-calendar/)
are required. The plugin declares this [dependency](https://make.wordpress.org/core/2024/03/05/introducing-plugin-dependencies-in-wordpress-6-5/)
in its PHP header and checks for the events post type at runtime.

On 21 December 2026, [henrikogaard](https://profiles.wordpress.org/henrikogaard/)
submitted Event Feed Importer 1.0.2 as `event-feed-importer`. The original
ZIP was built from commit `4f3756b` and has SHA-256
`5ee55fa799cbce4ae9c78b8f60398f6715ccba6bd6250302c5c42ba655427fb0`.

On 26 December 2026, the review requested a more distinctive name, longer
prefixes and recurrence limits across each calendar. WordPress.org allows
90 days to address the review.

1. Test the [1.0.3 candidate](../libreevents-ics-sync.zip), including
   [migration from 1.0.2](../README.md#upgrading-from-event-feed).
2. With approval, upload it to the [existing submission](https://wordpress.org/plugins/developers/add/)
   under `henrikogaard`.
3. With permission to send, reply briefly to the original **review email**.
   Explicitly request the permalink change from `event-feed-importer` to
   `libreevents-ics-sync`. Renaming the ZIP and display name alone leaves
   the permalink unchanged. Confirm the slug before approval makes it permanent.

To rebuild the ICS Sync ZIP from the repository root, run the following
command with Python 3.8 or later. It uses an explicit list of runtime files,
includes the root license and prints the SHA-256 checksum. Update the file
list in [the packaging script](../tools/package-importer.py) when adding
runtime files.

```sh
python3 tools/package-importer.py libreevents-ics-sync.zip
```

### LibreEvents Calendar

The [Calendar listing](../distribution/calendar/readme.txt) targets
`libreevents-calendar`. Version 1.5.0 is a candidate and has not been
submitted. It runs without another calendar plugin.

| Package | Intended use |
| --- | --- |
| [Directory ZIP](../distribution/calendar/libreevents-calendar.zip) | Submit this file to WordPress.org after approval. It imports ICS feeds and files. |
| [Full ZIP](../libreevents-calendar.zip) | Use on sites that also need public Facebook or website sources. Distribute separately. |

When upgrading from Event Feed Calendar 1.4.0 or earlier, follow the
[migration guide](../README.md#upgrading-from-event-feed). Once LibreEvents
Calendar is installed, switch editions by replacing it in place. The plugin basename,
post types, options and subscription records stay the same. The directory
loader omits the website and Facebook modules, even if a manual update
leaves old files behind. Administrators see which source types are paused.
The [review FAQ](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/)
explains the directory's concerns about scraping tools.

Use the full 1.5.0 ZIP for sites that depend on website imports. Its
[Update URI header](https://make.wordpress.org/core/2021/06/29/introducing-update-uri-plugin-header-in-wordpress-5-8/)
keeps that edition on manual updates. Confirm that scheduled sources still
run and that switching editions retains subscriptions and event links.

Build from the repository root with Python 3.8 or later. The
[packaging script](../tools/package-calendar.py) checks both loaders and
readmes, includes the root license and prints the SHA-256 of each ZIP.
Keep its file lists current. If the Bokmål translation changes, regenerate
the bundled MO with GNU gettext before packaging.

```sh
python3 tools/package-calendar.py .
python3 tools/package-calendar.py --check .
```

After approval, use the contents of the directory ZIP for SVN `trunk/`.
Copy [the two screenshots](../distribution/calendar/assets/) to the
top-level SVN `assets/` directory. They show sample events rendered by
Calendar. The list uses three CC0 images bundled with Twenty Twenty-Five,
[East Dallas Creek](https://www.rawpixel.com/image/8802688),
[marshland birds](https://www.rawpixel.com/image/8799403) and
[Akaka Falls flora](https://www.rawpixel.com/image/8802845).

#### Event Feed Calendar 1.3.0 verification on 21 December 2026

The packages built from `ee3d4e0` have the following SHA-256 checksums.

| ZIP | SHA-256 |
| --- | --- |
| WordPress.org | `12bff3cfb2e01f31fec1c992dca7092e72f7d44e17b5a19ab681ed09e79b5adf` |
| Full | `cae137529b40c316fc61d9d368881e99bd7273b9e288149c69ca7717a0777156` |

On disposable SQLite sites, 175 integration checks and 23 upgrade checks
passed on each of WordPress 6.0.19 with PHP 7.4 and WordPress 7.2 with PHP
8.3. The upgrade path went from the shipped 1.2.1 ZIP to the directory
edition and back to the full edition. Checks covered source isolation,
event IDs, opt-in forecasts, subscriptions, deactivation and uninstall.
Test data, mail and feed responses were simulated.

Plugin Check 2.2.0 ran 36 checks on the installed directory ZIP, including
the readme and runtime checks. It reported zero errors and 30 warnings.
Fourteen concern event metadata and taxonomy queries. Fourteen concern
direct database reads and caching for subscriber batches, RSVP records
and cleanup. Those reads use prepared queries for option names by prefix.
The last two concern the legacy path constants defined for theme overrides.
Retest before submitting a revised ZIP. WordPress.org assigns the slug
during submission and reviews the plugin separately.

## LibreEvents verification on 28 December 2026

The three ZIPs at `6d41e08` were rebuilt and compared with the packaged files.
Each includes the GPL license. Only the full Calendar ZIP loads website and
Facebook sources.

| Package | SHA-256 |
| --- | --- |
| ICS Sync 1.0.3 | `541cce6731723fd594511d77d7e0e5882fc786863b14e16383a578f458757fcb` |
| Calendar 1.5.0 for WordPress.org | `28d75cd4e3c9aea01e8a708bb975353f203411bd6ce8ddf63be280cd12a34f8a` |
| Full Calendar 1.5.0 | `e36c0dd5a8ff29e72ad927fd165b5414cc45d9aa67c4c4b0306f611f41a40e6c` |

Local tests ran on disposable WordPress sites with SQLite and PHP WebAssembly.
ICS Sync passed on WordPress 6.9 and 7.2 with The Events Calendar 6.18.7.1.
Calendar passed fresh-install and 1.4.0 upgrade checks on WordPress 6.0 and 7.2.
The upgrade preserved event IDs, local edits, venue assignments, subscriptions, RSVP
and waiting list records. On 7.2, the full edition loaded web sources and switching to the
directory edition paused them without dropping their settings. A 1.4.0 archive template rendered
the migrated event in Bokmål. Outgoing test mail was intercepted.

Plugin Check 2.2.0 ran 36 checks including runtime checks on each installed
directory ZIP on WordPress 7.2. Neither package reported errors. ICS Sync
had one warning for the metadata query that recovers a missing event mapping.
Calendar had 31 database warnings for event queries, subscriber lookups and
the upgrade that renames existing options while preserving IDs. One additional
warning concerned the path constants supplied only to old theme overrides.
These aliases let existing sites use their own copied templates. Fresh installs
use the LibreEvents names.

## Check the candidate ZIP

1. Confirm the maintainer's WordPress.org username, monitored email and
   [two-factor authentication](https://make.wordpress.org/plugins/2024/10/01/plugin-check-and-2fa-now-mandatory-for-new-plugin-submissions/).
   Use the account's exact username for [`Contributors`](https://developer.wordpress.org/plugins/wordpress-org/how-your-readme-txt-works/)
   and keep Henrik Øgård as the plugin author.
2. Review [common submission issues](https://developer.wordpress.org/plugins/wordpress-org/common-issues/),
   including legacy identifiers and theme overrides. Preserve existing settings,
   scheduled jobs and event records through any naming changes. Check that
   all bundled assets may be redistributed under GPL-compatible terms.
3. Get approval for a version higher than the last distributed ZIP. Match
   the PHP header, version constant, changelog and `Stable tag`. Set
   `Tested up to` only to a verified version. Build each
   ZIP with a single slug folder containing its runtime files,
   `readme.txt` and a copy of the root [LICENSE](../LICENSE).
4. Run the [repository tests](../README.md#testing-how-these-were-verified).
   On disposable sites, install the ZIP from scratch and upgrade from the
   previous ZIP. Test the stated minimum and [current stable WordPress](https://wordpress.org/download/releases/).
   Verify activation, duplicate-free reimports, scheduled sync, deactivation
   and uninstall. Test ICS Sync with and without its dependency. Test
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
