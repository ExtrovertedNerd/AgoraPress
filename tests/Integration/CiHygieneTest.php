<?php

/**
 * Lock GitHub CI as hard-fail. Do not mute jobs or hide tests to look green.
 *
 * This is not a charter to drive PHPCS warnings to zero. Line-length remains
 * advisory (phpcs.xml.dist ignore_warnings_on_exit). Pre-existing skips stay.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class CiHygieneTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testGithubWorkflowHardFailsPhpunitPhpcsPhpstan(): void
    {
        $path = $this->root . '/.github/workflows/ci.yml';
        $this->assertFileIsReadable($path, 'Missing .github/workflows/ci.yml');
        $raw = (string) file_get_contents($path);

        // Only the pytest step may soft-fail, and only with its tracked-debt
        // note (Ken, 2026-11-20: warn-only first, then a hard gate).
        $soft = preg_match_all('/continue-on-error/i', $raw);
        $this->assertLessThanOrEqual(1, $soft, 'CI must not soft-fail jobs without tracked debt');
        if ($soft === 1) {
            $this->assertMatchesRegularExpression(
                '/# Warn-only first \\(Ken, 2026-11-20\\)[^\\n]*\\n\\s*- name: pytest \\(warn-only\\)\\n'
                . '\\s*continue-on-error: true\\n/',
                $raw,
                'continue-on-error is only allowed on the tracked pytest step'
            );
        }
        $this->assertStringContainsString('composer test', $raw);
        $this->assertStringContainsString('composer cs:check', $raw);
        $this->assertStringContainsString('composer analyse', $raw);
        $this->assertStringContainsString('"8.2"', $raw);
        $this->assertStringContainsString('"8.3"', $raw);
        $this->assertStringContainsString('"8.4"', $raw);
        $this->assertDoesNotMatchRegularExpression(
            '/runs-on:\s*ubuntu-latest\b/',
            $raw,
            'Pin runs-on. ubuntu-latest changes libzip out from under the suite'
        );
        $this->assertMatchesRegularExpression(
            '/runs-on:\s*ubuntu-24\.04\b/',
            $raw,
            'CI must run on the pinned ubuntu-24.04 image'
        );
    }

    public function testPrePushHookRunsTestCsAndAnalyse(): void
    {
        $path = $this->root . '/.githooks/pre-push';
        $this->assertFileIsReadable($path);
        $this->assertTrue(is_executable($path), 'pre-push must be executable');
        $raw = (string) file_get_contents($path);

        $this->assertStringNotContainsString(
            '|| true',
            $raw,
            'pre-push must not swallow a failed composer command'
        );
        $this->assertMatchesRegularExpression('/^composer test$/m', $raw);
        $this->assertMatchesRegularExpression('/^composer cs:check$/m', $raw);
        $this->assertMatchesRegularExpression('/^composer analyse$/m', $raw);
        $this->assertStringContainsString(
            'COMPOSER_PROCESS_TIMEOUT=0',
            $raw,
            'pre-push must not let Composer stop the suite at its 300s default'
        );

        $composerPath = $this->root . '/composer.json';
        $composer = json_decode((string) file_get_contents($composerPath), true);
        $this->assertIsArray($composer);
        $config = $composer['config'] ?? [];
        $this->assertIsArray($config);
        $this->assertSame(
            0,
            $config['process-timeout'] ?? null,
            'composer test must be allowed to outlive the 300s script default'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/composer test\s+--/',
            $raw,
            'pre-push must not hide PHPUnit suites behind extra flags'
        );
    }

    public function testPhpunitKeepsFailOnRiskyAndDoesNotExcludeTests(): void
    {
        $path = $this->root . '/phpunit.xml.dist';
        $this->assertFileIsReadable($path);
        $raw = (string) file_get_contents($path);

        $this->assertStringContainsString('failOnRisky="true"', $raw);
        $this->assertStringContainsString('failOnWarning="true"', $raw);
        $this->assertStringNotContainsString(
            '<exclude',
            $raw,
            'phpunit.xml.dist must not exclude suites to look green'
        );
        $this->assertStringContainsString(
            '<directory suffix="Test.php">tests</directory>',
            $raw
        );
    }

    public function testPhpcsLineLengthWarningsRemainAdvisory(): void
    {
        $path = $this->root . '/phpcs.xml.dist';
        $this->assertFileIsReadable($path);
        $raw = (string) file_get_contents($path);

        $this->assertMatchesRegularExpression(
            '/<config\s+name="ignore_warnings_on_exit"\s+value="1"\s*\/>/',
            $raw,
            'Advisory PHPCS warnings must not fail CI (not a zero-warning charter)'
        );
        $this->assertStringContainsString('Generic.Files.LineLength', $raw);
        $this->assertStringContainsString(
            'lineLimit',
            $raw,
            'Line-length stays a warning with a limit, not a hard error charter'
        );
    }

    public function testPhpstanLevelIsNotRaisedAsACiGreenCharter(): void
    {
        $path = $this->root . '/phpstan.neon.dist';
        $this->assertFileIsReadable($path);
        $raw = (string) file_get_contents($path);

        $this->assertMatchesRegularExpression(
            '/^    level:\s*3\s*$/m',
            $raw,
            'Do not raise PHPStan level as a substitute CI-green charter'
        );
    }

    public function testComposerScriptsDoNotSwallowFailuresOrHideSuites(): void
    {
        $path = $this->root . '/composer.json';
        $this->assertFileIsReadable($path);
        $composer = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($composer);
        $scripts = $composer['scripts'] ?? [];
        $this->assertIsArray($scripts);

        foreach (['test', 'cs:check', 'analyse'] as $name) {
            $this->assertArrayHasKey($name, $scripts, "Missing composer script {$name}");
            $cmd = $scripts[$name];
            if (is_array($cmd)) {
                $cmd = implode("\n", $cmd);
            }
            $this->assertIsString($cmd, "composer script {$name} must be a string or list");
            $this->assertStringNotContainsString(
                '|| true',
                $cmd,
                "composer {$name} must not swallow a non-zero exit"
            );
            $this->assertStringNotContainsString(
                '--filter',
                $cmd,
                "composer {$name} must not hide suites behind --filter"
            );
            $this->assertDoesNotMatchRegularExpression(
                '/--exclude[^-]/',
                $cmd,
                "composer {$name} must not exclude tests to look green"
            );
        }

        $this->assertSame(
            'phpunit',
            $scripts['test'],
            'composer test must run the full PHPUnit suite'
        );
        $this->assertSame(
            'phpcs',
            $scripts['cs:check'],
            'composer cs:check must run phpcs (warnings stay advisory via phpcs.xml.dist)'
        );
        $this->assertStringContainsString('phpstan analyse', (string) $scripts['analyse']);
    }

    public function testGithubWorkflowRunStepsDoNotSwallowFailures(): void
    {
        $path = $this->root . '/.github/workflows/ci.yml';
        $raw = (string) file_get_contents($path);

        $this->assertStringNotContainsString(
            '|| true',
            $raw,
            'CI run steps must not swallow failures with || true'
        );
        $this->assertDoesNotMatchRegularExpression(
            '/composer test\s+--/',
            $raw,
            'CI must not pass extra phpunit flags that hide suites'
        );
    }

    public function testLastReleaseSuitesStayPresentAndDiscoverable(): void
    {
        $phpunit = $this->pathsFromFixture('last-release-phpunit-suites.txt');
        $pytest = $this->pathsFromFixture('last-release-pytest-files.txt');

        $this->assertSame(
            $phpunit,
            array_values(array_unique($phpunit)),
            'Do not pad the last-release PHPUnit lock with duplicate rows'
        );
        $this->assertSame(
            $pytest,
            array_values(array_unique($pytest)),
            'Do not pad the last-release pytest lock with duplicate rows'
        );
        $this->assertGreaterThanOrEqual(
            123,
            count($phpunit),
            'Do not shrink the PHPUnit lock (v0.3.10-beta + 0.3.11 charter) to look green'
        );
        $this->assertGreaterThanOrEqual(
            99,
            count($pytest),
            'Do not shrink the pytest lock (v0.3.10-beta + 0.3.11 charter) to look green'
        );

        foreach (
            [
                'tests/Comment/CommentsTemplateTest.php',
                'tests/Content/SpoilerStyleTest.php',
                'tests/Database/TopicSubscriptionsMigrationTest.php',
                'tests/Forum/ForumNotifyConfigTest.php',
                'tests/Forum/ForumNotifyEnqueueTest.php',
                'tests/Forum/ForumNotifySubscriptionsTest.php',
                'tests/Forum/ForumNotifyWorkerTest.php',
                'tests/Forum/ForumLastPostTest.php',
                'tests/Forum/ForumMoveTopicTest.php',
                'tests/Forum/ForumMergeTopicTest.php',
                'tests/Forum/ForumSplitTopicTest.php',
                'tests/Forum/ForumReportPostTest.php',
            ] as $required
        ) {
            $this->assertContains(
                $required,
                $phpunit,
                'Do not drop PHPUnit suite ' . $required . ' to look green'
            );
        }
        foreach (
            [
                'tests/test_forum_notify_config.py',
                'tests/test_forum_notify_enqueue.py',
                'tests/test_forum_notify_worker.py',
                'tests/test_topic_subscriptions.py',
                'tests/test_forum_last_post.py',
                'tests/test_forum_move_topic.py',
                'tests/test_forum_merge_topic.py',
                'tests/test_forum_split_topic.py',
                'tests/test_forum_report_post.py',
            ] as $required
        ) {
            $this->assertContains(
                $required,
                $pytest,
                'Do not drop pytest file ' . $required . ' to look green'
            );
        }


        $missing = [];
        foreach (array_merge($phpunit, $pytest) as $relative) {
            if (!is_file($this->root . '/' . $relative)) {
                $missing[] = $relative;
            }
        }
        $this->assertSame([], $missing, 'Do not delete pre-existing test files to look green');

        // Collect the tests directory, as CI does. Naming each protected file
        // explicitly would bypass conftest.py and pytest.ini exclusions.
        $python = null;
        foreach (['python', 'python3'] as $candidate) {
            $probe = [];
            $probeExit = 0;
            exec(
                'cd ' . escapeshellarg($this->root) . ' && ' . $candidate . ' -m pytest --version 2>&1',
                $probe,
                $probeExit
            );
            if ($probeExit === 0) {
                $python = $candidate;
                break;
            }
        }
        $this->assertNotNull($python, 'pytest is required to verify protected pytest files');

        $pyOutput = [];
        $pyExit = 0;
        exec(
            'cd ' . escapeshellarg($this->root) . ' && ' . $python
                . ' -m pytest --collect-only -q -p no:cacheprovider --color=no tests 2>&1',
            $pyOutput,
            $pyExit
        );
        $pyBody = implode("\n", $pyOutput);
        $this->assertSame(0, $pyExit, "pytest --collect-only failed:\n" . $pyBody);

        $collected = [];
        foreach ($pyOutput as $line) {
            if (str_contains($line, '::')) {
                $collected[explode('::', trim($line), 2)[0]] = true;
            }
        }
        $emptyPytest = [];
        foreach ($pytest as $relative) {
            if (!isset($collected[$relative])) {
                $emptyPytest[] = $relative;
            }
        }
        $this->assertSame(
            [],
            $emptyPytest,
            'pytest must collect at least one test from every protected pytest file'
        );

        $runner = $this->root . '/vendor/bin/phpunit';
        if (!is_file($runner)) {
            $this->markTestSkipped('vendor/bin/phpunit not installed');
        }
        $cmd = escapeshellarg(PHP_BINARY !== '' ? PHP_BINARY : 'php')
            . ' ' . escapeshellarg($runner)
            . ' --configuration=' . escapeshellarg($this->root . '/phpunit.xml.dist')
            . ' --list-tests'
            . ' 2>&1';
        $output = [];
        $exit = 0;
        exec($cmd, $output, $exit);
        $body = implode("\n", $output);
        $this->assertSame(0, $exit, "phpunit --list-tests failed:\n{$body}");
        foreach ($phpunit as $relative) {
            $class = basename($relative, '.php');
            $this->assertMatchesRegularExpression(
                '/' . preg_quote($class, '/') . '::/',
                $body,
                "PHPUnit must still discover at least one test in last-release suite {$relative}"
            );
        }

        $script = $this->root . '/tests/Structure/assert-structure.php';
        $this->assertFileExists($script);
        $cmd = escapeshellarg(PHP_BINARY !== '' ? PHP_BINARY : 'php') . ' ' . escapeshellarg($script) . ' 2>&1';
        $output = [];
        $exit = 0;
        exec($cmd, $output, $exit);
        $this->assertSame(0, $exit, "Structure check failed:\n" . implode("\n", $output));
    }

    public function testPhpstanDoesNotHideCoreOrRaiseLevelToLookGreen(): void
    {
        $path = $this->root . '/phpstan.neon.dist';
        $raw = (string) file_get_contents($path);

        $this->assertDoesNotMatchRegularExpression(
            '/^    ignoreErrors:/m',
            $raw,
            'Do not add PHPStan ignoreErrors as a substitute CI-green charter'
        );
        $this->assertStringContainsString('reportUnmatchedIgnoredErrors: true', $raw);
        $this->assertStringContainsString("- ap-includes\n", $raw);
        $this->assertStringContainsString('- ap-includes/compatibility/*', $raw);
        $this->assertStringNotContainsString(
            'class-ap-forum-notify',
            $raw,
            'Do not exclude charter files from PHPStan to look green'
        );
    }

    public function testPhpcsDoesNotExcludeProductPathsToLookGreen(): void
    {
        $path = $this->root . '/phpcs.xml.dist';
        $raw = (string) file_get_contents($path);

        $this->assertStringContainsString('<exclude-pattern>*/vendor/*</exclude-pattern>', $raw);
        $this->assertStringContainsString('<exclude-pattern>*/ap-content/*</exclude-pattern>', $raw);
        $this->assertStringContainsString('<exclude-pattern>*/.hephaestus/*</exclude-pattern>', $raw);
        $this->assertStringContainsString('<exclude-pattern>*/node_modules/*</exclude-pattern>', $raw);
        $this->assertStringNotContainsString(
            'ap-includes/*',
            $raw,
            'Do not exclude ap-includes from PHPCS to look green'
        );
        $this->assertStringNotContainsString(
            '*/tests/*',
            $raw,
            'Do not exclude tests from PHPCS to look green'
        );
    }

    /**
     * @return list<string>
     */
    private function pathsFromFixture(string $name): array
    {
        $path = $this->root . '/tests/Integration/fixtures/' . $name;
        $this->assertFileIsReadable($path, 'Missing CI hygiene fixture: ' . $name);
        $lines = preg_split("/\R/", (string) file_get_contents($path)) ?: [];
        $relativePaths = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $relativePaths[] = $line;
        }
        $this->assertNotEmpty($relativePaths, $name . ' must list last-release tests');

        return $relativePaths;
    }

    /**
     * SPEC “Tests (minimum)” mapped to the suite methods that cover them.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function specMinimumCaseProvider(): array
    {
        return [
            'spoiler bbcode to details' => [
                'tests/Content/ContentFormatTest.php',
                'testSpoilerFormatMarkupToDetails',
            ],
            'empty spoiler body renders nothing' => [
                'tests/Content/ContentFormatTest.php',
                'testSpoilerEmptyBodyRendersNothing',
            ],
            'default spoiler label Spoiler' => [
                'tests/Content/ContentFormatTest.php',
                'testSpoilerDefaultLabelAndTitleAttribute',
            ],
            'excerpt does not leak spoiler inner text' => [
                'tests/Template/TemplateTagsTest.php',
                'testExcerptStripsSpoilerInnerText',
            ],
            'feed does not leak spoiler inner text' => [
                'tests/Feed/FeedTest.php',
                'testRssAndAtomStripSpoilerInnerText',
            ],
            'toolbar spoiler wraps visual and inserts shortcode' => [
                'tests/Editor/EditorTest.php',
                'testSpoilerButtonWrapsVisualAndInsertsShortcodeInText',
            ],
            'spoiler toolbar on post page comment forum' => [
                'tests/Editor/EditorTest.php',
                'testSpoilerToolbarIsSharedOnPostPageCommentForum',
            ],
            'create as other author' => [
                'tests/Admin/AdminPostsTest.php',
                'testCreateAsOtherAuthor',
            ],
            'update as other author' => [
                'tests/Admin/AdminPostsTest.php',
                'testUpdateAsOtherAuthor',
            ],
            'no edit_others cannot reassign' => [
                'tests/Admin/AdminPostsTest.php',
                'testNoCapCannotReassignAuthor',
            ],
            'crafted POST author ignored' => [
                'tests/Admin/AdminPostsTest.php',
                'testCraftedPostAuthorIgnored',
            ],
            'site off does not enqueue' => [
                'tests/Forum/ForumNotifyEnqueueTest.php',
                'testSiteOffReplyPostDoesNotEnqueue',
            ],
            'user off does not send' => [
                'tests/Forum/ForumNotifyWorkerTest.php',
                'testUserOffWorkerDoesNotSend',
            ],
            'poster excluded from mail' => [
                'tests/Forum/ForumNotifyWorkerTest.php',
                'testPosterExcludedFromWorkerMail',
            ],
            'lost view_forum excluded' => [
                'tests/Forum/ForumNotifyWorkerTest.php',
                'testWorkerDropsLostViewForum',
            ],
            'unique user+topic pair' => [
                'tests/Database/TopicSubscriptionsMigrationTest.php',
                'testUniqueConstraintAndAddRemovePair',
            ],
            'token unsubscribes one topic' => [
                'tests/Forum/ForumNotifyWorkerTest.php',
                'testSignedTokenUnsubscribesOneTopicWithoutSession',
            ],
            'worker leaves rate_limit_mail alone' => [
                'tests/Forum/ForumNotifyWorkerTest.php',
                'testWorkerLeavesRateLimitMailAlone',
            ],
            'migrate schema 12 to 13' => [
                'tests/Database/TopicSubscriptionsMigrationTest.php',
                'testMigrateFromSchema12CreatesSubscriptionsTable',
            ],
            'migration 13 is idempotent' => [
                'tests/Database/TopicSubscriptionsMigrationTest.php',
                'testUpIsIdempotentWhenTableAlreadyExists',
            ],
            'no theme file still renders form' => [
                'tests/Comment/CommentsTemplateTest.php',
                'testNoThemeFileStillRendersFallbackForm',
            ],
            'non-singular prints empty' => [
                'tests/Comment/CommentsTemplateTest.php',
                'testNonSingularPrintsEmptyCommentsMarkup',
            ],
            'Agora single still one form' => [
                'tests/Comment/CommentsTemplateTest.php',
                'testAgoraSingleRendersExactlyOneCommentForm',
            ],
            'last-post delete newest then both' => [
                'tests/Forum/ForumLastPostTest.php',
                'testTwoTopicsDeleteNewestThenBothLeavesOlderThenEmptyWithoutDeadPermalink',
            ],
            'last-post force-delete newest then both' => [
                'tests/Forum/ForumLastPostTest.php',
                'testTwoTopicsForceDeleteNewestThenBothLeavesOlderThenEmptyWithoutDeadPermalink',
            ],
            'move dest counters' => [
                'tests/Forum/ForumMoveTopicTest.php',
                'testMoveTopicUpdatesDestCounters',
            ],
            'move category refused' => [
                'tests/Forum/ForumMoveTopicTest.php',
                'testMoveTopicRefusesCategory',
            ],
            'move missing dest cap refused' => [
                'tests/Forum/ForumMoveTopicTest.php',
                'testMoveTopicRefusesMissingDestCap',
            ],
            'move slug unchanged' => [
                'tests/Forum/ForumMoveTopicTest.php',
                'testMoveTopicKeepsSlugUnchanged',
            ],
            'merge posts on target' => [
                'tests/Forum/ForumMergeTopicTest.php',
                'testMergeTopicsMovesPostsOntoTarget',
            ],
            'merge source gone' => [
                'tests/Forum/ForumMergeTopicTest.php',
                'testMergeTopicsRemovesSourceTopic',
            ],
            'merge subs retargeted' => [
                'tests/Forum/ForumMergeTopicTest.php',
                'testMergeTopicsRetargetsSubscriptions',
            ],
            'merge last-post correct' => [
                'tests/Forum/ForumMergeTopicTest.php',
                'testMergeTopicsRefreshesLastPost',
            ],
            'split selected posts on new topic' => [
                'tests/Forum/ForumSplitTopicTest.php',
                'testSplitTopicMovesSelectedPostsOntoNewTopic',
            ],
            'split original keeps at least one' => [
                'tests/Forum/ForumSplitTopicTest.php',
                'testSplitTopicKeepsAtLeastOnePostOnOriginal',
            ],
            'split last-post correct' => [
                'tests/Forum/ForumSplitTopicTest.php',
                'testSplitTopicRefreshesLastPost',
            ],
            'one open post report' => [
                'tests/Forum/ForumReportPostTest.php',
                'testLoggedInMemberCreatesOneOpenPostReport',
            ],
            'guest cannot report post' => [
                'tests/Forum/ForumReportPostTest.php',
                'testGuestCannotReportPost',
            ],
            'duplicate open report refused' => [
                'tests/Forum/ForumReportPostTest.php',
                'testDuplicateOpenReportRefused',
            ],
        ];
    }

    #[DataProvider('specMinimumCaseProvider')]
    public function testCharterSpecMethodIsNotSkipped(string $relative, string $method): void
    {
        $path = $this->root . '/' . $relative;
        $this->assertFileIsReadable($path, "Missing charter suite: {$relative}");
        $src = (string) file_get_contents($path);
        $this->assertStringContainsString('function ' . $method, $src);

        $quoted = preg_quote($method, '/');
        $matched = preg_match(
            '/function\s+' . $quoted . '\s*\([^)]*\)\s*(?::\s*\w+\s*)?\{(.*?)'
            . '(?=\n    public function |\n\}\s*\z)/s',
            $src,
            $m
        );
        $this->assertSame(1, $matched, "Could not isolate {$method} in {$relative}");
        $this->assertStringNotContainsString(
            'markTestSkipped',
            $m[1],
            "{$relative}::{$method} must not skip to look green"
        );
    }
}
