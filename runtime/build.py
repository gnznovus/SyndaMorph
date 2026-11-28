#!/usr/bin/env python3
"""Build the standalone or bundled Runtime from a fixed allowlist of producer components."""
import argparse
import hashlib
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo

ROOT = Path(__file__).resolve().parent
PRODUCER = ROOT.parent / "plugin"
FULL = ("header", "booking", "offer", "newsletter")
SLICES = {
    "rooms": [("function syndamorph_rooms_asset(", "function syndamorph_rooms_content(")],
    "tabs": [
        ("function syndamorph_tabs_panels(", "/** Apply the same built-in CSS"),
        ("function syndamorph_tabs_register(", None),
    ],
    "footer": [("function syndamorph_footer_css(", "function syndamorph_footer_profile(")],
    "scroll-strip": [("function syndamorph_scroll_strip_css(", "function syndamorph_scroll_strip_measure(")],
    "disclosures": [("function syndamorph_disclosures_css(", "function syndamorph_disclosures_measure(")],
    "linked-image": [("function syndamorph_linked_editorial_css(", "function syndamorph_linked_editorial_copy(")],
    "image-strip": [("function syndamorph_image_strip_css(", "function syndamorph_image_strip_attachment(")],
    "reveals": [("function syndamorph_reveal_layout_css(", "function syndamorph_reveal_layout_content(")],
    "block-plan": [
        ("function syndamorph_native_square_grid_css(", "function syndamorph_block_plan_contract("),
        ("function syndamorph_native_visibility_css(", "function syndamorph_compile_block_plan("),
    ],
}
ASSETS = (
    "booking.css", "booking-editor.js", "booking-view.js", "compact.css", "footer.css",
    "header.css", "header-editor.js", "header-view.js", "linked-editorial.css",
    "newsletter.css", "newsletter-editor.js", "newsletter-view.js",
    "offer.css", "offer-editor.js", "offer-view.js", "reveal-layout.css",
    "rooms.css", "rooms-view.js", "tabs.css", "tabs-editor.js", "tabs-view.js",
)


def segment(source, begin, end):
    if source.count(begin) != 1 or (end and source.count(end) != 1):
        raise ValueError(f"Runtime source boundary changed: {begin} / {end}")
    start = source.index(begin)
    return source[start:source.index(end, start) if end else None].rstrip()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("output", type=Path, help="standalone plugin ZIP or generated Runtime directory")
    parser.add_argument("--bundle", action="store_true", help="write the Runtime tree for Unpacker")
    args = parser.parse_args()
    files = {name: (ROOT / name).read_text(encoding="utf-8") for name in
             ("syndamorph.php", "components.php", "canvas.php")}
    for name in FULL:
        filename = f"production-{name}.php"
        files[f"includes/{filename}"] = (PRODUCER / "includes" / filename).read_text(encoding="utf-8")
    for name, parts in SLICES.items():
        filename = f"production-{name}.php"
        source = (PRODUCER / "includes" / filename).read_text(encoding="utf-8")
        target = "production-views.php" if name == "block-plan" else filename
        files[f"includes/{target}"] = ("<?php\nif (!defined('ABSPATH')) exit;\n\n" +
                                       "\n\n".join(segment(source, *part) for part in parts) + "\n")
    for name in ASSETS:
        filename = f"production-{name}"
        files[f"assets/{filename}"] = (PRODUCER / "assets" / filename).read_text(encoding="utf-8")
    if args.bundle:
        bootstrap = files["syndamorph.php"].removeprefix("<?php\n")
        files["syndamorph.php"] = "<?php\nnamespace SyndaMorph\\Unpacker\\Runtime;\n\nuse WP_Post;\n\n" + bootstrap
        payload = {name: content.encode("utf-8") for name, content in files.items()}
        inventory = "".join(f"{hashlib.sha256(data).hexdigest()}  {name}\n"
                            for name, data in sorted(payload.items()))
        payload["bundle.sha256"] = inventory.encode("ascii")
        for path in args.output.rglob("*"):
            if path.is_file() and path.relative_to(args.output).as_posix() not in payload:
                parser.error(f"Unexpected file in generated Runtime directory: {path}")
        for name, data in payload.items():
            path = args.output / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(data)
        return
    with ZipFile(args.output, "x", ZIP_DEFLATED) as archive:
        for name, content in sorted(files.items()):
            entry = ZipInfo("syndamorph-runtime/" + name, (2000, 1, 1, 0, 0, 0))
            archive.writestr(entry, content.encode("utf-8"), compress_type=ZIP_DEFLATED)


if __name__ == "__main__":
    main()
