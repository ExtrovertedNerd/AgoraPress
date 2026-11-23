<?php

/**
 * Articles module toggle: default on, off gates, at-least-one rule.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Article;

use AP_Article;
use AP_DB;
use AP_Migrator;
use AP_Options;
use AP_Post;
use AP_Query;
use AP_Rewrite;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Article::class)]
#[CoversClass(AP_Options::class)]
final class ArticleModuleTest extends TestCase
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
            'option_name' => 'siteurl',
            'option_value' => 'https://example.test',
            'autoload' => 'yes',
        ]);
        $this->db->insert('options', [
            'option_name' => 'permalink_structure',
            'option_value' => AP_Rewrite::STRUCTURE_DAY_NAME,
            'autoload' => 'yes',
        ]);
        AP_Article::register();
        AP_Rewrite::flushRules($this->db);
    }

    protected function tearDown(): void
    {
        AP_Post::resetRegistry();
        AP_Rewrite::resetCache();
        AP_Options::flushCache();
    }

    public function testDefaultOnWhenOptionMissing(): void
    {
        $this->assertArrayHasKey('articles', AP_Options::moduleOptionMap());
        $this->assertSame('ap_module_articles', AP_Options::MODULE_ARTICLES);
        $this->assertTrue(AP_Options::isModuleEnabled('articles', $this->db));
        $this->assertTrue(AP_Article::isEnabled($this->db));
        $this->assertNotEmpty(AP_Article::rewriteRules($this->db));
    }

    public function testOffRemovesRewriteRulesAnd404sPublicQuery(): void
    {
        $this->assertTrue(AP_Options::updateModules([
            'static_pages' => '1',
            'blog' => '1',
            'forum' => '1',
            'articles' => '0',
        ], $this->db));
        AP_Options::flushCache();
        $this->assertFalse(AP_Article::isEnabled($this->db));
        $this->assertSame([], AP_Article::rewriteRules($this->db));

        $vars = AP_Rewrite::parseRequest('articles/hello/', [], $this->db);
        $query = AP_Rewrite::queryFromVars($vars, $this->db);
        $this->assertTrue($query->is_404);
    }

    public function testArticlesAloneSatisfiesAtLeastOne(): void
    {
        $ok = AP_Options::updateModules([
            'static_pages' => '0',
            'blog' => '0',
            'forum' => '0',
            'articles' => '1',
        ], $this->db);
        $this->assertTrue($ok);
        $this->assertTrue(AP_Options::isModuleEnabled('articles', $this->db));
        $this->assertFalse(AP_Options::isModuleEnabled('blog', $this->db));
    }

    public function testAllFourOffIsRejected(): void
    {
        $ok = AP_Options::updateModules([
            'static_pages' => '0',
            'blog' => '0',
            'forum' => '0',
            'articles' => '0',
        ], $this->db);
        $this->assertFalse($ok);
        $this->assertTrue(AP_Options::isModuleEnabled('articles', $this->db));
    }
}
