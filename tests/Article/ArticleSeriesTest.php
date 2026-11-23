<?php

/**
 * Tests for AP_Article_Series membership and prev/next nav.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Article;

use AP_Article;
use AP_Article_Series;
use AP_DB;
use AP_Migrator;
use AP_Post;
use AP_Query;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Article_Series::class)]
final class ArticleSeriesTest extends TestCase
{
    private string $root;

    private AP_DB $db;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/version.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';
        require_once $this->root . '/ap-includes/class-ap-post.php';
        require_once $this->root . '/ap-includes/class-ap-query.php';
        require_once $this->root . '/ap-includes/class-ap-article.php';
        require_once $this->root . '/ap-includes/class-ap-article-series.php';

        AP_Post::resetRegistry();
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        (new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath()))->migrate();
        AP_Article::register();
    }

    protected function tearDown(): void
    {
        AP_Post::resetRegistry();
    }

    private function insertArticle(string $title, string $slug, string $date = '2026-01-01 00:00:00'): int
    {
        return AP_Post::insert([
            'post_title' => $title,
            'post_name' => $slug,
            'post_content' => $title,
            'post_status' => 'publish',
            'post_type' => 'article',
            'post_date' => $date,
        ], $this->db);
    }

    public function testSetClearAndNeighbors(): void
    {
        $a = $this->insertArticle('One', 'one', '2026-01-01 00:00:00');
        $b = $this->insertArticle('Two', 'two', '2026-01-02 00:00:00');
        $c = $this->insertArticle('Three', 'three', '2026-01-03 00:00:00');
        $other = $this->insertArticle('Other', 'other');

        $this->assertTrue(AP_Article_Series::set($a, 'Brain In A Jar', 2, $this->db));
        $this->assertTrue(AP_Article_Series::set($b, 'brain-in-a-jar', 1, $this->db));
        $this->assertTrue(AP_Article_Series::set($c, 'brain-in-a-jar', 3, $this->db));
        $this->assertTrue(AP_Article_Series::set($other, 'elsewhere', 1, $this->db));

        $this->assertSame('brain-in-a-jar', AP_Article_Series::slug($a, $this->db));
        $this->assertSame(2, AP_Article_Series::order($a, $this->db));

        $members = AP_Article_Series::members('Brain In A Jar', $this->db);
        $this->assertCount(3, $members);
        $this->assertSame(['two', 'one', 'three'], array_map(static fn ($p) => $p->post_name, $members));

        $nav = AP_Article_Series::neighbors($a, $this->db);
        $this->assertSame('brain-in-a-jar', $nav['series']);
        $this->assertNotNull($nav['previous']);
        $this->assertNotNull($nav['next']);
        $this->assertSame('two', $nav['previous']->post_name);
        $this->assertSame('three', $nav['next']->post_name);

        $first = AP_Article_Series::neighbors($b, $this->db);
        $this->assertNull($first['previous']);
        $this->assertSame('one', $first['next']->post_name ?? '');

        $this->assertTrue(AP_Article_Series::clear($other, $this->db));
        $this->assertSame('', AP_Article_Series::slug($other, $this->db));
        $this->assertSame([], AP_Article_Series::members('elsewhere', $this->db));
        $this->assertSame('', AP_Article_Series::neighbors($other, $this->db)['series']);
        $this->assertFalse(AP_Article_Series::set(0, 'x', 1, $this->db));
    }

    public function testNavHtmlAndEmptySlugClears(): void
    {
        $a = $this->insertArticle('One', 'one');
        $b = $this->insertArticle('Two', 'two');
        AP_Article_Series::set($a, 'series-x', 1, $this->db);
        AP_Article_Series::set($b, 'series-x', 2, $this->db);

        $html = AP_Article_Series::navHtml($a, $this->db);
        $this->assertStringContainsString('class="ap-article-series"', $html);
        $this->assertStringContainsString('series-x', $html);
        $this->assertStringContainsString('ap-article-series__next', $html);
        $this->assertStringContainsString('/articles/two/', $html);
        $this->assertStringContainsString('Two', $html);
        $this->assertStringNotContainsString('ap-article-series__prev', $html);

        $this->assertTrue(AP_Article_Series::set($a, '   ', 1, $this->db));
        $this->assertSame('', AP_Article_Series::slug($a, $this->db));
        $this->assertSame('', AP_Article_Series::navHtml($a, $this->db));
    }
}
