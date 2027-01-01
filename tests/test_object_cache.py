"""
Smoke tests for Object Cache API + drop-in support.

Runnable via:
  pytest tests/test_object_cache.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
TRANSIENT = ROOT / "ap-includes" / "class-ap-transient.php"
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
BOOTSTRAP = ROOT / "ap-includes" / "bootstrap.php"
STRUCTURE = ROOT / "tests" / "Structure" / "assert-structure.php"
PHPUNIT_TEST = ROOT / "tests" / "Options" / "ObjectCacheTest.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"


def test_structure_assert_includes_object_cache() -> None:
    src = STRUCTURE.read_text(encoding="utf-8")
    assert "class-ap-object-cache.php" in src
    assert "object-cache-default.php" in src
