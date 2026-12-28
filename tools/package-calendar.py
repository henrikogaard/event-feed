"""Build the standalone and WordPress.org Calendar ZIPs from explicit file lists."""

import argparse
import hashlib
import io
import re
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo


ROOT = Path(__file__).resolve().parents[1]
SLUG = "libreevents-calendar"
SOURCE = ROOT / SLUG
DIRECTORY = ROOT / "distribution" / "calendar"
COMMON = (
    "assets/calendar.css",
    "assets/gallery.js",
    "assets/reef.svg",
    "assets/subscribe.js",
    "assets/subscribers.css",
    "includes/class-admin.php",
    "includes/class-alerts.php",
    "includes/class-bulletins.php",
    "includes/class-calendar.php",
    "includes/class-edits.php",
    "includes/class-grid.php",
    "includes/class-hub.php",
    "includes/class-ics-parser.php",
    "includes/class-importer.php",
    "includes/class-plugin.php",
    "includes/class-post-types.php",
    "includes/class-shortcodes.php",
    "includes/class-subscribers.php",
    "includes/class-storage.php",
    "includes/class-widget.php",
    "languages/libreevents-calendar-nb_NO.mo",
    "languages/libreevents-calendar-nb_NO.po",
    "templates/alerts.php",
    "templates/archive.php",
    "templates/list.php",
    "templates/participate.php",
    "templates/schedule.php",
    "templates/single-event.php",
    "templates/subscribe.php",
    "templates/subscribers.php",
    "templates/toolbar.php",
    "uninstall.php",
)
FULL_ONLY = (
    "includes/class-dates.php",
    "includes/class-dom.php",
    "includes/class-facebook.php",
    "includes/class-scraper.php",
    "includes/class-web-sources.php",
)


def check_metadata(edition, version):
    header = (edition / f"{SLUG}.php").read_text(encoding="utf-8")
    readme = (edition / "readme.txt").read_text(encoding="utf-8")
    for expected, document in (
        (f" * Version: {version}", header),
        (f"define( 'LIBREEVENTS_CALENDAR_VERSION', '{version}' );", header),
        (f" * Text Domain: {SLUG}", header),
        (f"Stable tag: {version}", readme),
        (f"= {version} =", readme),
    ):
        if expected not in document.splitlines():
            raise ValueError(f"{edition} is missing {expected!r}")
    if ("Update URI:" in header) != (edition == SOURCE):
        raise ValueError("Only the standalone plugin should override the WordPress.org update URI")
    for module in FULL_ONLY:
        if (module in header) != (edition == SOURCE):
            raise ValueError(f"Unexpected loader configuration for {module} in {edition}")


def package(edition):
    files = {name: SOURCE / name for name in COMMON}
    if edition == SOURCE:
        files.update({name: SOURCE / name for name in FULL_ONLY})
    files["LICENSE"] = ROOT / "LICENSE"
    files["readme.txt"] = edition / "readme.txt"
    files[f"{SLUG}.php"] = edition / f"{SLUG}.php"
    output = io.BytesIO()
    with ZipFile(output, "w") as archive:
        for name, source in sorted(files.items()):
            entry = ZipInfo(f"{SLUG}/{name}", (2026, 1, 1, 0, 0, 0))
            entry.create_system = 3
            entry.external_attr = 0o100644 << 16
            archive.writestr(entry, source.read_bytes(), ZIP_DEFLATED, compresslevel=9)
    return output.getvalue()


def verify(path, data):
    # Compare the actual contents even when two systems use different zlib versions.
    with ZipFile(path) as actual, ZipFile(io.BytesIO(data)) as expected:
        if sorted(actual.namelist()) != sorted(expected.namelist()):
            raise ValueError(f"Unexpected files in {path}")
        for name in expected.namelist():
            if actual.read(name) != expected.read(name):
                raise ValueError(f"Outdated file {name} in {path}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path, help="Repository root or staging directory")
    parser.add_argument("--check", action="store_true", help="Verify existing ZIPs without writing")
    args = parser.parse_args()
    output = args.output
    header = (SOURCE / f"{SLUG}.php").read_text(encoding="utf-8")
    version = re.search(r"^ \* Version: (\S+)$", header, re.MULTILINE).group(1)
    for edition in (SOURCE, DIRECTORY):
        check_metadata(edition, version)
    for edition, folder in [(SOURCE, output), (DIRECTORY, output / DIRECTORY.relative_to(ROOT))]:
        path = folder / f"{SLUG}.zip"
        data = package(edition)
        if args.check:
            verify(path, data)
        else:
            folder.mkdir(parents=True, exist_ok=True)
            path.write_bytes(data)
        print(hashlib.sha256(path.read_bytes()).hexdigest(), path)
