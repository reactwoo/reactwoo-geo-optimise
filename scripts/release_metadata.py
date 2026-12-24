#!/usr/bin/env python3
"""Release metadata for the ReactWoo updates publish payload.

Reads readme.txt and builds the optional metadata fields that
POST /api/v5/updates/publish accepts or is being extended to accept:

  min_wp          from the "Requires at least:" header
  tested_up_to    from the "Tested up to:" header
  min_php         from the "Requires PHP:" header
  changelog_html  from the "== Changelog ==" section
  icons           {"1x": url, "2x": url} or {"svg": url}, only for files that exist
  banners         {"low": url, "high": url}, only for files that exist

Icon and banner URLs are only emitted when a public base URL is known and the
file is committed at that ref. Without a base URL the keys are left out, so no
broken URL is ever published.

Usage:
  release_metadata.py [--root DIR] [--slug SLUG] [--ref REF]
                      [--asset-base-url URL | --github-raw]
                      [--merge PAYLOAD_JSON] [--out FILE]

  --merge   read an existing publish payload and add the metadata fields to it.
  --github-raw  use https://raw.githubusercontent.com/<owner>/<repo>/<ref>/ as the
                base, only when the repository is public (GITHUB_REPOSITORY and
                the --repo-private flag / REPO_PRIVATE env).
"""

from __future__ import annotations

import argparse
import html
import json
import os
import re
import sys
from pathlib import Path

ICON_FILES = (
    ("1x", ("assets/icon-128x128.png", ".wordpress-org/icon-128x128.png", "assets/icon-128x128.jpg", ".wordpress-org/icon-128x128.jpg")),
    ("2x", ("assets/icon-256x256.png", ".wordpress-org/icon-256x256.png", "assets/icon-256x256.jpg", ".wordpress-org/icon-256x256.jpg")),
    ("svg", ("assets/icon.svg", ".wordpress-org/icon.svg")),
)
BANNER_FILES = (
    ("low", ("assets/banner-772x250.png", ".wordpress-org/banner-772x250.png", "assets/banner-772x250.jpg", ".wordpress-org/banner-772x250.jpg")),
    ("high", ("assets/banner-1544x500.png", ".wordpress-org/banner-1544x500.png", "assets/banner-1544x500.jpg", ".wordpress-org/banner-1544x500.jpg")),
)

VERSION_RE = re.compile(r"^\d+(\.\d+)*([.-][0-9A-Za-z.]+)?$")


def read_text(path: Path) -> str:
    try:
        return path.read_text(encoding="utf-8").replace("\r\n", "\n").replace("\r", "\n")
    except OSError:
        return ""


def header_value(readme: str, name: str) -> str:
    """Value of a readme header such as 'Tested up to:'. Only the header block is read."""
    for line in readme.split("\n"):
        if re.match(r"^==\s*[^=].*==\s*$", line.strip()):
            break
        m = re.match(r"^\s*" + re.escape(name) + r"\s*:\s*(.*?)\s*$", line, re.IGNORECASE)
        if m:
            return m.group(1).strip()
    return ""


def _inline(text: str) -> str:
    """Escape HTML, then apply the small markdown subset used in readme changelogs."""
    placeholders: list[str] = []

    def keep_code(m: re.Match) -> str:
        placeholders.append("<code>" + html.escape(m.group(1), quote=False) + "</code>")
        return f"\x00{len(placeholders) - 1}\x00"

    text = re.sub(r"`([^`]+)`", keep_code, text)
    text = html.escape(text, quote=False)

    def link(m: re.Match) -> str:
        label, url = m.group(1), html.unescape(m.group(2)).strip()
        if not re.match(r"^https?://", url, re.IGNORECASE):
            return m.group(0)
        return '<a href="' + html.escape(url, quote=True) + '">' + label + "</a>"

    text = re.sub(r"\[([^\]]+)\]\(([^)\s]+)\)", link, text)
    text = re.sub(r"\*\*(.+?)\*\*", r"<strong>\1</strong>", text)
    text = re.sub(r"(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])", r"<em>\1</em>", text)
    for i, value in enumerate(placeholders):
        text = text.replace(f"\x00{i}\x00", value)
    return text


def changelog_section(readme: str) -> list[str]:
    lines = readme.split("\n")
    start = None
    for i, line in enumerate(lines):
        if re.match(r"^==\s*Changelog\s*==\s*$", line.strip(), re.IGNORECASE):
            start = i + 1
            break
    if start is None:
        return []
    out = []
    for line in lines[start:]:
        if re.match(r"^==\s*[^=].*\s*==\s*$", line.strip()):
            break
        out.append(line)
    return out


