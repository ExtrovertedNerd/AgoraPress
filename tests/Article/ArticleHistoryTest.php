<?php

/**
 * Tests for AP_Article_History last-updated and revision notes.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Article;

use AP_Article;
use AP_Article_History;
use AP_DB;
use AP_Migrator;
use AP_Post;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Article_History::class)]
final class ArticleHistoryTest extends TestCase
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
        require_once $this->root . '/ap-includes/class-ap-article.php';
        require_once $this->root . '/ap-includes/class-ap-article-history.php';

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

    public function testLastUpdatedPrefersModified(): void
    {
        $post = new AP_Post();
        $post->post_date = '2026-01-01 00:00:00';
        $post->post_modified = '2026-02-02 12:00:00';
        $this->assertSame('2026-02-02 12:00:00', AP_Article_History::lastUpdated($post));

        $post->post_modified = '';
        $this->assertSame('2026-01-01 00:00:00', AP_Article_History::lastUpdated($post));
    }

    public function testRevisionNotesRoundTrip(): void
    {
        $id = AP_Post::insert([
            'post_title' => 'Notes',
            'post_content' => 'A',
            'post_status' => 'publish',
            'post_type' => 'article',
        ], $this->db);
        $revId = AP_Post::saveRevision($id, $this->db);
        $this->assertGreaterThan(0, $revId);
        $this->assertTrue(AP_Article_History::setNote($revId, '  Fixed typo  ', $this->db));
        $this->assertSame('Fixed typo', AP_Article_History::getNote($revId, $this->db));
        $this->assertSame('', AP_Article_History::getNote(99999, $this->db));

        $notes = AP_Article_History::notes($id, $this->db);
        $this->assertNotSame([], $notes);
        $this->assertSame($revId, $notes[0]['id']);
        $this->assertSame('Fixed typo', $notes[0]['note']);
        $this->assertArrayHasKey('date', $notes[0]);

        $this->assertTrue(AP_Article_History::setNote($revId, '   ', $this->db));
        $this->assertSame('', AP_Article_History::getNote($revId, $this->db));
        $this->assertFalse(AP_Article_History::setNote(0, 'nope', $this->db));
        $this->assertSame([], AP_Article_History::notes(0, $this->db));
    }

    public function testHistoryHtmlIncludesUpdatedAndEscapedNote(): void
    {
        $id = AP_Post::insert([
            'post_title' => 'Html',
            'post_content' => 'A',
            'post_status' => 'publish',
            'post_type' => 'article',
            'post_modified' => '2026-03-04 05:06:07',
        ], $this->db);
        $post = AP_Post::get($id, $this->db);
        $this->assertNotNull($post);
        $html = AP_Article_History::historyHtml($post, $this->db);
        $this->assertStringContainsString('class="ap-article-history"', $html);
        $this->assertStringContainsString('Last updated', $html);
        $this->assertStringContainsString(AP_Article_History::lastUpdated($post), $html);

        $revId = AP_Post::saveRevision($id, $this->db);
        AP_Article_History::setNote($revId, 'A <b>bold</b> & note', $this->db);
        $html = AP_Article_History::historyHtml($post, $this->db);
        $this->assertStringContainsString('ap-article-history__list', $html);
        $this->assertStringContainsString('A &lt;b&gt;bold&lt;/b&gt; &amp; note', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html);
    }
}
