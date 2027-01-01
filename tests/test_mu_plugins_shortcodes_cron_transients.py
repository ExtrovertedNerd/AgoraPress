"""
Smoke tests for MU plugins, Shortcodes, Cron, Transients, and Settings wiring.

Runnable via:
  pytest tests/test_mu_plugins_shortcodes_cron_transients.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PLUGIN = ROOT / "ap-includes" / "class-ap-plugin.php"
TRANSIENT = ROOT / "ap-includes" / "class-ap-transient.php"
CRON = ROOT / "ap-includes" / "class-ap-cron.php"
SETTINGS = ROOT / "ap-includes" / "class-ap-settings.php"
OPTIONS = ROOT / "ap-includes" / "class-ap-options.php"
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
BOOTSTRAP = ROOT / "ap-includes" / "bootstrap.php"
ADMIN_PLUGINS = ROOT / "ap-admin" / "plugins.php"
STRUCTURE = ROOT / "tests" / "Structure" / "assert-structure.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_admin_lists_mu_plugins() -> None:
    src = ADMIN_PLUGINS.read_text(encoding="utf-8")
    assert "ap_get_mu_plugins" in src
    assert "Must-Use" in src or "Must-use" in src or "must-use" in src.lower()
