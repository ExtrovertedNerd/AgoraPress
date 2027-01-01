"""
Smoke tests for Phase 7 integration suites.

Runnable via:
  pytest tests/test_integration_suite.py -v
"""

from __future__ import annotations

from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
ROLES_CAPS = ROOT / "tests" / "Integration" / "RolesCapsContentTest.php"
PHPUNIT_XML = ROOT / "phpunit.xml.dist"

def test_roles_caps_content_integration() -> None:
    src = ROLES_CAPS.read_text(encoding="utf-8")
    for needle in (
        "testRoleCapabilitiesDifferAcrossRoles",
        "testAuthorCanCreateBlogPostSubscriberCannotPublishCap",
        "testSharedUserCanPostInForum",
        "AP_Roles",
        "AP_Forum",
        "publish_posts",
    ):
        assert needle in src, f"Expected {needle!r} in RolesCapsContentTest"
