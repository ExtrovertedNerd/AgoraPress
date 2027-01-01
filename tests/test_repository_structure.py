"""
Confirm repository structure matches SPEC.md §2 File & Directory Structure.

Runnable via the project test runner (pytest):
  pytest tests/test_repository_structure.py -v

Also covered by the PHP checker:
  php tests/Structure/assert-structure.php
"""

from __future__ import annotations

import re
import subprocess
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]

# Paths required by SPEC.md §2 (relative to repo root).

# Patterns that must appear in .gitignore (runtime / secrets / process state).
MUST_BE_GITIGNORED: list[str] = [
    "ap-config.php",
    "ap-content/uploads",
    ".hephaestus",
    "/dist/",
    "*.sqlite",
]

# Explicit Hephaestus rules required by constitution (never track process state).
HEPHAESTUS_GITIGNORE_RULES: list[str] = [
    ".hephaestus/",
    "**/.hephaestus/",
]

# Release packaging: dist/ stays gitignored. Do not commit the zip.
RELEASE_GITIGNORE_RULES: list[str] = [
    "/dist/",
]

# Paths git check-ignore must match (files need not exist on disk).
RELEASE_IGNORE_PATHS: list[str] = [
    "dist/",
    "dist/AgoraPress-9.9.9-test.zip",
    "dist/AgoraPress-9.9.9-test.sha256",
    "dist/version.json",
    "dist/changelog-page.html",
    "dist/download-page.html",
    "dist/deployed/AgoraPress-9.9.9-test.zip",
    "dist/deployed/version.json",
    "dist/deployed/changelog-page.html",
    "dist/deployed/download-page.html",
]

def _ap_version() -> str:
    text = (ROOT / "ap-includes" / "version.php").read_text(encoding="utf-8")
    match = re.search(
        r"define\s*\(\s*['\"]AP_VERSION['\"]\s*,\s*['\"]([^'\"]+)['\"]\s*\)",
        text,
    )
    assert match, "AP_VERSION must be defined in ap-includes/version.php"
    return match.group(1)

def _gitignore_covers(gi: str, pattern: str) -> bool:
    """Return True if .gitignore content covers the given path pattern."""
    needle = pattern.rstrip("/")
    candidates = (
        pattern,
        needle,
        f"/{needle}",
        f"/{needle}/",
        f"{needle}/",
        f"**/{needle}/",
        f"**/{needle}",
    )
    return any(c in gi for c in candidates)

def _gitignore_lines(gi: str) -> set[str]:
    """Non-empty, non-comment .gitignore lines (stripped)."""
    lines: set[str] = set()
    for raw in gi.splitlines():
        line = raw.strip()
        if not line or line.startswith("#"):
            continue
        lines.add(line)
    return lines

def test_gitignore_covers_runtime_and_secrets() -> None:
    """ap-config.php, uploads, and .hephaestus must be gitignored."""
    gi_path = ROOT / ".gitignore"
    assert gi_path.is_file(), "Missing .gitignore"
    gi = gi_path.read_text(encoding="utf-8")
    for pattern in MUST_BE_GITIGNORED:
        assert _gitignore_covers(gi, pattern), (
            f"Expected .gitignore to cover: {pattern}"
        )

def test_gitignore_never_tracks_hephaestus() -> None:
    """Constitution: .hephaestus/ process state must never be committed."""
    gi_path = ROOT / ".gitignore"
    assert gi_path.is_file(), "Missing .gitignore"
    gi = gi_path.read_text(encoding="utf-8")
    rules = _gitignore_lines(gi)

    for rule in HEPHAESTUS_GITIGNORE_RULES:
        assert rule in rules, (
            f".gitignore must contain exact rule {rule!r} "
            "(never track Hephaestus process state)"
        )

    # If git is available, prove ignore works and nothing is already tracked.
    try:
        tracked = subprocess.run(
            ["git", "ls-files", "--", ".hephaestus", "**/.hephaestus"],
            cwd=str(ROOT),
            capture_output=True,
            text=True,
            timeout=15,
            check=False,
        )
    except (FileNotFoundError, subprocess.TimeoutExpired):
        return

    if tracked.returncode != 0:
        return  # Not a git work tree or git unavailable — rule text still asserted.

    assert tracked.stdout.strip() == "", (
        ".hephaestus/ paths must not be tracked by git; found:\n"
        f"{tracked.stdout}"
    )

    # -q accepts only a single path; check each process-state path individually.
    for path in (".hephaestus/", ".hephaestus/TODO.md", ".hephaestus/Workflow.md"):
        check = subprocess.run(
            ["git", "check-ignore", "-q", path],
            cwd=str(ROOT),
            capture_output=True,
            text=True,
            timeout=15,
            check=False,
        )
        # Exit 0 = ignored; 1 = not ignored; 128 = git error (skip soft).
        if check.returncode == 128:
            return
        assert check.returncode == 0, (
            f"git check-ignore must match {path!r}; "
            f"exit={check.returncode} stderr={check.stderr!r}"
        )

