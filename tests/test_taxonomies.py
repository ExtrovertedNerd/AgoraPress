"""
Smoke tests for AgoraPress taxonomies (categories, tags, custom).

Runnable via:
  pytest tests/test_taxonomies.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
INCLUDES = ROOT / "ap-includes"
ADMIN = ROOT / "ap-admin"
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
BOOTSTRAP = ROOT / "ap-includes" / "bootstrap.php"
VERSION = ROOT / "ap-includes" / "version.php"
MIGRATIONS = ROOT / "ap-includes" / "schema" / "migrations"
STRUCTURE = ROOT / "tests" / "Structure" / "assert-structure.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_default_badge_phpunit_cases() -> None:
    """Phase 2: Categories list keeps the — Default badge on the current default."""
    src = (ROOT / "tests" / "Admin" / "AdminTermsTest.php").read_text(
        encoding="utf-8"
    )
    for needle in (
        "function testDefaultBadgeStaysOnCurrentDefaultCategory",
        "function testDefaultBadgeIsAbsentFromTagsList",
        "function testSetAsDefaultRowActionUpdatesDefaultCategory",
        "function testSetAsDefaultMakesPreviousDefaultDeletable",
        "function testSetAsDefaultRequiresNonce",
        "function testSetAsDefaultRequiresManageCategories",
        "function testPostsMoveConfirmMessageCopy",
        "function testDeleteLinkConfirmsWhenCategoryHasPosts",
        "function testDeleteLinkOmitsConfirmWhenCategoryHasNoPosts",
        "function testDeleteLinkConfirmsSingularAndUsesNewDefaultName",
        "function testTagDeleteLinkDoesNotConfirmCategoryReassign",
        "— Default",
        "Set as default",
        "will move to",
    ):
        assert needle in src, f"Expected {needle!r} in AdminTermsTest.php"

def test_procedural_taxonomy_helpers() -> None:
    src = FUNCTIONS.read_text(encoding="utf-8")
    for fn in (
        "function ap_register_taxonomy",
        "function ap_get_taxonomy",
        "function ap_taxonomy_exists",
        "function ap_insert_term",
        "function ap_update_term",
        "function ap_delete_term",
        "function ap_get_term",
        "function ap_get_terms",
        "function ap_set_object_terms",
        "function ap_get_object_terms",
        "function ap_set_post_categories",
        "function ap_set_post_tags",
        "function ap_get_post_categories",
        "function ap_get_post_tags",
        "function ap_ensure_default_category",
    ):
        assert fn in src, f"Expected {fn!r} in functions.php"

def test_db_version_is_at_least_three() -> None:
    src = VERSION.read_text(encoding="utf-8")
    # Taxonomies ship at schema v3; later migrations may bump further.
    assert "AP_DB_VERSION" in src
    import re

    m = re.search(r"define\('AP_DB_VERSION',\s*'(\d+)'\)", src)
    assert m is not None
    assert int(m.group(1)) >= 3

def test_query_supports_taxonomy_vars() -> None:
    src = (INCLUDES / "class-ap-query.php").read_text(encoding="utf-8")
    for needle in (
        "'cat'",
        "'category_name'",
        "'category__in'",
        "'tag'",
        "'tag_id'",
        "'tax_query'",
        "is_category",
        "is_tag",
        "is_tax",
        "buildTaxonomyWhere",
    ):
        assert needle in src, f"Expected {needle!r} in AP_Query"
