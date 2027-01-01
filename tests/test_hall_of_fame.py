"""
Smoke tests for Hall of Fame voluntary domain registration (no telemetry).

Runnable via:
  pytest tests/test_hall_of_fame.py -v
"""

from __future__ import annotations

import re
import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
HOF_CLASS = ROOT / "ap-includes" / "class-ap-hall-of-fame.php"
HOF_SCREEN = ROOT / "ap-admin" / "options-hall-of-fame.php"
DASHBOARD = ROOT / "ap-admin" / "index.php"
FOOTER = ROOT / "ap-admin" / "admin-footer.php"
ADMIN_CLASS = ROOT / "ap-admin" / "includes" / "class-ap-admin.php"
BOOTSTRAP = ROOT / "ap-includes" / "bootstrap.php"
INSTALLER = ROOT / "ap-includes" / "class-ap-installer.php"
INSTALL_UI = ROOT / "install" / "index.php"
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
PHPUNIT = ROOT / "tests" / "Admin" / "HallOfFameTest.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_core_class_privacy_api() -> None:
    src = HOF_CLASS.read_text(encoding="utf-8")
    for needle in (
        "class AP_Hall_Of_Fame",
        "function isJoined",
        "function join",
        "function leave",
        "function dismissPrompt",
        "function buildPayload",
        "function usesInstallerPings",
        "function isTelemetry",
        "function normalizeDomain",
        "function shouldShowPrompt",
        "function writeProofFile",
        "ACTION_CHALLENGE",
        "ACTION_VERIFY",
        "DEFAULT_ENDPOINT",
        "no telemetry",
        "domain only",
    ):
        assert needle in src, f"AP_Hall_Of_Fame missing {needle!r}"

# Operator-supplied Hall of Fame description (SPEC / TODO 8.2).
HOF_DESCRIPTION = (
    "AgoraPress is free and open source. It never phones home by default. "
    "The Hall of Fame is the only optional way to count installs: you may "
    "voluntarily register your domain so it can appear in a public counter "
    "and random rotation on the project site. You can withdraw at any time. "
    "Nothing is sent during install or ordinary browsing."
)

def test_admin_screen_and_menu() -> None:
    screen = HOF_SCREEN.read_text(encoding="utf-8")
    # Collapse whitespace so PHPCS line-wrap of the HTML paragraph is allowed.
    normalized = re.sub(r"\s+", " ", screen)
    assert HOF_DESCRIPTION in normalized, "Hall of Fame description must match operator-supplied paragraph"
    # Final check: description appears as the screen intro (not only in a comment).
    assert normalized.count(HOF_DESCRIPTION) >= 1
    for needle in (
        "Join the Hall of Fame",
        "Leave Hall of Fame",
        "No installer pings",
        "permanent and non-optional",
        "manage_options",
        "AP_Hall_Of_Fame::join",
        "voluntary",
        "PUBLIC_PAGE_URL",
        "handshake",
        "proof file",
    ):
        assert needle in screen, f"options-hall-of-fame.php missing {needle!r}"
    assert "show_donation_button" not in screen
    assert "Show donation link in admin footer" not in screen

    admin = ADMIN_CLASS.read_text(encoding="utf-8")
    assert "options-hall-of-fame" in admin
    assert "hall_of_fame_joined" in admin
    assert "'Hall of Fame'" in admin or '"Hall of Fame"' in admin

def test_dashboard_prompt_and_footer() -> None:
    dash = DASHBOARD.read_text(encoding="utf-8")
    assert "Join the Hall of Fame" in dash
    assert "shouldShowPrompt" in dash
    assert "hof-dismiss" in dash

    footer = FOOTER.read_text(encoding="utf-8")
    assert "ap-footer-donate" in footer
    assert "DONATION_URL" in footer
    assert "Permanent non-optional" in footer
    assert "showDonationButton" not in footer
    assert "if ($ap_show_donation)" not in footer
    assert "no telemetry by default" in footer

def test_installer_has_no_phone_home() -> None:
    installer = INSTALLER.read_text(encoding="utf-8")
    assert "AP_Hall_Of_Fame" not in installer
    assert "agorapress.extrovertednerd.com/api" not in installer
    assert "'hall_of_fame_status' => ''" in installer
    assert "show_donation_button" not in installer

    web = INSTALL_UI.read_text(encoding="utf-8")
    assert "no telemetry" in web.lower()
    assert "AP_Hall_Of_Fame" not in web
