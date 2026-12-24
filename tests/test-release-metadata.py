#!/usr/bin/env python3
"""Decision 415a: readme header parsing and changelog_html conversion for publishing."""

from __future__ import annotations

import importlib.util
import json
import os
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SPEC = importlib.util.spec_from_file_location("release_metadata", ROOT / "scripts" / "release_metadata.py")
if SPEC is None or SPEC.loader is None:
    raise RuntimeError("Could not load scripts/release_metadata.py")
META = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(META)

FAILED = 0


def check(label: str, ok: bool) -> None:
    global FAILED
    if ok:
        print(f"ok  - {label}")
        return
    print(f"FAIL - {label}")
    FAILED += 1


readme = META.read_text(ROOT / "readme.txt")

# Real readme headers.
check("readme.txt has Requires at least: 6.2", "6.2" == META.header_value(readme, "Requires at least"))
check("readme.txt has Tested up to: 7.2", "7.2" == META.header_value(readme, "Tested up to"))
meta = META.build_metadata(ROOT)
check("min_wp is parsed from Requires at least", "6.2" == meta.get("min_wp"))
check("tested_up_to is parsed from Tested up to", "7.2" == meta.get("tested_up_to"))
check("readme.txt has Requires PHP: 8.1", "8.1" == META.header_value(readme, "Requires PHP"))
check("min_php is parsed from Requires PHP", "8.1" == meta.get("min_php"))
with tempfile.TemporaryDirectory() as _d:
    Path(_d, "readme.txt").write_text("=== P ===\nRequires PHP: eight\n\n== Changelog ==\n")
    check("an invalid Requires PHP is left out", "min_php" not in META.build_metadata(Path(_d)))

# Header parsing edge cases.
sample = "=== Plugin ===\nRequires at least: 6.2\ntested up to:   7.2  \n\n== Description ==\nTested up to: 1.0\n"
check("header lookup is case-insensitive and trims", "7.2" == META.header_value(sample, "Tested up to"))
check("the === title === line does not end the header block", "6.2" == META.header_value(sample, "Requires at least"))
check("headers inside sections are ignored", "" == META.header_value("=== P ===\n\n== Notes ==\nTested up to: 9.9\n", "Tested up to"))
check("a missing header is empty", "" == META.header_value("=== P ===\n", "Tested up to"))

# Changelog conversion.
log = (
    "=== P ===\n\n== Changelog ==\n\n"
    "= 1.2.0 =\n"
    "* **Fixed** a bug with `foo()` & <bar>\n"
    "  continued line\n"
    "* See [docs](https://example.com/a?b=1&c=2) and [bad](javascript:alert(1))\n"
    "\n"
    "= 1.1.0 =\n"
    "Plain paragraph.\n"
    "* Item\n"
    "\n"
    "== Upgrade Notice ==\n"
    "= 1.2.0 =\n* not changelog\n"
)
out = META.changelog_html(log)
check("version headings become h4", "<h4>1.2.0</h4>" in out and "<h4>1.1.0</h4>" in out)
check("bullets become a list", "<ul>\n<li><strong>Fixed</strong>" in out and out.count("<ul>") == 2 and out.count("</ul>") == 2)
check("inline code is kept", "<code>foo()</code>" in out)
check("HTML is escaped", "&amp;" in out and "&lt;bar&gt;" in out and "<bar>" not in out)
check("continuation lines join the bullet", "<code>foo()</code> &amp; &lt;bar&gt; continued line\n</li>" in out)
check("https links become anchors", '<a href="https://example.com/a?b=1&amp;c=2">docs</a>' in out)
check("javascript links are not linked", "javascript:alert(1)</a>" not in out)
check("paragraphs become p", "<p>Plain paragraph.</p>" in out)
check("the next == section == ends the changelog", "not changelog" not in out)
check("no changelog section gives empty html", "" == META.changelog_html("=== P ===\n"))
limited = META.changelog_html(log, 1)
check("max versions limits the output", "<h4>1.2.0</h4>" in limited and "<h4>1.1.0</h4>" not in limited)

