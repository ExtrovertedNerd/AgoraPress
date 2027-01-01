"""
Smoke tests for Site Health (status checks + system info).

Runnable via:
  pytest tests/test_site_health.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SITE_HEALTH = ROOT / "ap-includes" / "class-ap-site-health.php"
ADMIN_SCREEN = ROOT / "ap-admin" / "site-health.php"
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
BOOTSTRAP = ROOT / "ap-includes" / "bootstrap.php"
ADMIN_CLASS = ROOT / "ap-admin" / "includes" / "class-ap-admin.php"
ROLES = ROOT / "ap-includes" / "class-ap-roles.php"
STRUCTURE = ROOT / "tests" / "Structure" / "assert-structure.php"
PHPUNIT = ROOT / "tests" / "Admin" / "SiteHealthTest.php"
CHANGELOG_ARCHIVE = ROOT / "CHANGELOG-archive.md"
ADMIN_CSS = ROOT / "ap-admin" / "css" / "admin.css"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_site_health_class_api() -> None:
    src = SITE_HEALTH.read_text(encoding="utf-8")
    for needle in (
        "class AP_Site_Health",
        "function getChecks",
        "function getSummary",
        "function getOverallStatus",
        "function getInfo",
        "function getInfoText",
        "function clearCaches",
        "function deleteExpiredTransients",
        "STATUS_GOOD",
        "STATUS_RECOMMENDED",
        "STATUS_CRITICAL",
        "ap_site_health_checks",
        "ap_site_health_info",
        "DEFAULT_SALT_PLACEHOLDER",
        "checkAutoloadOptions",
        "checkPhpMemory",
        "checkPageCache",
        "checkMail",
        "infoMail",
        "infoPerformance",
        "does not send mail",
    ):
        assert needle in src, f"Expected {needle!r} in class-ap-site-health.php"

def test_procedural_wrappers() -> None:
    src = FUNCTIONS.read_text(encoding="utf-8")
    for needle in (
        "function ap_get_site_health_checks",
        "function ap_get_site_health_summary",
        "function ap_get_site_health_status",
        "function ap_get_site_health_info",
        "function ap_get_site_health_info_text",
        "function ap_clear_site_health_caches",
    ):
        assert needle in src, f"Expected {needle!r} in functions.php"

def test_roles_include_view_site_health() -> None:
    src = ROLES.read_text(encoding="utf-8")
    assert "view_site_health" in src

def test_admin_menu_and_screen() -> None:
    admin = ADMIN_CLASS.read_text(encoding="utf-8")
    for needle in (
        "site-health.php",
        "view_site_health",
        "Site Health",
        "'id' => 'site-health'",
    ):
        assert needle in admin, f"Expected {needle!r} in class-ap-admin.php"

    screen = ADMIN_SCREEN.read_text(encoding="utf-8")
    for needle in (
        "view_site_health",
        "site-health-clear-caches",
        "ap_get_site_health_checks",
        "Clear caches",
        "System information",
        "tab",
    ):
        assert needle in screen, f"site-health.php missing {needle!r}"

def test_admin_css_has_site_health_styles() -> None:
    css = ADMIN_CSS.read_text(encoding="utf-8")
    for needle in (
        "ap-site-health-badge",
        "ap-site-health-tabs",
        "ap-site-health-info-text",
    ):
        assert needle in css, f"admin.css missing {needle!r}"
