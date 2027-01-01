"""
Smoke tests for optional sample content (installer seeder).

Runnable via:
  pytest tests/test_sample_content.py -v
"""

from __future__ import annotations

from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SAMPLE = ROOT / "ap-includes" / "class-ap-sample-content.php"
INSTALLER = ROOT / "ap-includes" / "class-ap-installer.php"
CLI = ROOT / "ap-includes" / "class-ap-cli-install.php"
INSTALL_UI = ROOT / "install" / "index.php"
STRUCTURE = ROOT / "tests" / "Structure" / "assert-structure.php"

def test_installer_accepts_sample_content_option() -> None:
    src = INSTALLER.read_text(encoding="utf-8")
    assert "sample_content" in src
    assert "AP_Sample_Content" in src
    assert "class-ap-sample-content.php" in src
