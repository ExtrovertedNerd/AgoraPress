"""
Smoke tests for private messaging (AP_Private_Message).

Runnable via:
  pytest tests/test_private_messaging.py -v
"""

from __future__ import annotations

import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
MIGRATIONS = ROOT / "ap-includes" / "schema" / "migrations"
PM_CLASS = ROOT / "ap-includes" / "class-ap-private-message.php"
FUNCTIONS = ROOT / "ap-includes" / "functions.php"
BOOTSTRAP = ROOT / "ap-includes" / "bootstrap.php"
INSTALLER = ROOT / "ap-includes" / "class-ap-installer.php"
LOAD_CONFIG = ROOT / "ap-includes" / "load-config.php"

def _php_bin() -> str:
    return shutil.which("php") or "php"

def test_messages_table_in_migration_0005() -> None:
    src = (MIGRATIONS / "0005_forum_tables.php").read_text(encoding="utf-8")
    for needle in (
        "messages",
        "message_id",
        "sender_id",
        "recipient_id",
        "parent_id",
        "message_content",
        "sender_deleted",
        "recipient_deleted",
        "read_at",
    ):
        assert needle in src, f"Expected {needle} in 0005 messages schema"

def test_pm_class_api() -> None:
    src = PM_CLASS.read_text(encoding="utf-8")
    for needle in (
        "class AP_Private_Message",
        "OPTION_ENABLED",
        "forum_private_messaging_enabled",
        "function isEnabled",
        "function isAvailable",
        "function userCanSend",
        "function userCanView",
        "function send",
        "function reply",
        "function get",
        "function getForUser",
        "function getInbox",
        "function getOutbox",
        "function getUnread",
        "function countUnread",
        "function getThread",
        "function markRead",
        "function markUnread",
        "function deleteForUser",
        "function forceDelete",
        "function query",
        "function formatContent",
        "function getFolderDisplay",
        "function getThreadDisplay",
        "FOLDER_INBOX",
        "FOLDER_OUTBOX",
    ):
        assert needle in src, f"Expected {needle} in AP_Private_Message"

def test_wired_into_bootstrap_functions_installer() -> None:
    boot = BOOTSTRAP.read_text(encoding="utf-8")
    assert "class-ap-private-message.php" in boot

    funcs = FUNCTIONS.read_text(encoding="utf-8")
    for needle in (
        "function ap_private_messaging_enabled",
        "function ap_user_can_send_pm",
        "function ap_send_private_message",
        "function ap_reply_private_message",
        "function ap_get_private_message",
        "function ap_get_pm_inbox",
        "function ap_get_pm_outbox",
        "function ap_count_unread_pms",
        "function ap_get_pm_thread",
        "function ap_mark_pm_read",
        "function ap_delete_private_message",
        "function ap_get_pm_folder_display",
        "function ap_format_private_message",
    ):
        assert needle in funcs, f"Expected {needle} in functions.php"

    inst = INSTALLER.read_text(encoding="utf-8")
    assert "forum_private_messaging_enabled" in inst

    lc = LOAD_CONFIG.read_text(encoding="utf-8")
    assert "messages" in lc
