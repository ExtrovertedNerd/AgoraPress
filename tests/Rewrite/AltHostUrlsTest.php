<?php

/**
 * Home and site URL builders follow an allowlisted alternate host.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Rewrite;

use AP_Alt_Host;
use AP_DB;
use AP_Feed;
use AP_Forum;
use AP_Forum_Notify;
use AP_Migrator;
use AP_Options;
use AP_Plugin;
use AP_Post;
use AP_Rewrite;
use AP_Theme;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Rewrite::class)]
final class AltHostUrlsTest extends TestCase
{
    private const STORED = 'https://example.test';

    private const ALT = 'http://a.onion';

    /** @var list<string> */
    private const SERVER_KEYS = [
        'HTTP_HOST',
        'HTTP_X_FORWARDED_HOST',
        'HTTP_FORWARDED',
        'SERVER_NAME',
        'HTTPS',
        'REQUEST_SCHEME',
    ];

    private string $root;

    private AP_DB $db;

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/version.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';
        require_once $this->root . '/ap-includes/class-ap-options.php';
        require_once $this->root . '/ap-includes/class-ap-post.php';
        require_once $this->root . '/ap-includes/class-ap-query.php';
        require_once $this->root . '/ap-includes/class-ap-alt-host.php';
        require_once $this->root . '/ap-includes/class-ap-rewrite.php';
        require_once $this->root . '/ap-includes/class-ap-feed.php';
        require_once $this->root . '/ap-includes/class-ap-theme.php';
        require_once $this->root . '/ap-includes/class-ap-plugin.php';
        require_once $this->root . '/ap-includes/class-ap-forum.php';
        require_once $this->root . '/ap-includes/class-ap-forum-notify.php';
        require_once $this->root . '/ap-includes/functions.php';

        $this->backupServer();

        AP_Post::resetRegistry();
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Alt_Host::reset();
        AP_Theme::setActiveOverride(null);
        if (class_exists('AP_Forum_Permissions', false)) {
            \AP_Forum_Permissions::flushCache();
        }

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        $GLOBALS['apdb'] = $this->db;

        $migrator = new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath());
        $migrator->migrate();
        AP_Post::ensureBuiltins();

        foreach (
            [
                'home' => self::STORED,
                'siteurl' => self::STORED,
                'alternate_hosts' => self::ALT,
                'permalink_structure' => '',
                'blogname' => 'Alt Host Site',
                'blogdescription' => 'Alternate host URL tests',
                'posts_per_rss' => '10',
                'rss_use_excerpt' => '0',
            ] as $name => $value
        ) {
            $this->db->insert('options', [
                'option_name' => $name,
                'option_value' => $value,
                'autoload' => 'yes',
            ]);
        }

        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        $this->useHost('a.onion');
    }

    protected function tearDown(): void
    {
        AP_Post::resetRegistry();
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Alt_Host::reset();
        AP_Theme::setActiveOverride(null);
        $this->restoreServer();
        unset($GLOBALS['apdb']);
    }

    public function testHomeAndSiteUrlFollowAlternateHost(): void
    {
        $this->assertSame(self::ALT, AP_Rewrite::homeUrl('', $this->db));
        $this->assertSame(self::ALT . '/forums/', AP_Rewrite::homeUrl('/forums/', $this->db));
        $this->assertSame(self::ALT . '/?p=3', AP_Rewrite::homeUrl('?p=3', $this->db));
        $this->assertSame(self::ALT, AP_Rewrite::siteUrl('', $this->db));
        $this->assertSame(self::ALT . '/ap-includes/', AP_Rewrite::siteUrl('ap-includes/', $this->db));

        $this->assertSame(self::ALT, ap_home_url('', $this->db));
        $this->assertSame(self::ALT . '/forums/', ap_home_url('/forums/', $this->db));
        $this->assertSame(self::ALT, ap_site_url('', $this->db));
        $this->assertSame(self::ALT . '/ap-includes/', ap_site_url('ap-includes/', $this->db));

        // No-AP_Rewrite path. These helpers are what ap_home_url uses when the class is absent.
        $this->assertSame(self::ALT, ap_resolve_home_base($this->db));
        $this->assertSame(self::ALT, ap_resolve_site_base($this->db));
    }

    public function testStoredOptionsUnchangedAndSchemeNotForced(): void
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        AP_Alt_Host::reset();
        $before = $this->optionRows();

        $home = AP_Rewrite::homeUrl('/news/', $this->db);
        $site = AP_Rewrite::siteUrl('/ap-admin/', $this->db);
        $resolvedHome = ap_resolve_home_base($this->db);
        $resolvedSite = ap_resolve_site_base($this->db);

        $this->assertSame(self::ALT . '/news/', $home);
        $this->assertSame(self::ALT . '/ap-admin/', $site);
        $this->assertSame(self::ALT, $resolvedHome);
        $this->assertSame(self::ALT, $resolvedSite);
        $this->assertStringStartsWith('http://', $home);
        $this->assertStringStartsWith('http://', $site);
        $this->assertStringNotContainsString('https://', $home);
        $this->assertStringNotContainsString('https://', $site);
        $this->assertSame(self::STORED, $this->optionValue('home'));
        $this->assertSame(self::STORED, $this->optionValue('siteurl'));
        $this->assertSame(self::ALT, $this->optionValue('alternate_hosts'));
        $this->assertSame($before, $this->optionRows());
    }

    public function testThemeAndPluginAssetUrlsAndFeedFollowAlternateHost(): void
    {
        $theme = AP_Theme::getStylesheetUri($this->db);
        $this->assertStringStartsWith(self::ALT . '/ap-content/themes/', $theme);
        $this->assertStringNotContainsString('example.test', $theme);
        $this->assertStringNotContainsString('https://', $theme);

        $this->assertSame(self::ALT . '/ap-content/plugins', AP_Plugin::pluginsUrl($this->db));

        $rss = AP_Feed::buildRss2($this->db);
        $this->assertStringContainsString('<link>' . self::ALT . '</link>', $rss);
        $this->assertStringNotContainsString('example.test', $rss);
        $this->assertStringNotContainsString('https://example.test', $rss);
    }

    public function testRedirectBuildersStayOnAlternateHost(): void
    {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        AP_Alt_Host::reset();

        $topicId = $this->createTopic();
        $notice = AP_Forum::topicUrlWithNotice($topicId, 'topics_merged');
        $this->assertStringStartsWith(self::ALT . '/', $notice);
        $this->assertStringContainsString('ap_forum_notice=topics_merged', $notice);
        $this->assertStringNotContainsString('https://', $notice);
        $this->assertStringNotContainsString('example.test', $notice);
        $this->assertSame('a.onion', parse_url($notice, PHP_URL_HOST));
        $this->assertSame('http', parse_url($notice, PHP_URL_SCHEME));

        $postId = AP_Post::insert([
            'post_title' => 'Comment target',
            'post_content' => 'A public note.',
            'post_status' => 'publish',
            'post_type' => 'post',
        ], $this->db);
        $this->assertGreaterThan(0, $postId);

        $redirect = ap_comment_redirect_base($postId, $this->db);
        $this->assertStringStartsWith(self::ALT . '/', $redirect);
        $this->assertStringContainsString('?p=' . $postId, $redirect);
        $this->assertStringNotContainsString('https://', $redirect);
        $this->assertStringNotContainsString('example.test', $redirect);
        $this->assertSame('a.onion', parse_url($redirect, PHP_URL_HOST));
        $this->assertSame('http', parse_url($redirect, PHP_URL_SCHEME));
    }

    public function testUnsubscribeRedirectStaysOnAlternateHost(): void
    {
        $topicId = $this->createTopic();
        $token = AP_Forum_Notify::createUnsubscribeToken(1, $topicId);
        $this->assertNotSame('', $token);
        $this->assertNotNull(AP_Forum_Notify::parseUnsubscribeToken($token));

        $this->useHost('a.onion');
        $redirect = AP_Forum_Notify::maybeHandleSignedUnsubscribe(
            [AP_Forum_Notify::QUERY_UNSUBSCRIBE => $token],
            $this->db
        );
        $this->assertIsString($redirect);
        $this->assertStringStartsWith(self::ALT . '/', $redirect);
        $this->assertStringContainsString('ap_forum_notice=topic_unsubscribed', $redirect);
        $this->assertStringNotContainsString('example.test', $redirect);
        $this->assertSame('a.onion', parse_url($redirect, PHP_URL_HOST));
        $this->assertSame('http', parse_url($redirect, PHP_URL_SCHEME));

        $this->useHost('not-listed.example');
        $spoofed = AP_Forum_Notify::maybeHandleSignedUnsubscribe(
            [AP_Forum_Notify::QUERY_UNSUBSCRIBE => $token],
            $this->db
        );
        $this->assertIsString($spoofed);
        $this->assertStringContainsString(self::STORED, $spoofed);
        $this->assertStringContainsString('ap_forum_notice=topic_unsubscribed', $spoofed);
        $this->assertStringNotContainsString('a.onion', $spoofed);
        $this->assertStringNotContainsString('not-listed.example', $spoofed);
        $this->assertSame('example.test', parse_url($spoofed, PHP_URL_HOST));
        $this->assertSame('https', parse_url($spoofed, PHP_URL_SCHEME));
    }

    public function testFeedLinksFollowAlternateHost(): void
    {
        $postId = AP_Post::insert([
            'post_title' => 'Alt Host Post',
            'post_content' => 'A public note.',
            'post_status' => 'publish',
            'post_type' => 'post',
            'post_date' => '2026-02-01 12:00:00',
            'post_date_gmt' => '2026-02-01 12:00:00',
        ], $this->db);
        $this->assertGreaterThan(0, $postId);

        $rss = AP_Feed::buildRss2($this->db);
        $this->assertStringContainsString('<link>' . self::ALT . '</link>', $rss);
        $this->assertStringContainsString(
            '<atom:link href="' . self::ALT . '/?feed=rss2" rel="self" type="application/rss+xml" />',
            $rss
        );
        $this->assertStringContainsString('<link>' . self::ALT . '/?p=' . $postId . '</link>', $rss);
        $this->assertStringNotContainsString('example.test', $rss);

        $atom = AP_Feed::buildAtom($this->db);
        $this->assertStringContainsString(
            '<link href="' . self::ALT . '/?feed=atom" rel="self" type="application/atom+xml" />',
            $atom
        );
        $this->assertStringContainsString(
            '<link href="' . self::ALT . '" rel="alternate" type="text/html" />',
            $atom
        );
        $this->assertStringContainsString(
            '<link href="' . self::ALT . '/?p=' . $postId . '" rel="alternate" type="text/html" />',
            $atom
        );
        $this->assertStringNotContainsString('example.test', $atom);

        $topicId = $this->createTopic();
        ob_start();
        $forum = AP_Feed::serve([
            'feed' => 'rss2',
            'ap_forum_view' => 'index',
        ], $this->db, false);
        $echoed = (string) ob_get_clean();

        $this->assertSame($forum, $echoed);
        $this->assertStringContainsString('<rss', $forum);
        $this->assertStringContainsString(
            '<link>' . self::ALT . '/?ap_forum_view=index</link>',
            $forum
        );
        $this->assertStringContainsString(
            'href="' . self::ALT . '/?ap_forum_view=index&amp;feed=rss2"',
            $forum
        );
        $this->assertStringContainsString(
            '<link>' . self::ALT . '/?ap_forum_view=topic&amp;topic_id=' . $topicId . '</link>',
            $forum
        );
        $this->assertStringNotContainsString('example.test', $forum);
    }

    public function testClearnetHostIsUnchanged(): void
    {
        $this->useHost('example.test');

        $this->assertSame(self::STORED, AP_Rewrite::homeUrl('', $this->db));
        $this->assertSame(self::STORED . '/page', AP_Rewrite::homeUrl('page', $this->db));
        $this->assertSame(self::STORED . '/?feed=rss2', AP_Rewrite::homeUrl('?feed=rss2', $this->db));
        $this->assertSame(self::STORED, AP_Rewrite::siteUrl('', $this->db));
        $this->assertSame(self::STORED . '/ap-admin/', AP_Rewrite::siteUrl('ap-admin/', $this->db));
        $this->assertSame(self::STORED, ap_home_url('', $this->db));
        $this->assertSame(self::STORED, ap_site_url('', $this->db));
        $this->assertSame(self::STORED, ap_resolve_home_base($this->db));
        $this->assertSame(self::STORED, ap_resolve_site_base($this->db));
        $this->assertSame(self::STORED, $this->optionValue('home'));
        $this->assertSame(self::STORED, $this->optionValue('siteurl'));
    }

    public function testSubdirectoryPathIsKept(): void
    {
        $stored = self::STORED . '/community/';
        $this->setStoredBase($stored);
        $this->useHost('a.onion');

        $this->assertSame(self::ALT . '/community', AP_Rewrite::homeUrl('', $this->db));
        $this->assertSame(self::ALT . '/community/hello', AP_Rewrite::homeUrl('hello', $this->db));
        $this->assertSame(self::ALT . '/community/?p=1', AP_Rewrite::homeUrl('?p=1', $this->db));
        $this->assertSame(self::ALT . '/community', AP_Rewrite::siteUrl('', $this->db));
        $this->assertSame(self::ALT . '/community/ap-admin/', AP_Rewrite::siteUrl('/ap-admin/', $this->db));
        $this->assertSame(self::ALT . '/community', ap_home_url('', $this->db));
        $this->assertSame(self::ALT . '/community', ap_site_url('', $this->db));
        $this->assertSame(self::ALT . '/community', ap_resolve_home_base($this->db));
        $this->assertSame(self::ALT . '/community', ap_resolve_site_base($this->db));
        $this->assertSame($stored, $this->optionValue('home'));
        $this->assertSame($stored, $this->optionValue('siteurl'));
        $this->assertStringNotContainsString('https://a.onion', AP_Rewrite::homeUrl('hello', $this->db));
    }

    private function createTopic(): int
    {
        $forumId = AP_Forum::insertForum([
            'forum_name' => 'General',
            'forum_type' => 'forum',
        ], $this->db);
        $this->assertGreaterThan(0, $forumId);

        if (class_exists('AP_Forum_Permissions', false)) {
            \AP_Forum_Permissions::applyAccessLevel(
                $forumId,
                \AP_Forum_Permissions::ACCESS_PUBLIC,
                $this->db
            );
        }

        $topicId = AP_Forum::createTopic([
            'forum_id' => $forumId,
            'topic_title' => 'Hello board',
            'content' => 'First forum post.',
            'poster_id' => 1,
        ], $this->db);
        $this->assertGreaterThan(0, $topicId);

        return $topicId;
    }

    private function useHost(string $host): void
    {
        $_SERVER['HTTP_HOST'] = $host;
        AP_Alt_Host::reset();
    }

    private function setStoredBase(string $url): void
    {
        $this->db->update('options', ['option_value' => $url], ['option_name' => 'home']);
        $this->db->update('options', ['option_value' => $url], ['option_name' => 'siteurl']);
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
    }

    private function optionValue(string $name): string
    {
        $value = $this->db->getVar(
            'SELECT option_value FROM ' . $this->db->quoteIdentifier($this->db->table('options'))
            . ' WHERE option_name = ? LIMIT 1',
            [$name]
        );

        return is_string($value) ? $value : '';
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function optionRows(): array
    {
        $table = $this->db->quoteIdentifier($this->db->table('options'));
        $rows = $this->db->getResults(
            'SELECT option_name, option_value, autoload FROM ' . $table . ' ORDER BY option_name ASC',
            [],
            PDO::FETCH_ASSOC
        );

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $out[] = [
                (string) ($row['option_name'] ?? ''),
                (string) ($row['option_value'] ?? ''),
                (string) ($row['autoload'] ?? ''),
            ];
        }

        return $out;
    }

    private function backupServer(): void
    {
        $this->serverBackup = [];
        foreach (self::SERVER_KEYS as $key) {
            if (array_key_exists($key, $_SERVER)) {
                $this->serverBackup[$key] = $_SERVER[$key];
            }
            unset($_SERVER[$key]);
        }
    }

    private function restoreServer(): void
    {
        foreach (self::SERVER_KEYS as $key) {
            unset($_SERVER[$key]);
            if (array_key_exists($key, $this->serverBackup)) {
                $_SERVER[$key] = $this->serverBackup[$key];
            }
        }
    }
}
