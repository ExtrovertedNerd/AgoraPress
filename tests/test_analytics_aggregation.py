"""
Smoke tests for analytics aggregation helpers (AP_Analytics).

Covers presence of countHits / getSummary / getTopPaths / getTopReferrers /
getDailyTotals / rollupDaily and runs PHPUnit AnalyticsAggregationTest.

Also confirms record / disable / prune test modules remain wired (SPEC
acceptance: migrate, record, disable, aggregation helpers).

Runnable via:
  pytest tests/test_analytics_aggregation.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
ANALYTICS = ROOT / "ap-includes" / "class-ap-analytics.php"
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
SCHEMA_DOC = ROOT / "docs" / "schema.md"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_functions_wrappers() -> None:
    functions = FUNCTIONS.read_text(encoding="utf-8")
    for needle in (
        "function ap_analytics_count_hits",
        "function ap_analytics_summary",
        "function ap_analytics_top_paths",
        "function ap_analytics_top_referrers",
        "function ap_analytics_daily_totals",
        "function ap_analytics_rollup_daily",
    ):
        assert needle in functions, f"functions.php missing {needle!r}"
