<?php

/**
 * Page cache skips alternate hosts, and purge URLs stay on the stored URL.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Options;

use AP_Alt_Host;
use AP_DB;
use AP_Migrator;
use AP_Options;
use AP_Page_Cache;
use AP_Post;
use AP_Rewrite;
use AP_Taxonomy;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Page_Cache::class)]
final class AltHostPageCacheTest extends TestCase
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
        'REQUEST_METHOD',
    ];

    private string $root;

    private AP_DB $db;

    /** @var list<string> */
    private array $purgedUrls = [];

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/version.php';
        require_once $this->root . '/ap-includes/hooks.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';
        require_once $this->root . '/ap-includes/class-ap-options.php';
        require_once $this->root . '/ap-includes/class-ap-post.php';
        require_once $this->root . '/ap-includes/class-ap-taxonomy.php';
        require_once $this->root . '/ap-includes/class-ap-alt-host.php';
        require_once $this->root . '/ap-includes/class-ap-rewrite.php';
        require_once $this->root . '/ap-includes/class-ap-page-cache.php';
        require_once $this->root . '/ap-includes/class-ap-forum.php';
        require_once $this->root . '/ap-includes/functions.php';

        $this->backupServer();

        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        ap_reset_page_cache();
        AP_Post::resetRegistry();
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Alt_Host::reset();
        $this->purgedUrls = [];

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
        AP_Taxonomy::ensureBuiltins();

        foreach (
            [
                'home' => self::STORED,
                'siteurl' => self::STORED,
                'alternate_hosts' => self::ALT,
                'blogname' => 'Alt Host Cache',
                'permalink_structure' => '',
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
        AP_Alt_Host::reset();
        // HTTPS must not force the saved http scheme onto rewritten links.
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['REQUEST_METHOD'] = 'GET';

        ap_add_action('ap_page_cache_purge_url', function (string $url): void {
            $this->purgedUrls[] = $url;
        });
    }

    protected function tearDown(): void
    {
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        if (function_exists('ap_reset_page_cache')) {
            ap_reset_page_cache();
        }
        AP_Post::resetRegistry();
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Alt_Host::reset();
        $this->restoreServer();
        unset($GLOBALS['apdb']);
    }

    public function testAlternateHostRequestIsNotCached(): void
    {
        $this->useHost('a.onion');
        $this->assertTrue(AP_Alt_Host::active($this->db));
        $this->assertSame(self::ALT, AP_Rewrite::homeUrl('', $this->db));
        $this->assertFalse(AP_Page_Cache::shouldCacheRequest());
        $this->assertFalse(ap_should_cache_request());

        // The same filter still turns a clearnet CLI request cacheable.
        ap_add_filter('ap_should_cache_request', static fn (): bool => true, 100);
        $this->assertFalse(AP_Page_Cache::shouldCacheRequest());
        $this->assertFalse(ap_should_cache_request());
        $this->assertOptionsUntouched();
    }

    public function testClearnetRequestCacheDecisionUnchanged(): void
    {
        $this->useHost('example.test');
        $this->assertFalse(AP_Alt_Host::active($this->db));
        $this->assertSame(self::STORED, AP_Rewrite::homeUrl('', $this->db));

        // CLI stays non-cacheable, and a filter can still force the decision.
        $this->assertFalse(AP_Page_Cache::shouldCacheRequest());
        ap_add_filter('ap_should_cache_request', static fn (): bool => true, 100);
        $this->assertTrue(AP_Page_Cache::shouldCacheRequest());

        ap_remove_all_filters('ap_should_cache_request');
        ap_add_filter(
            'ap_should_cache_request',
            static fn (bool $should): bool => $should,
            100
        );
        $this->assertFalse(AP_Page_Cache::shouldCacheRequest());

        ap_skip_page_cache();
        $this->assertTrue(ap_page_cache_skipped());
        $this->assertFalse(AP_Page_Cache::shouldCacheRequest());
        $this->assertOptionsUntouched();
    }

    public function testPurgeUrlsStayStoredOnAlternateHost(): void
    {
        $this->useHost('a.onion');
        $this->assertTrue(AP_Alt_Host::active($this->db));
        $this->assertSame(self::ALT, AP_Rewrite::homeUrl('', $this->db));
        $this->assertStringStartsWith(self::ALT . '/', ap_topic_url(5));
        $this->assertStringStartsWith(self::ALT . '/', ap_forum_url(3));
        $this->assertStringStartsWith(self::ALT . '/', ap_forums_url());

        $id = $this->publishPost('Stored Purge');
        $this->assertStringStartsWith(self::ALT . '/', ap_get_permalink($id, $this->db));

        $urls = AP_Page_Cache::urlsForPost($id);
        $this->assertContains(self::STORED . '/?p=' . $id, $urls);
        $this->assertContains(self::STORED . '/', $urls);
        foreach ($urls as $url) {
            $this->assertStoredUrl($url);
        }

        $this->purgedUrls = [];
        AP_Page_Cache::cleanPost($id);
        $this->assertNotEmpty($this->purgedUrls);
        foreach ($this->purgedUrls as $url) {
            $this->assertStoredUrl($url);
        }
        $this->assertContains(self::STORED . '/?p=' . $id, $this->purgedUrls);

        $this->purgedUrls = [];
        AP_Page_Cache::cleanTopic(5, 3);
        $this->assertContains(
            self::STORED . '/?ap_forum_view=topic&topic_id=5',
            $this->purgedUrls
        );
        $this->assertContains(
            self::STORED . '/?ap_forum_view=forum&forum_id=3',
            $this->purgedUrls
        );
        $this->assertContains(self::STORED . '/?ap_forum_view=index', $this->purgedUrls);
        foreach ($this->purgedUrls as $url) {
            $this->assertStoredUrl($url);
        }

        $this->purgedUrls = [];
        AP_Page_Cache::cleanForum(3);
        $this->assertContains(
            self::STORED . '/?ap_forum_view=forum&forum_id=3',
            $this->purgedUrls
        );
        $this->assertContains(self::STORED . '/?ap_forum_view=index', $this->purgedUrls);
        foreach ($this->purgedUrls as $url) {
            $this->assertStoredUrl($url);
        }

        $onAlt = $urls;
        $this->useHost('example.test');
        $this->assertFalse(AP_Alt_Host::active($this->db));
        $this->assertSame(self::STORED, AP_Rewrite::homeUrl('', $this->db));
        $this->assertSame($onAlt, AP_Page_Cache::urlsForPost($id));
        $this->assertOptionsUntouched();
    }

    private function publishPost(string $title): int
    {
        $id = AP_Post::insert([
            'post_title' => $title,
            'post_content' => 'Body for alternate-host page cache.',
            'post_status' => 'publish',
            'post_type' => 'post',
        ], $this->db);
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function assertStoredUrl(string $url): void
    {
        $parts = parse_url($url);
        $this->assertIsArray($parts);
        $this->assertSame('https', $parts['scheme'] ?? null);
        $this->assertSame('example.test', $parts['host'] ?? null);
        $this->assertStringStartsWith(self::STORED . '/', $url);
        $this->assertStringNotContainsString('a.onion', $url);
    }

    private function assertOptionsUntouched(): void
    {
        $this->assertSame(self::STORED, $this->optionValue('home'));
        $this->assertSame(self::STORED, $this->optionValue('siteurl'));
        $this->assertSame(self::ALT, $this->optionValue('alternate_hosts'));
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

    private function useHost(string $host): void
    {
        $_SERVER['HTTP_HOST'] = $host;
        AP_Alt_Host::reset();
        AP_Rewrite::resetCache();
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