real = META.changelog_html(readme)
check("the real changelog converts to h4 headings and lists", real.startswith("<h4>") and "<ul>" in real and "<li>" in real)
check("the real changelog has balanced list tags", real.count("<ul>") == real.count("</ul>") and real.count("<li>") == real.count("</li>"))
check("the real changelog leaves no markdown headings", "\n= " not in real and not real.startswith("= "))

# Icons and banners: only existing files, only with a known public base.
with tempfile.TemporaryDirectory() as tmp:
    root = Path(tmp)
    (root / "assets").mkdir()
    (root / "readme.txt").write_text(readme, encoding="utf-8")
    none = META.build_metadata(root, "https://cdn.example.com/plugin")
    check("no artwork means no icons or banners keys", "icons" not in none and "banners" not in none)
    (root / "assets" / "icon-128x128.png").write_bytes(b"png")
    (root / "assets" / "icon-256x256.png").write_bytes(b"png")
    no_base = META.build_metadata(root, "")
    check("artwork without a public base URL is not published", "icons" not in no_base)
    with_base = META.build_metadata(root, "https://cdn.example.com/plugin")
    check(
        "existing icons are published as 1x and 2x",
        {"1x": "https://cdn.example.com/plugin/assets/icon-128x128.png", "2x": "https://cdn.example.com/plugin/assets/icon-256x256.png"} == with_base.get("icons"),
    )
    check("missing banners are left out", "banners" not in with_base)
    (root / "assets" / "banner-772x250.png").write_bytes(b"png")
    check("existing banners are published as low", {"low": "https://cdn.example.com/plugin/assets/banner-772x250.png"} == META.build_metadata(root, "https://cdn.example.com/plugin").get("banners"))


def resolve(**kw):
    args = META.argparse.Namespace(asset_base_url="", github_raw=False, repository="", repo_private=None, ref="")
    for k, v in kw.items():
        setattr(args, k, v)
    saved = {k: os.environ.pop(k) for k in ("RELEASE_ASSET_BASE_URL", "REPO_PRIVATE", "GITHUB_REPOSITORY", "GITHUB_SHA") if k in os.environ}
    try:
        return META.resolve_base_url(args)
    finally:
        os.environ.update(saved)


check("github raw base is commit pinned for public repos", "https://raw.githubusercontent.com/reactwoo/example/abc/" == resolve(github_raw=True, repository="reactwoo/example", ref="abc", repo_private="false"))
check("private repos get no github raw URLs", "" == resolve(github_raw=True, repository="reactwoo/example", ref="abc", repo_private="true"))
check("a non-https asset base URL is rejected", "" == resolve(asset_base_url="http://cdn.example.com/x"))
check("an https asset base URL is used", "https://cdn.example.com/x" == resolve(asset_base_url="https://cdn.example.com/x"))

# CLI merge keeps existing payload keys.
with tempfile.TemporaryDirectory() as tmp:
    payload = Path(tmp) / "payload.json"
    payload.write_text(json.dumps({"slug": "x", "version": "1.0.0", "tested_up_to": ""}), encoding="utf-8")
    proc = subprocess.run(
        [sys.executable, str(ROOT / "scripts" / "release_metadata.py"), "--root", str(ROOT), "--merge", str(payload), "--out", str(payload)],
        capture_output=True,
        text=True,
    )
    merged = json.loads(payload.read_text(encoding="utf-8"))
    check("merge keeps existing keys and fills tested_up_to", 0 == proc.returncode and "x" == merged.get("slug") and "7.2" == merged.get("tested_up_to") and "6.2" == merged.get("min_wp") and merged.get("changelog_html", "").startswith("<h4>"))

print(f"\n{'release metadata checks passed' if not FAILED else str(FAILED) + ' release metadata checks failed'}")
sys.exit(1 if FAILED else 0)
