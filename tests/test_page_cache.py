"""
Smoke tests for Page Cache hooks + advanced-cache drop-in support.

Runnable via:
  pytest tests/test_page_cache.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
BOOTSTRAP = ROOT / "ap-includes" / "bootstrap.php"
CONFIG_SAMPLE = ROOT / "ap-config-sample.php"
STRUCTURE = ROOT / "tests" / "Structure" / "assert-structure.php"
PHPUNIT_TEST = ROOT / "tests" / "Options" / "PageCacheTest.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_post_lifecycle_actions_present() -> None:
    post = (ROOT / "ap-includes" / "class-ap-post.php").read_text(encoding="utf-8")
    for hook in (
        "ap_post_inserted",
        "ap_post_updated",
        "ap_post_trashed",
        "ap_post_untrashed",
        "ap_post_deleted",
    ):
        assert hook in post, f"Expected {hook!r} in class-ap-post.php"

    comment = (ROOT / "ap-includes" / "class-ap-comment.php").read_text(encoding="utf-8")
    for hook in ("ap_comment_updated", "ap_comment_deleted", "ap_comment_status_changed"):
        assert hook in comment, f"Expected {hook!r} in class-ap-comment.php"
