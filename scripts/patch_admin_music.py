#!/usr/bin/env python3
"""Put the music page into the web admin.

Sections, songs, uploads, statistics and settings of the app's music page, and
the agents that fetch songs and apps (docs/music.md, docs/agents.md). The page
itself is scripts/admin_music.js; edit it there and run this. It adds to both
prebuilt admin bundles:

  * the "موزیک" menu entry before the coupons and its /music route (the shared
    placeholder component, like the other injected pages);
  * the page, at the end of the bundle.

The store page (patch_admin_products.py) shows the apps agent in a tab of its
own through window.irboardAppsAgent, which this page defines.

All other bytes, including local operator edits, are preserved. A missing or
repeated anchor aborts BEFORE writing either file. Re-running is idempotent;
--check verifies without writing.

Usage:
  python scripts/patch_admin_music.py [--check] [bundle ...]
"""

import argparse
import hashlib
import json
import re
import sys
from pathlib import Path

ADMIN = Path(__file__).resolve().parent.parent / "public" / "assets" / "admin"
SOURCE = Path(__file__).with_name("admin_music.js")

# Each goes in front of the coupons' own, which no other patch script uses:
# so it does not matter in which order they run.
MENU_ANCHOR = (
    '{\n'
    '                        title: "مدیریت کوپن‌ها",\n'
    '                        type: "item",\n'
    '                        href: "/coupon",'
)
ROUTE_ANCHOR = (
    '{\n'
    '            path: "/coupon",\n'
    '            exact: !0,'
)
MENU = (
    '/*__IMU_MENU_START__*/{title: "موزیک", type: "item", href: "/music", '
    'icon: o.a.createElement("i", {className: "nav-main-link-icon si si-music-tone-alt"})}, /*__IMU_MENU_END__*/'
)
ROUTE = '/*__IMU_ROUTE_START__*/{path: "/music", exact: !0, component: n("pi3A").default}, /*__IMU_ROUTE_END__*/'
PAGE_START, PAGE_END = "/*__IMU_PAGE_START__*/\n", "/*__IMU_PAGE_END__*/\n"


class PatchError(ValueError):
    pass


def region(name: str) -> str:
    return r"/\*__IMU_" + name + r"_START__\*/.*?/\*__IMU_" + name + r"_END__\*/"


def remove_owned(source: str) -> str:
    """The bundle without anything this script put there."""
    for name in ("MENU", "ROUTE", "PAGE"):
        starts, ends = source.count(f"/*__IMU_{name}_START__*/"), source.count(f"/*__IMU_{name}_END__*/")
        if starts != ends or starts > 1:
            raise PatchError(f"ambiguous or incomplete {name} fence")
        source = re.sub(region(name) + ("\n" if name == "PAGE" else ""), "", source, count=1, flags=re.DOTALL)
    return source


def patch(source: str, page: str) -> str:
    if "/*__IMU_" in page:
        raise PatchError("the page must not contain this script's fences")
    page = PAGE_START + page.rstrip("\n") + "\n" + PAGE_END
    # Later patches may have appended after the page: it stays where it is.
    begin = source.find(PAGE_START)
    bare = remove_owned(source)
    if begin >= 0:
        # What was in front of the page is as long as before, less the menu entry and the route.
        begin -= sum(len(m.group(0)) for name in ("MENU", "ROUTE") for m in [re.search(region(name), source, re.DOTALL)] if m)
        bare = bare[:begin] + page + bare[begin:]
    else:
        bare += ("" if bare.endswith("\n") else "\n") + page
    for anchor, addition, name in ((MENU_ANCHOR, MENU, "menu"), (ROUTE_ANCHOR, ROUTE, "route")):
        if bare.count(anchor) != 1:
            raise PatchError(f"{name} anchor occurs {bare.count(anchor)} times; expected exactly one")
        bare = bare.replace(anchor, addition + anchor, 1)
    return bare


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    parser.add_argument("--check", action="store_true", help="verify the bundles already have the page; do not write")
    parser.add_argument("bundles", nargs="*", type=Path)
    args = parser.parse_args()

    page = SOURCE.read_text(encoding="utf-8")
    planned = []
    for bundle in args.bundles or [ADMIN / "umi.js", ADMIN / "umi-fa.js"]:
        original = bundle.read_bytes()
        try:
            output = patch(original.decode("utf-8"), page).encode("utf-8")
        except (UnicodeDecodeError, PatchError) as error:
            print(f"{bundle}: {error}", file=sys.stderr)
            return 1
        planned.append((bundle, original, output))

    report = []
    for bundle, original, output in planned:
        changed = original != output
        if args.check and changed:
            print(f"{bundle}: music page missing or out of date; run scripts/patch_admin_music.py", file=sys.stderr)
            return 1
        if changed and not args.check:
            bundle.write_bytes(output)
        report.append({"bundle": str(bundle), "changed": changed,
                       "before_sha256": hashlib.sha256(original).hexdigest(),
                       "after_sha256": hashlib.sha256(output).hexdigest(),
                       "added_bytes": len(output) - len(original)})
    print(json.dumps(report, indent=2))
    return 0


if __name__ == "__main__":
    sys.exit(main())
