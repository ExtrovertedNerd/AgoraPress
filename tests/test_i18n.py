"""
Smoke tests for gettext i18n + RTL support.

Runnable via:
  pytest tests/test_i18n.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
BOOTSTRAP = ROOT / "ap-includes" / "bootstrap.php"
ADMIN_HEADER = ROOT / "ap-admin" / "admin-header.php"
THEME_HEADER = ROOT / "ap-content" / "themes" / "agora" / "header.php"
ADMIN_CSS = ROOT / "ap-admin" / "css" / "admin.css"
THEME_CSS = ROOT / "ap-content" / "themes" / "agora" / "style.css"
OPTIONS_GENERAL = ROOT / "ap-admin" / "options-general.php"
PHPUNIT = ROOT / "tests" / "I18n" / "L10nTest.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_html_roots_emit_dir() -> None:
    admin = ADMIN_HEADER.read_text(encoding="utf-8")
    assert 'dir="' in admin or "dir=" in admin
    assert "ap_get_html_lang" in admin or "htmlLang" in admin

    theme = THEME_HEADER.read_text(encoding="utf-8")
    assert "dir=" in theme
    assert "textDir" in theme or "ap_get_text_direction" in theme

def test_rtl_css_present() -> None:
    admin_css = ADMIN_CSS.read_text(encoding="utf-8")
    assert 'dir="rtl"' in admin_css or "[dir=\"rtl\"]" in admin_css or 'html[dir="rtl"]' in admin_css

    theme_css = THEME_CSS.read_text(encoding="utf-8")
    assert 'html[dir="rtl"]' in theme_css or "[dir=\"rtl\"]" in theme_css

def test_site_language_setting_ui() -> None:
    src = OPTIONS_GENERAL.read_text(encoding="utf-8")
    assert 'name="WPLANG"' in src
    assert "Site Language" in src
    assert "availableLocales" in src or "localeChoices" in src
