"""
Smoke tests for README.md (vision summary + quick-start).

Runnable via:
  pytest tests/test_readme.py -v
"""

from __future__ import annotations

from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
README = ROOT / "README.md"

# Headings / sections expected for Phase 0 acceptance of this task.

# Vision / product pillars that must be discoverable from the public README.
REQUIRED_PHRASES = (
    "free forever",
    "no telemetry",
    "Classic WordPress Theme Compatibility",
    "Static Pages",
    "Blog",
    "Forum",
    "docker compose",
    "ap-config-sample.php",
    "ap_",
    "PHP 8.2",
    "GPLv2",
    "0.3.13-beta",
    "Tools → Analytics",
    "analytics_enabled",
)


def test_readme_exists() -> None:
    assert README.is_file()
