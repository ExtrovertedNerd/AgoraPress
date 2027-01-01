"""
Smoke tests for CHANGELOG.md (Keep a Changelog + SemVer, concise).

Historical notes (0.3.8-beta through 0.2.0-beta) live in CHANGELOG-archive.md.
The size cap applies only to the living CHANGELOG.md.

Runnable via:
  pytest tests/test_changelog.py -v
"""

from __future__ import annotations

import re
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[1]
CHANGELOG = ROOT / "CHANGELOG.md"
ARCHIVE = ROOT / "CHANGELOG-archive.md"
VERSION_PHP = ROOT / "ap-includes" / "version.php"

# Living-file product surface — MVP phrases moved with 0.2.0-beta to the archive.
REQUIRED_PHRASES = (
    "ap-includes",
    "AP_VERSION",
    "forum",
    "no telemetry",
    "CHANGELOG-archive.md",
)

PRIVATE_MARKERS = (
    "roland",
    "stallboy",
    "mail.0shits.com",
    "keepass",
    "stalwart",
    "jarvis",
    "blindvault",
    "mensbs",
    "agorapress_addons",
)

@pytest.fixture(scope="module")
def changelog_text() -> str:
    assert CHANGELOG.is_file(), "Missing CHANGELOG.md"
    return CHANGELOG.read_text(encoding="utf-8")

@pytest.fixture(scope="module")
def archive_text() -> str:
    assert ARCHIVE.is_file(), "Missing CHANGELOG-archive.md"
    return ARCHIVE.read_text(encoding="utf-8")

def test_0313_beta_documents_profile_reauthentication(archive_text: str) -> None:
    body = _section_body(archive_text, "0.3.13-beta")
    assert re.search(r"(?im)^###\s+Security\s*$", body), (
        "[0.3.13-beta] should have a Security heading"
    )
    security = re.search(
        r"(?ims)^###\s+Security\s*\n(.*?)(?=^###\s+|\Z)",
        body,
    )
    assert security, "Missing ### Security body"
    section = security.group(1)
    lower = section.lower()
    for phrase in (
        "current password",
        "current_password",
        "autocomplete=\"current-password\"",
        "password_verify",
        "enter your current password to change your password or email.",
        "your current password is incorrect.",
        "too many attempts, try again in n minutes.",
        "rate_limit_current_password_max",
        "rate_limit_current_password_window",
        "rate_limit_current_password_lockout",
        "ap_current_password_rate_limits",
        "edit_users",
        "activity_log",
        "user_email",
        "remember-me",
        "ap_account_notice",
        "ap_password_changed",
        "ap_email_changed",
        "self",
        "admin",
        "docs/security.md",
        "profile-re-authentication",
    ):
        assert phrase in lower, f"[0.3.13-beta] Security should mention {phrase}"

def test_0313_beta_documents_security_fixes(archive_text: str) -> None:
    body = _section_body(archive_text, "0.3.13-beta")
    assert re.search(r"(?im)^###\s+Security\s*$", body)
    assert re.search(r"(?im)^###\s+Fixed\s*$", body)
    fixed = re.search(
        r"(?ims)^###\s+Fixed\s*\n(.*?)(?=^###\s+|^##\s+\[|\Z)",
        body,
    )
    assert fixed, "Missing ### Fixed body"
    security = re.search(
        r"(?ims)^###\s+Security\s*\n(.*?)(?=^###\s+|\Z)",
        body,
    )
    assert security, "Missing ### Security body"
    for section, label in ((fixed.group(1), "Fixed"), (security.group(1), "Security")):
        lower = section.lower()
        assert "ap-001" in lower, f"[0.3.13-beta] {label} should mention AP-001"
        assert "ap-002" in lower, f"[0.3.13-beta] {label} should mention AP-002"
        assert "ap-003" in lower, f"[0.3.13-beta] {label} should mention AP-003"
        assert "login lockout" in lower or "login" in lower
        assert "javascript:" in lower
        assert "script-src 'none'" in lower
        assert "nosniff" in lower
        assert "password-protected" in lower or "password protected" in lower
        assert "json-ld" in lower
        assert "sitemap" in lower

def _section_body(text: str, version: str) -> str:
    match = re.search(
        rf"(?ims)^##\s+\[{re.escape(version)}\][^\n]*\n(.*?)(?=^##\s+\[|\Z)",
        text,
    )
    assert match, f"Missing ## [{version}] body"
    return match.group(1)

def test_changelog_contains_no_private_markers(
    changelog_text: str, archive_text: str
) -> None:
    for label, text in (("CHANGELOG.md", changelog_text), ("CHANGELOG-archive.md", archive_text)):
        lower = text.lower()
        for banned in PRIVATE_MARKERS:
            assert banned not in lower, f"{label} must not contain private marker: {banned}"

def test_0316_beta_documents_export_moderation_attachments(changelog_text: str) -> None:
    heading = re.search(
        r"(?im)^##\s+\[0\.3\.16-beta\]\s+-\s+2026-11-20\s*$",
        changelog_text,
    )
    assert heading, "Missing dated ## [0.3.16-beta] - 2026-11-20 heading"
    body = _section_body(changelog_text, "0.3.16-beta")
    lower = body.lower()
    for phrase in ("ap-004", "ap-006", "ap-009", "ap-j1", "ap-027", "export.php",
                   "first_comment", "moderation_keys", "no telemetry"):
        assert phrase in lower, f"[0.3.16-beta] should mention {phrase}"
