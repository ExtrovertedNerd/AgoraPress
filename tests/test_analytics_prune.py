"""
Smoke tests for analytics retention prune + cron (AP_Analytics).

Runnable via:
  pytest tests/test_analytics_prune.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
ANALYTICS = ROOT / "ap-includes" / "class-ap-analytics.php"
BOOTSTRAP = ROOT / "ap-includes" / "bootstrap.php"
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
SCHEMA_DOC = ROOT / "docs" / "schema.md"
PHPUNIT = ROOT / "tests" / "Database" / "AnalyticsPruneTest.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_functions_wrappers() -> None:
    functions = FUNCTIONS.read_text(encoding="utf-8")
    assert "function ap_analytics_prune" in functions
    assert "function ap_analytics_ensure_prune_scheduled" in functions
