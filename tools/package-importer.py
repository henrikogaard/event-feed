"""Build the WordPress.org Importer ZIP using only the Python standard library."""

import argparse
import hashlib
import io
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo


ROOT = Path(__file__).resolve().parents[1]
SLUG = "libreevents-ics-sync"
FILES = (
    "LICENSE",
    "libreevents-ics-sync.php",
    "includes/class-ics-parser.php",
    "includes/class-importer.php",
    "readme.txt",
    "uninstall.php",
)


def package():
    output = io.BytesIO()
    with ZipFile(output, "w") as archive:
        for name in FILES:
            source = ROOT / "LICENSE" if name == "LICENSE" else ROOT / SLUG / name
            # Keep timestamps and permissions independent of the local checkout.
            entry = ZipInfo(f"{SLUG}/{name}", (2026, 1, 1, 0, 0, 0))
            entry.create_system = 3
            entry.external_attr = 0o100644 << 16
            archive.writestr(entry, source.read_bytes(), ZIP_DEFLATED, compresslevel=9)
    return output.getvalue()


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path, help="Path to the ZIP to create or replace")
    args = parser.parse_args()
    data = package()
    args.output.write_bytes(data)
    print(hashlib.sha256(data).hexdigest(), args.output)