def test_gitignore_never_tracks_dist_release_artifacts() -> None:
    """dist/ stays gitignored. Do not commit the zip into the public tree."""
    gi_path = ROOT / ".gitignore"
    assert gi_path.is_file(), "Missing .gitignore"
    gi = gi_path.read_text(encoding="utf-8")
    rules = _gitignore_lines(gi)

    for rule in RELEASE_GITIGNORE_RULES:
        assert rule in rules, (
            f".gitignore must contain exact rule {rule!r} "
            "(never commit release packaging artifacts)"
        )
    for rule in rules:
        assert not re.match(r"^!\s*/?dist(/|$)", rule), (
            f".gitignore must not un-ignore dist/; found: {rule!r}"
        )

    try:
        tracked_dist = subprocess.run(
            ["git", "ls-files", "--", "dist", "dist/"],
            cwd=str(ROOT),
            capture_output=True,
            text=True,
            timeout=15,
            check=False,
        )
        tracked_zip = subprocess.run(
            ["git", "ls-files", "--", "*.zip", "**/*.zip"],
            cwd=str(ROOT),
            capture_output=True,
            text=True,
            timeout=15,
            check=False,
        )
        untracked_dist = subprocess.run(
            ["git", "ls-files", "--others", "--exclude-standard", "--", "dist", "dist/"],
            cwd=str(ROOT),
            capture_output=True,
            text=True,
            timeout=15,
            check=False,
        )
        add_dry = subprocess.run(
            ["git", "add", "-A", "--dry-run"],
            cwd=str(ROOT),
            capture_output=True,
            text=True,
            timeout=15,
            check=False,
        )
    except (FileNotFoundError, subprocess.TimeoutExpired):
        return

    if tracked_dist.returncode != 0 or tracked_zip.returncode != 0:
        return  # Not a git work tree or git unavailable — rule text still asserted.

    assert tracked_dist.stdout.strip() == "", (
        "dist/ packaging artifacts must not be tracked by git; found:\n"
        f"{tracked_dist.stdout}"
    )
    assert tracked_zip.stdout.strip() == "", (
        "Release zip files must not be committed to the public tree; found:\n"
        f"{tracked_zip.stdout}"
    )
    if untracked_dist.returncode == 0:
        assert untracked_dist.stdout.strip() == "", (
            "Untracked non-ignored files under dist/ must not exist; found:\n"
            f"{untracked_dist.stdout}"
        )
    if add_dry.returncode == 0:
        for line in add_dry.stdout.splitlines():
            text = line.strip()
            if not text:
                continue
            assert not re.search(r"(^|[\s'\"/])dist(/|$)", text), (
                f"git add -A must not stage dist/ artifacts; dry-run listed: {text}"
            )
            assert not re.search(r"\.zip(\s|$|[\"'])", text, flags=re.I), (
                f"git add -A must not stage zip files; dry-run listed: {text}"
            )

    version = _ap_version()
    ignore_paths = list(RELEASE_IGNORE_PATHS) + [
        f"dist/AgoraPress-{version}.zip",
        f"dist/AgoraPress-{version}.sha256",
        f"dist/deployed/AgoraPress-{version}.zip",
        f"dist/deployed/AgoraPress-{version}.sha256",
    ]
    for path in ignore_paths:
        check = subprocess.run(
            ["git", "check-ignore", "-q", path],
            cwd=str(ROOT),
            capture_output=True,
            text=True,
            timeout=15,
            check=False,
        )
        if check.returncode == 128:
            return
        assert check.returncode == 0, (
            f"git check-ignore must match release path {path!r}; "
            f"exit={check.returncode} stderr={check.stderr!r}"
        )
