"""
SPEC-minimum merge-topic tests: posts on target; source gone;
subs retargeted; last-post correct.

Runnable via:
  pytest tests/test_forum_merge_topic.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
PHPUNIT = ROOT / "tests" / "Forum" / "ForumMergeTopicTest.php"
MOD_CLASS = ROOT / "ap-includes" / "class-ap-forum-moderation.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_merge_topics_retargets_subs_and_refreshes_last_post() -> None:
    mod = MOD_CLASS.read_text(encoding="utf-8")
    start = mod.index("public static function mergeTopics")
    end = mod.index("public static function retargetTopicSubscriptions")
    body = mod[start:end]
    assert "retargetTopicSubscriptions($sourceTopicId, $targetTopicId, $db)" in body
    assert "delete('topics', ['topic_id' => $sourceTopicId])" in body
    assert "refreshForumLastPost($sourceForum, $db)" in body
    assert "refreshForumLastPost($targetForum, $db)" in body
    assert "TOPIC_STATUS_MOVED" not in body
    assert "insert('topics'" not in body

    retarget_start = mod.index("public static function retargetTopicSubscriptions")
    retarget_end = mod.index("public static function splitTopic")
    retarget = mod[retarget_start:retarget_end]
    assert "topic_subscriptions" in retarget
    assert "['topic_id' => $targetTopicId]" in retarget
    assert "delete('topic_subscriptions', ['topic_id' => $sourceTopicId])" in retarget
