"""
Smoke tests for Phase 1 board helpers (stats, row payload, read markers).

Runnable via:
  pytest tests/test_forum_board_helpers.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
FORUM_CLASS = ROOT / "ap-includes" / "class-ap-forum.php"
STATS_CLASS = ROOT / "ap-includes" / "class-ap-forum-stats.php"
READ_CLASS = ROOT / "ap-includes" / "class-ap-forum-read.php"
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
MIGRATIONS = ROOT / "ap-includes" / "schema" / "migrations"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_forum_stats_board_api_surface() -> None:
    src = STATS_CLASS.read_text(encoding="utf-8")
    for needle in (
        "class AP_Forum_Stats",
        "function getBoardStats",
        "function getTotalTopics",
        "function getTotalPosts",
        "function getTotalMembers",
        "function getBoardStatsFromForumCounters",
        "function emptyBoardStats",
        "function getAuthorPanelStats",
        "function getAuthorPanelStatsForUsers",
        "function queryLikesGiven",
        "function queryLikesReceived",
        "Total Topics",
        "Total Posts",
        "Total Members",
    ):
        assert needle in src, f"Expected {needle!r} in class-ap-forum-stats.php"

def test_forum_row_and_icon_helpers_surface() -> None:
    src = FORUM_CLASS.read_text(encoding="utf-8")
    for needle in (
        "function forumToDisplayRow",
        "function topicToDisplayRow",
        "function buildForumLastPostPayload",
        "function buildForumRowPreload",
        "function getAuthorDisplayNames",
        "function getTopicsByIds",
        "function forumIconType",
        "function topicIconType",
        "function isForumClosed",
        "function getIndexData",
        "no N+1",
        "function buildQuoteMarkup",
        "function getQuoteMarkupForPost",
        "can_quote",
        "icon_type",
        "is_unread",
        "is_closed",
        "is_empty",
        "last_post",
    ):
        assert needle in src, f"Expected {needle!r} in class-ap-forum.php"

def test_quote_helpers_in_functions_php() -> None:
    src = FUNCTIONS.read_text(encoding="utf-8")
    assert "function ap_forum_build_quote_markup" in src
    assert "function ap_forum_quote_for_post" in src

if __name__ == "__main__":
    raise SystemExit(__import__("pytest").main([__file__, "-v"]))
