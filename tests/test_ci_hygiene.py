"""
CI must stay hard-fail. Do not mute jobs or hide tests to look green.

Not a charter to zero PHPCS warnings. Line-length stays advisory.

Runnable via:
  pytest tests/test_ci_hygiene.py -v
"""

from __future__ import annotations

import json
import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CI_YML = ROOT / ".github" / "workflows" / "ci.yml"
PHPUNIT_XML = ROOT / "phpunit.xml.dist"
PHPSTAN_NEON = ROOT / "phpstan.neon.dist"
PHPCS_XML = ROOT / "phpcs.xml.dist"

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

def test_github_workflow_hard_fails_phpunit_phpcs_phpstan() -> None:
    assert CI_YML.is_file(), "Missing .github/workflows/ci.yml"
    text = CI_YML.read_text(encoding="utf-8")
    # Only the pytest step may soft-fail, and only with its tracked-debt note
    # (Ken, 2026-11-20: warn-only first, flip to a hard gate after a green week).
    soft = re.findall(r"continue-on-error", text, flags=re.I)
    assert len(soft) <= 1
    if soft:
        assert re.search(
            r"# Warn-only first \(Ken, 2026-11-20\)[^\n]*\n\s*- name: pytest \(warn-only\)\n\s*continue-on-error: true\n",
            text,
        ), "continue-on-error is only allowed on the tracked pytest step"
    assert "composer test" in text
    assert "composer cs:check" in text
    assert "composer analyse" in text
    assert '"8.2"' in text
    assert '"8.3"' in text
    assert '"8.4"' in text

def test_phpunit_keeps_fail_on_risky_and_does_not_exclude_tests() -> None:
    text = PHPUNIT_XML.read_text(encoding="utf-8")
    assert 'failOnRisky="true"' in text
    assert 'failOnWarning="true"' in text
    assert "<exclude" not in text
    assert '<directory suffix="Test.php">tests</directory>' in text

def test_phpcs_line_length_warnings_remain_advisory() -> None:
    path = ROOT / "phpcs.xml.dist"
    text = path.read_text(encoding="utf-8")
    assert re.search(
        r'<config\s+name="ignore_warnings_on_exit"\s+value="1"\s*/>',
        text,
    ), "Advisory PHPCS warnings must not fail CI"
    assert "Generic.Files.LineLength" in text
    assert "lineLimit" in text

def test_phpstan_level_is_not_raised_as_a_ci_green_charter() -> None:
    text = (ROOT / "phpstan.neon.dist").read_text(encoding="utf-8")
    assert re.search(r"^    level:\s*3\s*$", text, flags=re.M), (
        "Do not raise PHPStan level as a substitute CI-green charter"
    )

def test_composer_scripts_do_not_swallow_failures_or_hide_suites() -> None:
    composer = json.loads((ROOT / "composer.json").read_text(encoding="utf-8"))
    scripts = composer["scripts"]
    for name in ("test", "cs:check", "analyse"):
        cmd = scripts[name]
        if isinstance(cmd, list):
            cmd = "\n".join(cmd)
        assert "|| true" not in cmd, f"composer {name} must not swallow failures"
        assert "--filter" not in cmd, f"composer {name} must not hide suites"
        assert re.search(r"--exclude[^-]", cmd) is None, (
            f"composer {name} must not exclude tests to look green"
        )
    assert scripts["test"] == "phpunit"
    assert scripts["cs:check"] == "phpcs"
    assert "phpstan analyse" in scripts["analyse"]

def test_github_workflow_run_steps_do_not_swallow_failures() -> None:
    text = CI_YML.read_text(encoding="utf-8")
    assert "|| true" not in text
    assert re.search(r"composer test\s+--", text) is None

def test_phpstan_does_not_hide_core_or_raise_level_to_look_green() -> None:
    text = PHPSTAN_NEON.read_text(encoding="utf-8")
    assert re.search(r"^    ignoreErrors:", text, flags=re.M) is None, (
        "Do not add PHPStan ignoreErrors as a substitute CI-green charter"
    )
    assert "reportUnmatchedIgnoredErrors: true" in text
    assert "- ap-includes\n" in text
    assert "- ap-includes/compatibility/*" in text
    assert "class-ap-forum-notify" not in text

def test_phpcs_does_not_exclude_product_paths_to_look_green() -> None:
    text = PHPCS_XML.read_text(encoding="utf-8")
    assert "<exclude-pattern>*/vendor/*</exclude-pattern>" in text
    assert "<exclude-pattern>*/ap-content/*</exclude-pattern>" in text
    assert "<exclude-pattern>*/.hephaestus/*</exclude-pattern>" in text
    assert "<exclude-pattern>*/node_modules/*</exclude-pattern>" in text
    assert "ap-includes/*" not in text
    assert "*/tests/*" not in text

def test_charter_spec_methods_are_not_skipped() -> None:
    for relative, method in SPEC_PHPUNIT:
        path = ROOT / relative
        src = path.read_text(encoding="utf-8")
        assert f"function {method}" in src
        match = re.search(
            rf"function\s+{re.escape(method)}\s*\([^)]*\)\s*(?::\s*\w+\s*)?\{{(.*?)"
            rf"(?=\n    public function |\n\}}\s*\Z)",
            src,
            flags=re.S,
        )
        assert match, f"Could not isolate {method} in {relative}"
        assert "markTestSkipped" not in match.group(1), (
            f"{relative}::{method} must not skip to look green"
        )
