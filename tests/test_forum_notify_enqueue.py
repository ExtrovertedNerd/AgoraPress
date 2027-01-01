"""
Smoke tests: approved reply POST enqueues topic_id + reply_post_id, no SMTP.

Runnable via:
  pytest tests/test_forum_notify_enqueue.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
NOTIFY = ROOT / "ap-includes" / "class-ap-forum-notify.php"
FRONT = ROOT / "ap-includes" / "class-ap-forum-front.php"
BOOTSTRAP = ROOT / "ap-includes" / "bootstrap.php"
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
INDEX = ROOT / "index.php"
CRON = ROOT / "ap-includes" / "class-ap-cron.php"
PHPUNIT = ROOT / "tests" / "Forum" / "ForumNotifyEnqueueTest.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_notify_enqueue_api() -> None:
    src = NOTIFY.read_text(encoding="utf-8")
    for needle in (
        "function enqueueReply",
        "function maybeEnqueueApprovedReply",
        "function registerHooks",
        "ap_forum_post_approved",
        "CRON_HOOK",
        "ap_forum_topic_notify",
        "topic_id",
        "reply_post_id",
        "scheduleSingle",
        "Does not send mail",
        "does not spawn cron",
        "ap_forum_post_inserted",
    ):
        assert needle in src, f"AP_Forum_Notify missing {needle!r}"
    enqueue_fn = src.split("function enqueueReply", 1)[1].split(
        "function maybeEnqueueApprovedReply", 1
    )[0]
    assert "AP_Cron::spawn(" not in enqueue_fn
    assert "AP_Mail::send(" not in enqueue_fn
    assert "runDue(" not in enqueue_fn

def test_front_reply_enqueues_without_mail() -> None:
    src = FRONT.read_text(encoding="utf-8")
    assert "maybeEnqueueApprovedReply" in src
    assert "enqueueReply" in src
    assert "No N SMTP" in src or "no N SMTP" in src
    assert "AP_Mail::send" not in src
    assert "AP_Cron::spawn" not in src

    handle = src.split("function handleReply", 1)[1].split("function handleEditPost", 1)[0]
    assert "maybeEnqueueApprovedReply" in handle
    assert "enqueueReply" in handle
    assert "AP_Mail" not in handle
    assert "AP_Cron::spawn" not in handle
    assert "runDue(" not in handle

def test_functions_helper() -> None:
    functions = FUNCTIONS.read_text(encoding="utf-8")
    assert "function ap_forum_notify_enqueue_reply" in functions
    assert "function ap_forum_notify_maybe_enqueue_approved_reply" in functions
    assert "Does not send mail" in functions
    assert "Does not spawn cron" in functions

if __name__ == "__main__":
    raise SystemExit(__import__("pytest").main([__file__, "-v"]))
