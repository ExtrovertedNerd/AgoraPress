"""
Smoke tests for the AP_Assets enqueue API and its PHPUnit suite.

Runnable via:
  pytest tests/test_assets.py -v
"""

from __future__ import annotations

from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
ASSETS = ROOT / "ap-includes" / "class-ap-assets.php"
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
PHPUNIT = ROOT / "tests" / "Assets" / "AssetsTest.php"

def test_assets_phpunit_suite_mentions_deps() -> None:
    src = PHPUNIT.read_text(encoding="utf-8")
    assert "testStyleDependencyOrder" in src
    assert "testCircularStyleDependenciesDoNotFatal" in src
    assert "CoversClass" in src
