"""
Smoke tests for full forum moderation tools (schema v8).

Runnable via:
  pytest tests/test_forum_moderation.py -v
"""

from __future__ import annotations

import re
import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MIGRATIONS = ROOT / "ap-includes" / "schema" / "migrations"
VERSION = ROOT / "ap-includes" / "version.php"
DB_CLASS = ROOT / "ap-includes" / "class-ap-db.php"
MIGRATOR = ROOT / "ap-includes" / "class-ap-migrator.php"
MOD_CLASS = ROOT / "ap-includes" / "class-ap-forum-moderation.php"
FORUM_CLASS = ROOT / "ap-includes" / "class-ap-forum.php"
PHPUNIT = ROOT / "tests" / "Forum" / "ForumModerationTest.php"
LOAD_CONFIG = ROOT / "ap-includes" / "load-config.php"
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
BOOTSTRAP = ROOT / "ap-includes" / "bootstrap.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_migration_and_class_exist() -> None:
    assert (MIGRATIONS / "0008_forum_moderation.php").is_file()
    assert MOD_CLASS.is_file()

def test_db_version_at_least_eight() -> None:
    src = VERSION.read_text(encoding="utf-8")
    # Moderation tables landed at v8; later migrations may bump further.
    assert "AP_DB_VERSION" in src
    assert "Version 8" in src
    m = re.search(r"define\('AP_DB_VERSION',\s*'(\d+)'\)", src)
    assert m is not None
    assert int(m.group(1)) >= 8

def test_migration_0008_surface() -> None:
    mig = MIGRATIONS / "0008_forum_moderation.php"
    src = mig.read_text(encoding="utf-8")
    for needle in (
        "AP_Migration_0008_Forum_Moderation",
        "warnings",
        "bans",
        "warning_id",
        "ban_id",
        "ban_type",
        "ENGINE=InnoDB",
        "BIGSERIAL",
        "AUTOINCREMENT",
    ):
        assert needle in src, f"Expected {needle} in 0008 migration"

def test_phpunit_move_invariants() -> None:
    phpunit = PHPUNIT.read_text(encoding="utf-8")
    for needle in (
        "function testMoveTopicAdjustsCounters",
        "function testMoveTopicKeepsUniquifiedSlugAndSubscriptionsOnDestCollision",
        "function testMoveTopicRefusesCategoryAndMissingDestCap",
        "topic_slug",
        "isSubscribed",
        "PERM_MODERATE",
        "FORUM_TYPE_CATEGORY",
        "last_topic_id",
        "last_post_id",
        "EMPTY_DATETIME",
    ):
        assert needle in phpunit, f"Expected {needle} in ForumModerationTest"

    spec = (ROOT / "tests" / "Forum" / "ForumMoveTopicTest.php").read_text(encoding="utf-8")
    for needle in (
        "function testMoveTopicUpdatesDestCounters",
        "function testMoveTopicRefusesCategory",
        "function testMoveTopicRefusesMissingDestCap",
        "function testMoveTopicKeepsSlugUnchanged",
    ):
        assert needle in spec, f"Expected {needle} in ForumMoveTopicTest"

    merge_spec = (ROOT / "tests" / "Forum" / "ForumMergeTopicTest.php").read_text(
        encoding="utf-8"
    )
    for needle in (
        "function testMergeTopicsMovesPostsOntoTarget",
        "function testMergeTopicsRemovesSourceTopic",
        "function testMergeTopicsRetargetsSubscriptions",
        "function testMergeTopicsRefreshesLastPost",
    ):
        assert needle in merge_spec, f"Expected {needle} in ForumMergeTopicTest"

def test_moderation_class_api() -> None:
    src = MOD_CLASS.read_text(encoding="utf-8")
    for needle in (
        "class AP_Forum_Moderation",
        "function lockTopic",
        "function unlockTopic",
        "function softDeleteTopic",
        "function restoreTopic",
        "function moveTopic",
        "function userCanMoveTopic",
        "function listMoveDestinations",
        "function userCanMergeTopic",
        "function listMergeTargets",
        "function retargetTopicSubscriptions",
        "function mergeTopics",
        "function userCanSplitTopic",
        "function listSplitDestinations",
        "function splitTopic",
        "function softDeletePost",
        "function restorePost",
        "function editPost",
        "function createReport",
        "function hasOpenReport",
        "function openReportObjectIdSet",
        "function isReportFlooding",
        "function resolveReport",
        "function dismissReport",
        "function issueWarning",
        "function revokeWarning",
        "function banUser",
        "function suspendUser",
        "function unbanUser",
        "function isUserBanned",
        "function banIp",
        "function isIpBanned",
        "REPORT_STATUS_OPEN",
        "BAN_TYPE_USER",
        "WARNING_STATUS_ACTIVE",
    ):
        assert needle in src, f"Expected {needle} in AP_Forum_Moderation"

def test_wired_into_bootstrap_functions_tables() -> None:
    boot = BOOTSTRAP.read_text(encoding="utf-8")
    assert "class-ap-forum-moderation.php" in boot

    funcs = FUNCTIONS.read_text(encoding="utf-8")
    for needle in (
        "function ap_lock_topic",
        "function ap_move_topic",
        "function ap_forum_user_can_move_topic",
        "function ap_forum_move_destinations",
        "function ap_forum_move_topic_form_html",
        "function ap_forum_user_can_merge_topic",
        "function ap_forum_merge_targets",
        "function ap_forum_merge_topic_form_html",
        "function ap_forum_user_can_split_topic",
        "function ap_forum_split_destinations",
        "function ap_forum_split_topic_form_html",
        "function ap_forum_report_post_form_html",
        "function ap_forum_has_open_report",
        "function ap_forum_is_report_flooding",
        "function ap_merge_topics",
        "function ap_split_topic",
        "function ap_soft_delete_topic",
        "function ap_restore_topic",
        "function ap_create_report",
        "function ap_issue_warning",
        "function ap_ban_user",
        "function ap_unban_user",
        "function ap_is_user_banned",
    ):
        assert needle in funcs, f"Expected {needle} in functions.php"

    lc = LOAD_CONFIG.read_text(encoding="utf-8")
    assert "warnings" in lc
    assert "bans" in lc

    forum = FORUM_CLASS.read_text(encoding="utf-8")
    assert "'warnings'" in forum or '"warnings"' in forum
    assert "'bans'" in forum or '"bans"' in forum

    db = DB_CLASS.read_text(encoding="utf-8")
    assert "public string $warnings" in db
    assert "public string $bans" in db
