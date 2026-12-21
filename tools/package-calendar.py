"""Build the standalone and WordPress.org Calendar ZIPs from explicit file lists."""

import argparse
import hashlib
import io
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo


ROOT = Path(__file__).resolve().parents[1]
SLUG = "event-feed-calendar"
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
    "includes/class-grid.php",
    "includes/class-hub.php",
    "includes/class-ics-parser.php",
    "includes/class-importer.php",
    "includes/class-plugin.php",
    "includes/class-post-types.php",
    "includes/class-shortcodes.php",
    "includes/class-subscribers.php",
    "includes/class-widget.php",
    "languages/event-feed-calendar-nb_NO.mo",
    "languages/event-feed-calendar-nb_NO.po",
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


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path, help="Repository root or staging directory")
    output = parser.parse_args().output
    for edition, folder in [(SOURCE, output), (DIRECTORY, output / DIRECTORY.relative_to(ROOT))]:
        folder.mkdir(parents=True, exist_ok=True)
        path = folder / f"{SLUG}.zip"
        data = package(edition)
        path.write_bytes(data)
        print(hashlib.sha256(data).hexdigest(), path)
