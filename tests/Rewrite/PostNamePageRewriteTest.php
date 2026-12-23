<?php

/**
 * Regression: top-level pages under the /%postname%/ structure resolve as pages.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Rewrite;

use AP_DB;
use AP_Migrator;
use AP_Post;
use AP_Rewrite;
use AP_Taxonomy;
use PDO;
use PHPUnit\Framework\TestCase;

final class PostNamePageRewriteTest extends TestCase
{
    private AP_DB $db;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/ap-includes/version.php';
        require_once $root . '/ap-includes/class-ap-db.php';
        require_once $root . '/ap-includes/class-ap-migrator.php';
        require_once $root . '/ap-includes/class-ap-post.php';
        require_once $root . '/ap-includes/class-ap-taxonomy.php';
        require_once $root . '/ap-includes/class-ap-query.php';
        require_once $root . '/ap-includes/class-ap-rewrite.php';
        require_once $root . '/ap-includes/functions.php';

        AP_Post::resetRegistry();
        AP_Taxonomy::resetRegistry();
        AP_Rewrite::resetCache();

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        (new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath()))->migrate();
        AP_Post::ensureBuiltins();
        AP_Taxonomy::ensureBuiltins();
        $this->db->insert('options', ['option_name' => 'home', 'option_value' => 'https://example.test']);
        AP_Rewrite::setStructure(AP_Rewrite::STRUCTURE_POST_NAME, $this->db);
    }

    private function insert(string $type, string $slug, string $status = 'publish'): int
    {
        return AP_Post::insert([
            'post_title' => ucfirst($slug) . ' ' . $type,
            'post_type' => $type,
            'post_status' => $status,
            'post_name' => $slug,
            'post_content' => 'Body',
        ], $this->db);
    }

    public function testTopLevelPageResolvesAsPage(): void
    {
        $page = $this->insert('page', 'about');
        $this->insert('post', 'hello');

        $vars = AP_Rewrite::parseRequest('about', [], $this->db);
        $this->assertSame('about', $vars['pagename'] ?? null);
        $this->assertArrayNotHasKey('name', $vars);

        $q = AP_Rewrite::queryFromVars($vars, $this->db);
        $this->assertSame(1, $q->post_count);
        $this->assertSame($page, $q->posts[0]->ID);
        $this->assertTrue($q->is_page);
        $this->assertFalse($q->is_single);
    }

    public function testMultipageTopLevelPageKeepsPageNumber(): void
    {
        $this->insert('page', 'about');
        $vars = AP_Rewrite::parseRequest('about/page/2', [], $this->db);
        $this->assertSame('about', $vars['pagename'] ?? null);
        $this->assertSame(2, (int) ($vars['page'] ?? 0));
        $this->assertTrue(AP_Rewrite::queryFromVars($vars, $this->db)->is_page);
    }

    public function testPostSlugStillResolvesAsPost(): void
    {
        $post = $this->insert('post', 'hello');
        $vars = AP_Rewrite::parseRequest('hello', [], $this->db);
        $this->assertSame('hello', $vars['name'] ?? null);
        $q = AP_Rewrite::queryFromVars($vars, $this->db);
        $this->assertSame($post, $q->posts[0]->ID ?? 0);
        $this->assertTrue($q->is_single);
    }

    public function testPostWinsWhenPostAndPageShareSlug(): void
    {
        $post = $this->insert('post', 'about');
        $this->insert('page', 'about');
        $vars = AP_Rewrite::parseRequest('about', [], $this->db);
        $this->assertSame('about', $vars['name'] ?? null);
        $q = AP_Rewrite::queryFromVars($vars, $this->db);
        $this->assertSame($post, $q->posts[0]->ID ?? 0);
    }

    public function testUnknownSlugKeepsPreviousBehavior(): void
    {
        $vars = AP_Rewrite::parseRequest('no-such-thing', [], $this->db);
        $this->assertSame('no-such-thing', $vars['name'] ?? null);
    }
}
