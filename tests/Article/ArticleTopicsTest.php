<?php

/**
 * Tests for AP_Article_Topics taxonomy and listing.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Article;

use AP_Article;
use AP_Article_Topics;
use AP_DB;
use AP_Migrator;
use AP_Post;
use AP_Query;
use AP_Taxonomy;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Article_Topics::class)]
final class ArticleTopicsTest extends TestCase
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
        require_once $this->root . '/ap-includes/class-ap-taxonomy.php';
        require_once $this->root . '/ap-includes/class-ap-query.php';
        require_once $this->root . '/ap-includes/class-ap-article.php';
        require_once $this->root . '/ap-includes/class-ap-article-topics.php';

        AP_Post::resetRegistry();
        AP_Taxonomy::resetRegistry();
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        (new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath()))->migrate();
        AP_Article::register();
        AP_Article_Topics::register();
    }

    protected function tearDown(): void
    {
        AP_Post::resetRegistry();
        AP_Taxonomy::resetRegistry();
    }

    public function testRegisterAndAssignTopics(): void
    {
        AP_Article_Topics::register();
        $this->assertTrue(AP_Taxonomy::exists('article_topic'));
        $this->assertTrue(AP_Taxonomy::isHierarchical('article_topic'));
        $this->assertSame(['article_topic'], AP_Taxonomy::getObjectTaxonomies('article'));
        $this->assertNotContains('article_topic', AP_Taxonomy::getObjectTaxonomies('post'));

        $obj = AP_Taxonomy::getObject('article_topic');
        $this->assertNotNull($obj);
        $this->assertSame('Topics', $obj['label']);
        $this->assertSame('article_topic', $obj['query_var'] ?? '');

        $id = AP_Post::insert([
            'post_title' => 'Fan',
            'post_name' => 'fan',
            'post_content' => 'x',
            'post_status' => 'publish',
            'post_type' => 'article',
        ], $this->db);
        AP_Article_Topics::set($id, ['hardware'], $this->db);
        $terms = AP_Article_Topics::get($id, $this->db);
        $this->assertNotSame([], $terms);
        $slugs = array_map(static fn ($t) => (string) $t->slug, $terms);
        $this->assertContains('hardware', $slugs);
    }

    public function testApplyQueryVarsAndListByTopic(): void
    {
        $hw = AP_Post::insert([
            'post_title' => 'Hardware piece',
            'post_name' => 'hardware-piece',
            'post_content' => 'x',
            'post_status' => 'publish',
            'post_type' => 'article',
        ], $this->db);
        $sw = AP_Post::insert([
            'post_title' => 'Software piece',
            'post_name' => 'software-piece',
            'post_content' => 'x',
            'post_status' => 'publish',
            'post_type' => 'article',
        ], $this->db);
        AP_Article_Topics::set($hw, ['hardware'], $this->db);
        AP_Article_Topics::set($sw, ['software'], $this->db);

        $qv = AP_Article_Topics::applyQueryVars(['article_topic' => ' hardware ']);
        $this->assertSame('article', $qv['post_type']);
        $this->assertSame('article_topic', $qv['tax_query'][0]['taxonomy']);
        $this->assertSame(['hardware'], $qv['tax_query'][0]['terms']);

        $listed = AP_Article_Topics::list('hardware', ['posts_per_page' => 20], $this->db);
        $this->assertCount(1, $listed);
        $this->assertSame('hardware-piece', $listed[0]->post_name);

        $all = AP_Article_Topics::list(null, ['posts_per_page' => 20], $this->db);
        $this->assertCount(2, $all);
        $this->assertSame([], AP_Article_Topics::list('missing-topic', [], $this->db));
    }
}
