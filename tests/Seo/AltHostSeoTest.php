<?php

/**
 * Canonical, Open Graph images, sitemaps, and robots stay on the stored URL.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Seo;

use AP_Alt_Host;
use AP_DB;
use AP_Media;
use AP_Migrator;
use AP_Options;
use AP_Post;
use AP_Query;
use AP_Rewrite;
use AP_Seo;
use AP_Sitemap;
use AP_Taxonomy;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Seo::class)]
#[CoversClass(AP_Sitemap::class)]
final class AltHostSeoTest extends TestCase
{
    private const STORED = 'https://example.test';

    private const ALT = 'http://a.onion';

    private const IMAGE_PATH = '2026/03/photo.jpg';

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
        require_once $this->root . '/ap-includes/hooks.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';
        require_once $this->root . '/ap-includes/class-ap-options.php';
        require_once $this->root . '/ap-includes/class-ap-post.php';
        require_once $this->root . '/ap-includes/class-ap-taxonomy.php';
        require_once $this->root . '/ap-includes/class-ap-query.php';
        require_once $this->root . '/ap-includes/class-ap-alt-host.php';
        require_once $this->root . '/ap-includes/class-ap-rewrite.php';
        require_once $this->root . '/ap-includes/class-ap-formatting.php';
        require_once $this->root . '/ap-includes/class-ap-media.php';
        require_once $this->root . '/ap-includes/class-ap-sitemap.php';
        require_once $this->root . '/ap-includes/class-ap-seo.php';
        require_once $this->root . '/ap-includes/functions.php';

        $this->backupServer();

        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        AP_Post::resetRegistry();
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Alt_Host::reset();
        AP_Seo::reset();
        AP_Media::setBaseurlOverride(null);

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
                'blogname' => 'Alt Host SEO',
                'blogdescription' => 'Stored canonical and sitemap tests',
                'permalink_structure' => '',
                'blog_public' => '1',
                'sitemap_enabled' => '1',
                'open_graph_enabled' => '1',
                'ap_module_blog' => '1',
                'ap_module_static_pages' => '1',
                'ap_module_forum' => '0',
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
        $this->useHost('a.onion');
    }

    protected function tearDown(): void
    {
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        AP_Post::resetRegistry();
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Alt_Host::reset();
        AP_Seo::reset();
        AP_Media::setBaseurlOverride(null);
        $this->restoreServer();
        unset($GLOBALS['apdb'], $GLOBALS['ap_query'], $GLOBALS['ap_post']);
    }

    public function testCanonicalAndOgUrlStayStoredOnAlternateHost(): void
    {
        $this->useHost('a.onion');
        $id = $this->publishPost('Stored Canonical');
        $query = $this->singularQuery($id);
        $expected = self::STORED . '/?p=' . $id;

        $this->assertSame(self::ALT, AP_Rewrite::homeUrl('', $this->db));

        $canonical = AP_Seo::getCanonicalUrl($query, $this->db);
        $meta = AP_Seo::getOpenGraphMeta($query, $this->db);

        $this->assertSame($expected, $canonical);
        $this->assertSame($expected, $meta['og:url'] ?? null);
        $this->assertStringNotContainsString('a.onion', $canonical);
        $this->assertStringNotContainsString('a.onion', (string) ($meta['og:url'] ?? ''));
        $this->assertStringStartsWith('https://', $canonical);
        $this->assertOptionsUntouched();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOgImageAndTwitterImageStayStoredOnAlternateHost(): void
    {
        $this->useHost('a.onion');
        $id = $this->publishPost('Stored Image');
        $attId = $this->attachFeaturedImage($id);
        $query = $this->singularQuery($id);
        $expected = self::STORED . '/ap-content/uploads/' . self::IMAGE_PATH;

        $raw = AP_Media::getAttachmentUrl($attId, $this->db);
        $this->assertSame('/ap-content/uploads/' . self::IMAGE_PATH, $raw);

        $this->assertSame(self::ALT, AP_Rewrite::homeUrl('', $this->db));
        $onAlt = AP_Seo::getOpenGraphMeta($query, $this->db);
        $this->assertSame($expected, $onAlt['og:image'] ?? null);
        $this->assertSame($expected, $onAlt['twitter:image'] ?? null);
        $this->assertSame('summary_large_image', $onAlt['twitter:card'] ?? null);
        $this->assertImageOnStoredHost($expected);

        $this->useHost('example.test');
        $this->assertSame(self::STORED, AP_Rewrite::homeUrl('', $this->db));
        $onClearnet = AP_Seo::getOpenGraphMeta($query, $this->db);
        $this->assertSame($onAlt['og:image'], $onClearnet['og:image'] ?? null);
        $this->assertSame($onAlt['twitter:image'], $onClearnet['twitter:image'] ?? null);
        $this->assertImageOnStoredHost((string) ($onClearnet['og:image'] ?? ''));

        $this->useHost('a.onion');
        $this->setStoredBase(self::STORED . '/community');
        $withPath = self::STORED . '/community/ap-content/uploads/' . self::IMAGE_PATH;
        $nested = AP_Seo::getOpenGraphMeta($query, $this->db);
        $this->assertSame($withPath, $nested['og:image'] ?? null);
        $this->assertSame($withPath, $nested['twitter:image'] ?? null);

        $this->useHost('example.test');
        $nestedClearnet = AP_Seo::getOpenGraphMeta($query, $this->db);
        $this->assertSame($nested['og:image'], $nestedClearnet['og:image'] ?? null);
        $this->assertSame($nested['twitter:image'], $nestedClearnet['twitter:image'] ?? null);
        $this->assertStringNotContainsString('a.onion', (string) ($nestedClearnet['og:image'] ?? ''));
    }

    public function testSitemapIndexAndProviderLocsStayStored(): void
    {
        $this->useHost('a.onion');
        $id = $this->publishPost('Sitemap Post');
        $postLoc = self::STORED . '/?p=' . $id;

        $this->assertSame(self::ALT, AP_Rewrite::homeUrl('', $this->db));
        $this->assertSame(self::STORED . '/?sitemap=index', AP_Sitemap::getSitemapLink('index', 1, $this->db));
        $this->assertSame(self::STORED . '/?sitemap=posts', AP_Sitemap::getSitemapLink('posts', 1, $this->db));

        $index = AP_Sitemap::buildIndex($this->db);
        $provider = AP_Sitemap::buildProvider('posts', 1, $this->db);

        $this->assertStringContainsString(self::STORED . '/?sitemap=posts', $index);
        $this->assertStringContainsString($postLoc, $provider);
        $this->assertLocsStayStored($index);
        $this->assertLocsStayStored($provider);
        $this->assertStringNotContainsString('a.onion', $index);
        $this->assertStringNotContainsString('a.onion', $provider);
        $this->assertOptionsUntouched();
    }

    public function testRobotsSitemapLineStaysStored(): void
    {
        $this->useHost('a.onion');
        $this->publishPost('Robots Post');

        $this->assertSame(self::ALT, AP_Rewrite::homeUrl('', $this->db));
        $robots = AP_Sitemap::buildRobots($this->db);

        $this->assertStringContainsString('User-agent: *', $robots);
        $this->assertStringContainsString('Sitemap: ' . self::STORED . '/?sitemap=index', $robots);
        $this->assertStringNotContainsString('a.onion', $robots);
        $this->assertOptionsUntouched();
    }

    public function testCanonicalUnchangedOnClearnetHost(): void
    {
        $id = $this->publishPost('Clearnet Canonical');
        $query = $this->singularQuery($id);
        $expected = self::STORED . '/?p=' . $id;

        $this->useHost('example.test');
        $this->assertSame(self::STORED, AP_Rewrite::homeUrl('', $this->db));
        $clearnet = AP_Seo::getCanonicalUrl($query, $this->db);
        $this->assertSame($expected, $clearnet);

        $this->useHost('a.onion');
        $this->assertSame(self::ALT, AP_Rewrite::homeUrl('', $this->db));
        $this->assertSame($expected, AP_Seo::getCanonicalUrl($query, $this->db));
        $this->assertSame($clearnet, AP_Seo::getCanonicalUrl($query, $this->db));
        $this->assertOptionsUntouched();
    }

    private function publishPost(string $title): int
    {
        $id = AP_Post::insert([
            'post_title' => $title,
            'post_content' => 'Body for alternate-host SEO.',
            'post_status' => 'publish',
            'post_type' => 'post',
        ], $this->db);
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    private function singularQuery(int $id): AP_Query
    {
        $query = new AP_Query(['p' => $id], $this->db);
        $this->assertTrue($query->is_singular);
        $this->assertInstanceOf(AP_Post::class, $query->post);

        return $query;
    }

    private function attachFeaturedImage(int $postId): int
    {
        $attId = AP_Post::insert([
            'post_title' => 'Photo',
            'post_status' => 'inherit',
            'post_type' => 'attachment',
            'post_mime_type' => 'image/jpeg',
            'meta' => [
                AP_Media::ATTACHED_FILE_META => self::IMAGE_PATH,
            ],
        ], $this->db);
        $this->assertGreaterThan(0, $attId);
        $this->assertTrue(AP_Post::updateMeta($postId, '_thumbnail_id', (string) $attId, $this->db));

        return $attId;
    }

    private function assertImageOnStoredHost(string $url): void
    {
        $parts = parse_url($url);
        $this->assertIsArray($parts);
        $this->assertSame('https', $parts['scheme'] ?? null);
        $this->assertSame('example.test', $parts['host'] ?? null);
        $this->assertStringStartsWith(self::STORED . '/', $url);
        $this->assertStringNotContainsString('a.onion', $url);
    }

    private function assertLocsStayStored(string $xml): void
    {
        $matched = preg_match_all('#<loc>([^<]+)</loc>#', $xml, $found);
        $this->assertNotFalse($matched);
        $this->assertGreaterThan(0, $matched);
        foreach ($found[1] as $loc) {
            $loc = html_entity_decode($loc, ENT_QUOTES | ENT_XML1, 'UTF-8');
            $this->assertStringStartsWith(self::STORED . '/', $loc);
            $this->assertStringNotContainsString('a.onion', $loc);
        }
    }

    private function assertOptionsUntouched(): void
    {
        $this->assertSame(self::STORED, $this->optionValue('home'));
        $this->assertSame(self::STORED, $this->optionValue('siteurl'));
        $this->assertSame(self::ALT, $this->optionValue('alternate_hosts'));
    }

    private function setStoredBase(string $url): void
    {
        $this->assertTrue(AP_Options::update('home', $url, $this->db));
        $this->assertTrue(AP_Options::update('siteurl', $url, $this->db));
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Alt_Host::reset();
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
