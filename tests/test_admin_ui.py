"""
Smoke tests for clean responsive admin UI shell.

Runnable via:
  pytest tests/test_admin_ui.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
ADMIN = ROOT / "ap-admin"
HEADER = ADMIN / "admin-header.php"
FOOTER = ADMIN / "admin-footer.php"
CSS = ADMIN / "css" / "admin.css"
ADMIN_CLASS = ADMIN / "includes" / "class-ap-admin.php"
PHPUNIT = ROOT / "tests" / "Admin" / "AdminUiTest.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_header_responsive_shell() -> None:
    src = HEADER.read_text(encoding="utf-8")
    for needle in (
        'name="viewport"',
        "skip-link",
        "ap-menu-toggle",
        'aria-controls="ap-admin-menu"',
        "Visit Site",
        "ap-visit-site",
        "ap-admin-menu-backdrop",
        "AP_Admin::siteName",
        "AP_Admin::homeUrl",
        "menuSectionLabel",
        "ap_nonce_url",
        "log-out",
        "ap-color-mode-toggle",
        "data-ap-color-mode-pref",
        "color-scheme",
        "AP_Admin::getColorMode",
        "ap_admin_color_mode",
    ):
        assert needle in src, f"Header missing {needle!r}"

def test_footer_menu_script() -> None:
    src = FOOTER.read_text(encoding="utf-8")
    for needle in (
        "ap-menu-open",
        "ap-menu-toggle",
        "Escape",
        "ap-footer-version",
        "Thank you for creating with",
        "ap-color-mode-toggle",
        "ap_admin_color_mode",
        "localStorage",
        # Constitution: permanent non-optional ACP footer tip link.
        "ap-footer-donate",
        "DONATION_URL",
        "Permanent non-optional",
    ):
        assert needle in src, f"Footer missing {needle!r}"
    assert "if ($ap_show_donation)" not in src
    assert "showDonationButton" not in src
    assert "Donate" in src

def test_admin_css_responsive_rules() -> None:
    css = CSS.read_text(encoding="utf-8")
    for needle in (
        "prefers-color-scheme: dark",
        'data-ap-color-mode="light"',
        'data-ap-color-mode="dark"',
        "@media (max-width: 782px)",
        "ap-menu-toggle",
        "ap-menu-open",
        "ap-admin-menu-backdrop",
        "ap-color-mode-toggle",
        "position: sticky",
        "overflow-x: auto",
        "ap-dashboard-cards",
        "prefers-reduced-motion",
        "prefers-contrast: more",
        "@media print",
        "--ap-radius-lg",
        "optimizeLegibility",
    ):
        assert needle in css, f"admin.css missing {needle!r}"

def test_admin_helpers_in_class() -> None:
    src = ADMIN_CLASS.read_text(encoding="utf-8")
    for needle in (
        "function siteName",
        "function homeUrl",
        "function menuSectionLabel",
        "function sanitizeColorMode",
        "function getColorMode",
        "function setColorMode",
        "function nextColorMode",
        "COLOR_MODE_META",
        "'section' => 'content'",
        "'section' => 'settings'",
        "'section' => 'appearance'",
    ):
        assert needle in src, f"AP_Admin missing {needle!r}"

def test_login_color_mode() -> None:
    login = ADMIN / "login.php"
    src = login.read_text(encoding="utf-8")
    for needle in (
        "ap-color-mode-toggle",
        "data-ap-color-mode-pref",
        "color-scheme",
        "ap-login-tagline",
    ):
        assert needle in src, f"Login missing {needle!r}"
