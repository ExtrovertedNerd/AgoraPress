<?php

/**
 * Tests for Articles rewrite, permalink, and query wiring.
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
use AP_Rewrite;
use AP_Taxonomy;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Article::class)]
#[CoversClass(AP_Rewrite::class)]
final class ArticleWiringTest extends TestCase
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
        require_once $this->root . '/ap-includes/class-ap-rewrite.php';
        require_once $this->root . '/ap-includes/class-ap-article.php';
        require_once $this->root . '/ap-includes/class-ap-article-topics.php';
        require_once $this->root . '/ap-includes/functions.php';

        AP_Post::resetRegistry();
        AP_Taxonomy::resetRegistry();
        AP_Rewrite::resetCache();

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        (new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath()))->migrate();
        AP_Article::register();
        AP_Article_Topics::register();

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
            'option_value' => '',
            'autoload' => 'yes',
        ]);
    }

    protected function tearDown(): void
    {
        AP_Post::resetRegistry();
        AP_Taxonomy::resetRegistry();
        AP_Rewrite::resetCache();
        unset($GLOBALS['ap_query'], $GLOBALS['ap_post']);
    }

    public function testPrettyUrlsAreStableAndNonDated(): void
    {
        AP_Rewrite::setStructure(AP_Rewrite::STRUCTURE_DAY_NAME, $this->db);
        $this->assertTrue(AP_Rewrite::usingPermalinks($this->db));

        $id = AP_Post::insert([
            'post_title' => 'Brain in a Jar',
            'post_name' => 'brain-in-a-jar',
            'post_content' => 'Hello',
            'post_status' => 'publish',
            'post_type' => 'article',
            'post_date' => '2026-08-03 12:00:00',
        ], $this->db);

        $this->assertSame(
            'https://example.test/articles/brain-in-a-jar/',
            AP_Rewrite::getPermalink($id, $this->db)
        );
        $this->assertSame(
            'https://example.test/articles/',
            AP_Article::archiveUrl($this->db)
        );

        $rules = AP_Rewrite::generateRules($this->db);
        $this->assertArrayHasKey('articles/?$', $rules);
        $this->assertArrayHasKey('articles/([^/]+)/?$', $rules);
        $this->assertArrayHasKey('articles/topic/([^/]+)/?$', $rules);

        $single = AP_Rewrite::parseRequest('articles/brain-in-a-jar', [], $this->db);
        $this->assertSame('article', $single['post_type'] ?? '');
        $this->assertSame('brain-in-a-jar', $single['name'] ?? '');

        $archive = AP_Rewrite::parseRequest('articles', [], $this->db);
        $this->assertSame('article', $archive['post_type'] ?? '');
        $this->assertArrayNotHasKey('name', $archive);

        $topic = AP_Rewrite::parseRequest('articles/topic/hardware', [], $this->db);
        $this->assertSame('article', $topic['post_type'] ?? '');
        $this->assertSame('hardware', $topic['article_topic'] ?? '');
    }

    public function testPlainPermalinksAndTopicQuery(): void
    {
        $this->assertFalse(AP_Rewrite::usingPermalinks($this->db));
        $id = AP_Post::insert([
            'post_title' => 'Fan Guide',
            'post_name' => 'fan-guide',
            'post_content' => 'x',
            'post_status' => 'publish',
            'post_type' => 'article',
        ], $this->db);
        $this->assertSame(
            'https://example.test/?post_type=article&p=' . $id,
            AP_Rewrite::getPermalink($id, $this->db)
        );

        AP_Article_Topics::set($id, ['hardware'], $this->db);
        $this->assertSame(
            'https://example.test/?post_type=article&article_topic=hardware',
            AP_Article::topicUrl('hardware', $this->db)
        );

        $q = new AP_Query(['article_topic' => 'hardware', 'posts_per_page' => 20], $this->db);
        $this->assertTrue($q->is_tax);
        $this->assertSame('article', $q->get('post_type'));
        $this->assertCount(1, $q->posts);
        $this->assertSame('fan-guide', $q->posts[0]->post_name);

        $archive = new AP_Query(['post_type' => 'article'], $this->db);
        $this->assertTrue($archive->is_post_type_archive);
        $this->assertCount(1, $archive->posts);
    }

    public function testThemeTemplatesExist(): void
    {
        $theme = $this->root . '/ap-content/themes/agora';
        $this->assertFileExists($theme . '/single-article.php');
        $this->assertFileExists($theme . '/archive-article.php');
        $this->assertFileExists($theme . '/taxonomy-article_topic.php');
        $this->assertFileExists($theme . '/article.css');
    }
}
