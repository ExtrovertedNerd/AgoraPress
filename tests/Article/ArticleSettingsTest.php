<?php

/**
 * Articles settings defaults, persistence, and runtime wiring.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Article;

use AP_Article;
use AP_Article_Settings;
use AP_Article_Toc;
use AP_DB;
use AP_Migrator;
use AP_Options;
use AP_Post;
use AP_Rewrite;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Article_Settings::class)]
#[CoversClass(AP_Article_Toc::class)]
final class ArticleSettingsTest extends TestCase
{
    private string $root;

    private AP_DB $db;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/version.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';
        require_once $this->root . '/ap-includes/class-ap-options.php';
        require_once $this->root . '/ap-includes/class-ap-post.php';
        require_once $this->root . '/ap-includes/class-ap-query.php';
        require_once $this->root . '/ap-includes/class-ap-rewrite.php';
        require_once $this->root . '/ap-includes/class-ap-article.php';
        require_once $this->root . '/ap-includes/class-ap-article-settings.php';
        require_once $this->root . '/ap-includes/class-ap-article-toc.php';
        require_once $this->root . '/ap-includes/functions.php';

        AP_Post::resetRegistry();
        AP_Rewrite::resetCache();
        AP_Options::flushCache();

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        (new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath()))->migrate();

        $this->db->insert('options', [
            'option_name' => 'home',
            'option_value' => 'https://example.test',
            'autoload' => 'yes',
        ]);
        $this->db->insert('options', [
            'option_name' => 'permalink_structure',
            'option_value' => AP_Rewrite::STRUCTURE_DAY_NAME,
            'autoload' => 'yes',
        ]);
        $this->db->insert('options', [
            'option_name' => 'posts_per_page',
            'option_value' => '12',
            'autoload' => 'yes',
        ]);
        AP_Article::register();
    }

    protected function tearDown(): void
    {
        AP_Post::resetRegistry();
        AP_Rewrite::resetCache();
        AP_Options::flushCache();
    }

    public function testDefaults(): void
    {
        $this->assertSame('articles', AP_Article_Settings::base($this->db));
        $this->assertSame(12, AP_Article_Settings::perPage($this->db));
        $this->assertTrue(AP_Article_Settings::tocEnabled($this->db));
        $this->assertSame(3, AP_Article_Settings::tocMinHeadings($this->db));
        $this->assertSame(3, AP_Article_Settings::tocMaxDepth($this->db));
        $this->assertTrue(AP_Article_Settings::showHistory($this->db));
        $this->assertTrue(AP_Article_Settings::showSeries($this->db));
        $this->assertTrue(AP_Article_Settings::showByline($this->db));
        $this->assertSame('open', AP_Article_Settings::defaultCommentStatus($this->db));

        AP_Options::update('default_comment_status', 'closed', $this->db);
        AP_Options::flushCache();
        $this->assertSame('closed', AP_Article_Settings::defaultCommentStatus($this->db));
    }

    public function testUpdateAndCustomSlugRules(): void
    {
        $ok = AP_Article_Settings::update([
            'article_base' => 'Docs & Guides',
            'article_per_page' => '7',
            'article_toc' => '1',
            'article_toc_min_headings' => '2',
            'article_toc_max_depth' => '4',
            'article_show_history' => '0',
            'article_show_series' => '1',
            'article_show_byline' => '0',
            'article_default_comment_status' => 'closed',
        ], $this->db);
        $this->assertTrue($ok);
        AP_Options::flushCache();

        $this->assertSame('docs-guides', AP_Article_Settings::base($this->db));
        $this->assertSame(7, AP_Article_Settings::perPage($this->db));
        $this->assertTrue(AP_Article_Settings::tocEnabled($this->db));
        $this->assertSame(2, AP_Article_Settings::tocMinHeadings($this->db));
        $this->assertSame(4, AP_Article_Settings::tocMaxDepth($this->db));
        $this->assertFalse(AP_Article_Settings::showHistory($this->db));
        $this->assertTrue(AP_Article_Settings::showSeries($this->db));
        $this->assertFalse(AP_Article_Settings::showByline($this->db));
        $this->assertSame('closed', AP_Article_Settings::defaultCommentStatus($this->db));

        $this->assertSame('/docs-guides/hello/', AP_Article::path('hello', $this->db));
        $rules = AP_Article::rewriteRules($this->db);
        $this->assertArrayHasKey('docs-guides/?$', $rules);
        $this->assertArrayNotHasKey('articles/?$', $rules);
    }

    public function testReservedSlugFallsBack(): void
    {
        $this->assertSame('articles', AP_Article_Settings::sanitizeBase('forums'));
        $this->assertSame('articles', AP_Article_Settings::sanitizeBase(''));
        $this->assertSame('guides', AP_Article_Settings::sanitizeBase('Guides'));
    }

    public function testTocRespectsMinAndDepthAndOff(): void
    {
        $html = '<h2>One</h2><h3>Two</h3><h4>Three</h4>';

        AP_Article_Settings::update([
            'article_base' => 'articles',
            'article_toc' => '1',
            'article_toc_min_headings' => '3',
            'article_toc_max_depth' => '3',
            'article_show_history' => '1',
            'article_show_series' => '1',
            'article_show_byline' => '1',
        ], $this->db);
        AP_Options::flushCache();
        $processed = AP_Article_Toc::process($html, $this->db);
        $this->assertSame('', $processed['toc'], 'h4 excluded so only 2 headings, below min 3');
        $this->assertCount(2, $processed['headings']);

        AP_Article_Settings::update([
            'article_base' => 'articles',
            'article_toc' => '1',
            'article_toc_min_headings' => '3',
            'article_toc_max_depth' => '4',
            'article_show_history' => '1',
            'article_show_series' => '1',
            'article_show_byline' => '1',
        ], $this->db);
        AP_Options::flushCache();
        $processed = AP_Article_Toc::process($html, $this->db);
        $this->assertNotSame('', $processed['toc']);
        $this->assertCount(3, $processed['headings']);
        $this->assertStringContainsString('#three', $processed['toc']);

        AP_Article_Settings::update([
            'article_base' => 'articles',
            'article_toc_min_headings' => '1',
            'article_toc_max_depth' => '4',
            'article_show_history' => '1',
            'article_show_series' => '1',
            'article_show_byline' => '1',
        ], $this->db);
        AP_Options::flushCache();
        $processed = AP_Article_Toc::process($html, $this->db);
        $this->assertSame('', $processed['toc'], 'TOC checkbox omitted is off');
    }

    public function testArticleArchiveUsesPerPageSetting(): void
    {
        AP_Article_Settings::update([
            'article_base' => 'articles',
            'article_per_page' => '4',
            'article_toc' => '1',
            'article_toc_min_headings' => '3',
            'article_toc_max_depth' => '3',
            'article_show_history' => '1',
            'article_show_series' => '1',
            'article_show_byline' => '1',
        ], $this->db);
        AP_Options::flushCache();
        AP_Rewrite::flushRules($this->db);

        $vars = AP_Rewrite::parseRequest('articles/', [], $this->db);
        $args = AP_Rewrite::toQueryArgs($vars, $this->db);
        $this->assertSame('article', $args['post_type'] ?? null);
        $this->assertSame(4, (int) $args['posts_per_page']);
    }
}