def changelog_html(readme: str, max_versions: int = 0) -> str:
    """Convert the readme changelog to HTML: '= X.Y.Z =' -> <h4>, '* item' -> <ul><li>."""
    parts: list[str] = []
    in_list = False
    in_item = False
    versions = 0
    para: list[str] = []

    def close_item() -> None:
        nonlocal in_item
        if in_item:
            parts.append("</li>")
            in_item = False

    def close_list() -> None:
        nonlocal in_list
        close_item()
        if in_list:
            parts.append("</ul>")
            in_list = False

    def close_para() -> None:
        nonlocal para
        if para:
            parts.append("<p>" + _inline(" ".join(para)) + "</p>")
            para = []

    for raw in changelog_section(readme):
        line = raw.rstrip()
        stripped = line.strip()
        heading = re.match(r"^=\s*(.+?)\s*=$", stripped)
        if heading and not stripped.startswith("=="):
            close_para()
            close_list()
            versions += 1
            if max_versions and versions > max_versions:
                break
            parts.append("<h4>" + _inline(heading.group(1)) + "</h4>")
            continue
        if versions == 0 and not stripped:
            continue
        if not stripped:
            close_para()
            close_item()
            continue
        bullet = re.match(r"^[\*\-]\s+(.*)$", stripped)
        if bullet:
            close_para()
            close_item()
            if not in_list:
                parts.append("<ul>")
                in_list = True
            parts.append("<li>" + _inline(bullet.group(1)))
            in_item = True
            continue
        if in_item and raw[:1] in (" ", "\t"):
            # Continuation of the previous bullet.
            parts[-1] += " " + _inline(stripped)
            continue
        close_list()
        para.append(stripped)
    close_para()
    close_list()
    return "\n".join(parts)


def _first_existing(root: Path, candidates: tuple[str, ...]) -> str:
    for rel in candidates:
        if (root / rel).is_file():
            return rel
    return ""


def asset_urls(root: Path, base_url: str, files: tuple) -> dict:
    if not base_url:
        return {}
    base = base_url.rstrip("/") + "/"
    out = {}
    for key, candidates in files:
        rel = _first_existing(root, candidates)
        if rel:
            out[key] = base + rel
    return out


def build_metadata(root: Path, base_url: str = "", max_versions: int = 0) -> dict:
    readme = read_text(root / "readme.txt")
    meta: dict = {}
    min_wp = header_value(readme, "Requires at least")
    tested = header_value(readme, "Tested up to")
    if min_wp and VERSION_RE.match(min_wp):
        meta["min_wp"] = min_wp
    if tested and VERSION_RE.match(tested):
        meta["tested_up_to"] = tested
    min_php = header_value(readme, "Requires PHP")
    if min_php and VERSION_RE.match(min_php):
        meta["min_php"] = min_php
    log = changelog_html(readme, max_versions)
    if log:
        meta["changelog_html"] = log
    icons = asset_urls(root, base_url, ICON_FILES)
    banners = asset_urls(root, base_url, BANNER_FILES)
    if icons:
        meta["icons"] = icons
    if banners:
        meta["banners"] = banners
    return meta


def resolve_base_url(args: argparse.Namespace) -> str:
    explicit = (args.asset_base_url or os.environ.get("RELEASE_ASSET_BASE_URL") or "").strip()
    if explicit:
        return explicit if re.match(r"^https://", explicit) else ""
    if not args.github_raw:
        return ""
    private = str(args.repo_private if args.repo_private is not None else os.environ.get("REPO_PRIVATE", "")).lower()
    if private in ("1", "true", "yes"):
        return ""
    repo = (args.repository or os.environ.get("GITHUB_REPOSITORY") or "").strip()
    ref = (args.ref or os.environ.get("GITHUB_SHA") or "").strip()
    if not repo or not ref or "/" not in repo:
        return ""
    return f"https://raw.githubusercontent.com/{repo}/{ref}/"


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--root", default=".")
    ap.add_argument("--asset-base-url", default="")
    ap.add_argument("--github-raw", action="store_true")
    ap.add_argument("--repository", default="")
    ap.add_argument("--repo-private", default=None)
    ap.add_argument("--ref", default="")
    ap.add_argument("--max-versions", type=int, default=0)
    ap.add_argument("--merge", default="")
    ap.add_argument("--out", default="")
    args = ap.parse_args(argv)

    meta = build_metadata(Path(args.root), resolve_base_url(args), args.max_versions)
    if args.merge:
        payload = json.loads(Path(args.merge).read_text(encoding="utf-8"))
        if not isinstance(payload, dict):
            raise SystemExit("publish payload is not a JSON object")
        payload.update(meta)
        text = json.dumps(payload, ensure_ascii=False, separators=(",", ":"))
    else:
        text = json.dumps(meta, ensure_ascii=False, indent=2)
    if args.out:
        Path(args.out).write_text(text + "\n", encoding="utf-8")
    else:
        sys.stdout.write(text + "\n")
    summary = {k: (v if k != "changelog_html" else f"{len(v)} chars") for k, v in meta.items()}
    print("Release metadata: " + json.dumps(summary, ensure_ascii=False), file=sys.stderr)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
