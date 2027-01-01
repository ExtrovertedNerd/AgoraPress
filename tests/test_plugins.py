"""
Smoke tests for AgoraPress plugin discovery, headers, and activation.

Runnable via:
  pytest tests/test_plugins.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
BOOTSTRAP = ROOT / "ap-includes" / "bootstrap.php"
INSTALLER = ROOT / "ap-includes" / "class-ap-installer.php"
ADMIN_PLUGINS = ROOT / "ap-admin" / "plugins.php"
ADMIN_PLUGIN_UPLOAD = ROOT / "ap-admin" / "includes" / "class-ap-admin-plugin-upload.php"
ADMIN_CLASS = ROOT / "ap-admin" / "includes" / "class-ap-admin.php"
PHPUNIT = ROOT / "tests" / "Plugin" / "PluginApiTest.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_functions_expose_plugin_helpers() -> None:
    src = FUNCTIONS.read_text(encoding="utf-8")
    for needle in (
        "function ap_get_plugins",
        "function ap_get_plugin_data",
        "function ap_get_active_plugins",
        "function ap_is_plugin_active",
        "function ap_activate_plugin",
        "function ap_deactivate_plugin",
        "function ap_plugin_basename",
        "function ap_register_activation_hook",
        "function ap_register_deactivation_hook",
        "function ap_load_active_plugins",
        "function ap_get_plugins_dir",
        "function ap_plugin_url",
        "function ap_install_plugin_from_zip",
        "function ap_upload_plugin",
        "function ap_delete_plugin",
    ):
        assert needle in src, f"Expected {needle!r} in functions.php"

def test_installer_seeds_active_plugins() -> None:
    src = INSTALLER.read_text(encoding="utf-8")
    assert "active_plugins" in src

def test_admin_plugins_screen_and_menu() -> None:
    screen = ADMIN_PLUGINS.read_text(encoding="utf-8")
    assert "activate_plugins" in screen
    assert "requireCapability" in screen
    assert "ap_activate_plugin" in screen
    assert "ap_deactivate_plugin" in screen
    assert "ap_nonce_url" in screen or "ap_check_nonce" in screen
    assert "ap_get_mu_plugins" in screen
    # Settings action → registry router (admin.php?page=), only when active.
    assert "pluginSettingsActionLink" in screen
    assert "ap-plugin-settings-link" in screen
    assert "AP_Plugin_Installer" in screen
    assert "AP_Admin_Plugin_Upload::handle" in screen
    assert "AP_Admin_Plugin_Upload::render" in screen
    assert "plugin-upload" in screen
    assert "install_plugins" in screen

    form = ADMIN_PLUGIN_UPLOAD.read_text(encoding="utf-8")
    assert "pluginzip" in form
    assert 'method="post"' in form
    assert 'enctype="multipart/form-data"' in form
    assert "plugin-upload" in form
    assert "install_plugins" in form
    assert "Upload plugin (.zip)" in form

    admin = ADMIN_CLASS.read_text(encoding="utf-8")
    assert "plugins.php" in admin
    assert "'activate_plugins'" in admin or '"activate_plugins"' in admin
    assert "Installed Plugins" in admin
    assert "function pluginSettingsActionLink" in admin
    assert "function pluginSettingsActionLinks" in admin
