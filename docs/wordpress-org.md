# Publishing Event Feed on WordPress.org

**Event Feed Importer** is awaiting manual review. **Event Feed Calendar**
is a separate standalone plugin. Wait for the Importer review to close
before submitting Calendar. WordPress.org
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

The [Calendar listing](../distribution/calendar/readme.txt) targets
`event-feed-calendar`. Version 1.3.1 is a candidate and has not been
submitted. It runs without another calendar plugin.

| Package | Intended use |
| --- | --- |
| [Directory ZIP](../distribution/calendar/event-feed-calendar.zip) | Submit this file to WordPress.org after approval. It imports ICS feeds and files. |
| [Full ZIP](../event-feed-calendar.zip) | Use on sites that also need public Facebook or website sources. Distribute separately. |

Switch editions by replacing the plugin in place. The plugin basename,
post types, options and subscription records stay the same. The directory
loader omits the website and Facebook modules, even if a manual update
leaves old files behind. Administrators see which source types are paused.
The [review FAQ](https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/)
explains the directory's concerns about scraping tools.

**Before publication**, update any site using website imports to the full
1.3.1 ZIP with the site owner's approval. Versions before 1.3.0 lack the
[Update URI header](https://make.wordpress.org/core/2021/06/29/introducing-update-uri-plugin-header-in-wordpress-5-8/)
that keeps the full edition on manual updates. Confirm that scheduled
sources still run. Review the [upgrade notes](../README.md#upgrading-calendar-to-131)
for changes to forecasts, request limits and theme overrides.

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

#### Calendar 1.3.0 verification on 21 December 2026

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
