"""
Smoke tests for the Widgets / modular area system.

Runnable via:
  pytest tests/test_widgets.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
BOOTSTRAP = ROOT / "ap-includes" / "bootstrap.php"
WIDGETS_ADMIN = ROOT / "ap-admin" / "widgets.php"
INSTALLER = ROOT / "ap-includes" / "class-ap-installer.php"
AGORA_FUNCTIONS = ROOT / "ap-content" / "themes" / "agora" / "functions.php"
AGORA_SIDEBAR = ROOT / "ap-content" / "themes" / "agora" / "sidebar.php"
AGORA_HEADER = ROOT / "ap-content" / "themes" / "agora" / "header.php"
AGORA_FOOTER = ROOT / "ap-content" / "themes" / "agora" / "footer.php"
STRUCTURE = ROOT / "tests" / "Structure" / "assert-structure.php"
PHPUNIT_TEST = ROOT / "tests" / "Widget" / "WidgetsTest.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_procedural_helpers() -> None:
    src = FUNCTIONS.read_text(encoding="utf-8")
    for needle in (
        "function ap_register_sidebar",
        "function ap_register_sidebars",
        "function ap_register_widget",
        "function ap_is_active_sidebar",
        "function ap_dynamic_sidebar",
        "function ap_get_sidebars",
    ):
        assert needle in src, f"Expected {needle!r} in functions.php"

def test_admin_widgets_screen() -> None:
    src = WIDGETS_ADMIN.read_text(encoding="utf-8")
    for needle in (
        "edit_theme_options",
        "requireCapability",
        "ap_widgets",
        "AP_Widgets",
        "ap_widget_action",
    ):
        assert needle in src, f"Expected {needle!r} in widgets.php"

def test_installer_seeds_sidebars_option() -> None:
    src = INSTALLER.read_text(encoding="utf-8")
    assert "sidebars_widgets" in src

def test_agora_registers_sidebars() -> None:
    fn = AGORA_FUNCTIONS.read_text(encoding="utf-8")
    assert "sidebar-1" in fn
    assert "footer-1" in fn
    assert "ap_register_sidebar" in fn or "registerSidebar" in fn

    sidebar = AGORA_SIDEBAR.read_text(encoding="utf-8")
    assert "sidebar-1" in sidebar
    assert "ap_dynamic_sidebar" in sidebar or "dynamicSidebar" in sidebar

    header = AGORA_HEADER.read_text(encoding="utf-8")
    assert "site-content" in header
    assert "content-area" in header

    footer = AGORA_FOOTER.read_text(encoding="utf-8")
    assert "footer-1" in footer
    assert "ap_get_sidebar" in footer or "getSidebar" in footer
