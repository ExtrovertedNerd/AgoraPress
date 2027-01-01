"""
SPEC-minimum tests for the 0.3.10-beta charter plus 0.3.11-beta last-post,
move, merge, split, and report cases must exist and pass.

Runnable via:
  pytest tests/test_charter_spec.py -v
"""

from __future__ import annotations

import re
import shutil
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]

# SPEC “Tests (minimum)” → suite file + method.
SPEC_PHPUNIT: list[tuple[str, str]] = [
    (
        "tests/Content/ContentFormatTest.php",
        "testSpoilerFormatMarkupToDetails",
    ),
    (
        "tests/Content/ContentFormatTest.php",
        "testSpoilerEmptyBodyRendersNothing",
    ),
    (
        "tests/Content/ContentFormatTest.php",
        "testSpoilerDefaultLabelAndTitleAttribute",
    ),
    (
        "tests/Template/TemplateTagsTest.php",
        "testExcerptStripsSpoilerInnerText",
    ),
    (
        "tests/Feed/FeedTest.php",
        "testRssAndAtomStripSpoilerInnerText",
    ),
    (
        "tests/Editor/EditorTest.php",
        "testSpoilerButtonWrapsVisualAndInsertsShortcodeInText",
    ),
    (
        "tests/Editor/EditorTest.php",
        "testSpoilerToolbarIsSharedOnPostPageCommentForum",
    ),
    (
        "tests/Admin/AdminPostsTest.php",
        "testCreateAsOtherAuthor",
    ),
    (
        "tests/Admin/AdminPostsTest.php",
        "testUpdateAsOtherAuthor",
    ),
    (
        "tests/Admin/AdminPostsTest.php",
        "testNoCapCannotReassignAuthor",
    ),
    (
        "tests/Admin/AdminPostsTest.php",
        "testCraftedPostAuthorIgnored",
    ),
    (
        "tests/Forum/ForumNotifyEnqueueTest.php",
        "testSiteOffReplyPostDoesNotEnqueue",
    ),
    (
        "tests/Forum/ForumNotifyWorkerTest.php",
        "testUserOffWorkerDoesNotSend",
    ),
    (
        "tests/Forum/ForumNotifyWorkerTest.php",
        "testPosterExcludedFromWorkerMail",
    ),
    (
        "tests/Forum/ForumNotifyWorkerTest.php",
        "testWorkerDropsLostViewForum",
    ),
    (
        "tests/Database/TopicSubscriptionsMigrationTest.php",
        "testUniqueConstraintAndAddRemovePair",
    ),
    (
        "tests/Forum/ForumNotifyWorkerTest.php",
        "testSignedTokenUnsubscribesOneTopicWithoutSession",
    ),
    (
        "tests/Forum/ForumNotifyWorkerTest.php",
        "testWorkerLeavesRateLimitMailAlone",
    ),
    (
        "tests/Database/TopicSubscriptionsMigrationTest.php",
        "testMigrateFromSchema12CreatesSubscriptionsTable",
    ),
    (
        "tests/Database/TopicSubscriptionsMigrationTest.php",
        "testUpIsIdempotentWhenTableAlreadyExists",
    ),
    (
        "tests/Comment/CommentsTemplateTest.php",
        "testNoThemeFileStillRendersFallbackForm",
    ),
    (
        "tests/Comment/CommentsTemplateTest.php",
        "testNonSingularPrintsEmptyCommentsMarkup",
    ),
    (
        "tests/Comment/CommentsTemplateTest.php",
        "testAgoraSingleRendersExactlyOneCommentForm",
    ),
    (
        "tests/Forum/ForumLastPostTest.php",
        "testTwoTopicsDeleteNewestThenBothLeavesOlderThenEmptyWithoutDeadPermalink",
    ),
    (
        "tests/Forum/ForumLastPostTest.php",
        "testTwoTopicsForceDeleteNewestThenBothLeavesOlderThenEmptyWithoutDeadPermalink",
    ),
    (
        "tests/Forum/ForumMoveTopicTest.php",
        "testMoveTopicUpdatesDestCounters",
    ),
    (
        "tests/Forum/ForumMoveTopicTest.php",
        "testMoveTopicRefusesCategory",
    ),
    (
        "tests/Forum/ForumMoveTopicTest.php",
        "testMoveTopicRefusesMissingDestCap",
    ),
    (
        "tests/Forum/ForumMoveTopicTest.php",
        "testMoveTopicKeepsSlugUnchanged",
    ),
    (
        "tests/Forum/ForumMergeTopicTest.php",
        "testMergeTopicsMovesPostsOntoTarget",
    ),
    (
        "tests/Forum/ForumMergeTopicTest.php",
        "testMergeTopicsRemovesSourceTopic",
    ),
    (
        "tests/Forum/ForumMergeTopicTest.php",
        "testMergeTopicsRetargetsSubscriptions",
    ),
    (
        "tests/Forum/ForumMergeTopicTest.php",
        "testMergeTopicsRefreshesLastPost",
    ),
    (
        "tests/Forum/ForumSplitTopicTest.php",
        "testSplitTopicMovesSelectedPostsOntoNewTopic",
    ),
    (
        "tests/Forum/ForumSplitTopicTest.php",
        "testSplitTopicKeepsAtLeastOnePostOnOriginal",
    ),
    (
        "tests/Forum/ForumSplitTopicTest.php",
        "testSplitTopicRefreshesLastPost",
    ),
    (
        "tests/Forum/ForumReportPostTest.php",
        "testLoggedInMemberCreatesOneOpenPostReport",
    ),
    (
        "tests/Forum/ForumReportPostTest.php",
        "testGuestCannotReportPost",
    ),
    (
        "tests/Forum/ForumReportPostTest.php",
        "testDuplicateOpenReportRefused",
    ),
]

def _php_bin() -> str:
    return shutil.which("php") or "php"

CHARTER_META = "tests/Integration/CharterSpecTest.php"


def test_charter_spec_phpunit_methods_exist() -> None:
    for relative, method in SPEC_PHPUNIT:
        path = ROOT / relative
        assert path.is_file(), f"Missing {relative}"
        src = path.read_text(encoding="utf-8")
        needle = f"function {method}"
        assert needle in src, f"Expected {needle!r} in {relative}"
    meta = ROOT / CHARTER_META
    assert meta.is_file(), f"Missing {CHARTER_META}"
    src = meta.read_text(encoding="utf-8")
    assert "function testSpecMinimumCaseExists" in src
    assert "function testPhpunitDiscoversSpecMinimumCases" in src
    php_pairs = re.findall(
        r"'((?:tests/)[^']+Test\.php)',\s*'(test[A-Za-z0-9]+)'",
        src,
    )
    assert php_pairs == SPEC_PHPUNIT, (
        "tests/test_charter_spec.py SPEC_PHPUNIT must match "
        "CharterSpecTest::specMinimumCaseProvider"
    )
