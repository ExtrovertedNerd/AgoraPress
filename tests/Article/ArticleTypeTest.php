<?php

/**
 * Tests for AP_Article type registration and stable URLs.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Article;

use AP_Article;
use AP_DB;
use AP_Migrator;
use AP_Post;
use AP_Rewrite;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Article::class)]
final class ArticleTypeTest extends TestCase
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
        require_once $this->root . '/ap-includes/class-ap-rewrite.php';
        require_once $this->root . '/ap-includes/class-ap-article.php';
        require_once $this->root . '/ap-includes/functions.php';

        AP_Post::resetRegistry();
        AP_Rewrite::resetCache();

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        $migrator = new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath());
        $migrator->migrate();

        // Dated blog structure, so permalinks prove articles stay on /articles/{slug}/.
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
    }

    protected function tearDown(): void
    {
        AP_Post::resetRegistry();
        AP_Rewrite::resetCache();
    }

    public function testRegisterCreatesPublicArticleType(): void
    {
        AP_Article::register();
        AP_Article::register();

        $this->assertSame('article', AP_Article::TYPE);
        $this->assertSame('articles', AP_Article::ARCHIVE_SLUG);
        $this->assertTrue(AP_Post::typeExists('article'));
        $this->assertFalse(AP_Post::typeIsHierarchical('article'));
        $this->assertTrue(AP_Post::typeSupports('article', 'revisions'));
        $this->assertTrue(AP_Post::typeSupports('article', 'excerpt'));
        $this->assertTrue(AP_Post::typeSupports('article', 'thumbnail'));
        $this->assertFalse(AP_Post::typeSupports('article', 'page-attributes'));

        $obj = AP_Post::getTypeObject('article');
        $this->assertNotNull($obj);
        $this->assertSame('Articles', $obj['label']);
        $this->assertTrue(!empty($obj['public']));
        $this->assertTrue(!empty($obj['has_archive']));
        $this->assertTrue(!empty($obj['show_ui']));
        $this->assertSame('post', $obj['capability_type']);
    }

    public function testInsertUsesArticleTypeAndUniqueSlug(): void
    {
        AP_Article::register();
        $id = AP_Post::insert([
            'post_title' => 'Brain in a Jar',
            'post_name' => 'brain-in-a-jar',
            'post_content' => 'Hello',
            'post_status' => 'publish',
            'post_type' => 'article',
        ], $this->db);
        $this->assertGreaterThan(0, $id);
        $post = AP_Post::get($id, $this->db);
        $this->assertNotNull($post);
        $this->assertSame('article', $post->post_type);
        $this->assertSame('brain-in-a-jar', $post->post_name);

        $this->assertSame('/articles/', AP_Article::path());
        $this->assertSame('/articles/', AP_Article::path(''));
        $this->assertSame('/articles/brain-in-a-jar/', AP_Article::path('brain-in-a-jar'));
        $this->assertSame('/articles/brain-in-a-jar/', AP_Article::path('/brain-in-a-jar/'));
        $this->assertSame('/articles/topic/hardware/', AP_Article::topicPath('hardware'));
        $this->assertSame('/articles/topic/hardware/', AP_Article::topicPath('/hardware/'));
        $this->assertSame('/articles/', AP_Article::topicPath(''));

        $this->assertSame('https://example.test/articles/brain-in-a-jar/', AP_Article::permalink($post, $this->db));
        $this->assertSame('https://example.test/articles/brain-in-a-jar/', AP_Article::permalink($id, $this->db));
        $this->assertSame('', AP_Article::permalink(99999, $this->db));
        $this->assertSame('https://example.test/articles/', AP_Article::archiveUrl($this->db));
        $this->assertSame('https://example.test/articles/topic/hardware/', AP_Article::topicUrl('hardware', $this->db));
    }

    public function testPermalinkFallsBackToIdWhenSlugEmpty(): void
    {
        AP_Article::register();
        $post = new AP_Post();
        $post->ID = 42;
        $post->post_type = 'article';
        $post->post_name = '';
        $this->assertSame('https://example.test/articles/42/', AP_Article::permalink($post, $this->db));

        $page = new AP_Post();
        $page->ID = 7;
        $page->post_type = 'page';
        $page->post_name = 'about';
        $this->assertSame('', AP_Article::permalink($page, $this->db));
    }

    public function testRewriteRulesOrderAndTemplates(): void
    {
        $rules = AP_Article::rewriteRules();
        $this->assertSame([
            'articles/topic/([^/]+)/page/?([0-9]{1,})/?$' => 'post_type=article&article_topic=$matches[1]&paged=$matches[2]',
            'articles/topic/([^/]+)/?$' => 'post_type=article&article_topic=$matches[1]',
            'articles/page/?([0-9]{1,})/?$' => 'post_type=article&paged=$matches[1]',
            'articles/?$' => 'post_type=article',
            'articles/([^/]+)/?$' => 'post_type=article&name=$matches[1]',
        ], $rules);
        $keys = array_keys($rules);
        $this->assertTrue(array_search('articles/topic/([^/]+)/?$', $keys, true) < array_search('articles/([^/]+)/?$', $keys, true));
    }
}
