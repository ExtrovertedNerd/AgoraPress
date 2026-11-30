<?php

/**
 * Tests for AP_Rest — lightweight JSON REST API.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Rest;

use AP_Comment;
use AP_DB;
use AP_Migrator;
use AP_Options;
use AP_Post;
use AP_Rest;
use AP_Rewrite;
use AP_Roles;
use AP_Taxonomy;
use AP_User;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Rest::class)]
final class RestPostPasswordTest extends TestCase
{
    private string $root;

    private AP_DB $db;

    private int $adminId = 0;

    private int $authorId = 0;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/version.php';
        require_once $this->root . '/ap-includes/hooks.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';
        require_once $this->root . '/ap-includes/class-ap-options.php';
        require_once $this->root . '/ap-includes/class-ap-user.php';
        require_once $this->root . '/ap-includes/class-ap-roles.php';
        require_once $this->root . '/ap-includes/class-ap-post.php';
        require_once $this->root . '/ap-includes/class-ap-taxonomy.php';
        require_once $this->root . '/ap-includes/class-ap-comment.php';
        require_once $this->root . '/ap-includes/class-ap-rewrite.php';
        require_once $this->root . '/ap-includes/class-ap-nonce.php';
        require_once $this->root . '/ap-includes/class-ap-formatting.php';
        require_once $this->root . '/ap-includes/class-ap-rest.php';
        require_once $this->root . '/ap-includes/functions.php';

        AP_Rest::reset();
        AP_Post::resetRegistry();
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Roles::flushCache();
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');

        $migrator = new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath());
        $migrator->migrate();
        AP_Post::ensureBuiltins();
        AP_Taxonomy::ensureBuiltins();
        AP_Roles::ensureDefaults($this->db);

        $this->seedOption('blogname', 'REST Test Site');
        $this->seedOption('blogdescription', 'Unit tests for the REST API');
        $this->seedOption('home', 'https://example.test');
        $this->seedOption('siteurl', 'https://example.test');
        $this->seedOption('permalink_structure', '');
        $this->seedOption('rest_api_enabled', '1');
        $this->seedOption('ap_module_blog', '1');
        $this->seedOption('ap_module_static_pages', '1');
        $this->seedOption('ap_module_forum', '0');

        // Auth salts for nonces.
        if (!defined('AP_AUTH_KEY')) {
            define('AP_AUTH_KEY', 'rest-test-auth-key');
        }
        if (!defined('AP_AUTH_SALT')) {
            define('AP_AUTH_SALT', 'rest-test-auth-salt');
        }
        if (!defined('AP_NONCE_KEY')) {
            define('AP_NONCE_KEY', 'rest-test-nonce-key');
        }
        if (!defined('AP_NONCE_SALT')) {
            define('AP_NONCE_SALT', 'rest-test-nonce-salt');
        }
        if (!defined('AP_LOGGED_IN_KEY')) {
            define('AP_LOGGED_IN_KEY', 'rest-test-logged-in-key');
        }
        if (!defined('AP_LOGGED_IN_SALT')) {
            define('AP_LOGGED_IN_SALT', 'rest-test-logged-in-salt');
        }

        $admin = AP_User::create([
            'user_login' => 'restadmin',
            'user_email' => 'restadmin@example.test',
            'user_pass' => 'AdminPass-99!',
            'display_name' => 'REST Admin',
            'role' => 'administrator',
        ], $this->db);
        $this->assertTrue($admin['ok']);
        $this->adminId = (int) $admin['id'];

        $author = AP_User::create([
            'user_login' => 'restauthor',
            'user_email' => 'restauthor@example.test',
            'user_pass' => 'AuthorPass-99!',
            'display_name' => 'REST Author',
            'role' => 'author',
        ], $this->db);
        $this->assertTrue($author['ok']);
        $this->authorId = (int) $author['id'];

        $GLOBALS['apdb'] = $this->db;
    }

    protected function tearDown(): void
    {
        AP_Rest::reset();
        AP_Post::resetRegistry();
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Roles::flushCache();
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        unset($GLOBALS['apdb']);
    }

    private function seedOption(string $name, string $value): void
    {
        $existing = $this->db->getVar(
            'SELECT option_id FROM ' . $this->db->quoteIdentifier($this->db->table('options'))
            . ' WHERE option_name = ? LIMIT 1',
            [$name]
        );
        if ($existing !== null && (int) $existing > 0) {
            $this->db->update(
                'options',
                ['option_value' => $value],
                ['option_name' => $name]
            );
        } else {
            $this->db->insert('options', [
                'option_name' => $name,
                'option_value' => $value,
                'autoload' => 'yes',
            ]);
        }
        AP_Options::flushCache();
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array{status: int, data: mixed, headers: array<string, string>}
     */
    private function dispatch(string $method, string $route, array $extra = []): array
    {
        return AP_Rest::dispatch(array_merge([
            'method' => $method,
            'route' => $route,
        ], $extra), $this->db);
    }

    private function lockedPost(): int
    {
        $id = AP_Post::insert([
            'post_title' => 'Locked REST',
            'post_content' => 'ap095-rest-body-token',
            'post_excerpt' => 'ap095-rest-excerpt-token',
            'post_status' => 'publish',
            'post_type' => 'post',
            'post_password' => 'Op3n-Sesame',
            'post_author' => $this->authorId,
            'comment_status' => 'open',
        ], $this->db);
        $this->assertGreaterThan(0, $id);

        return $id;
    }

    public function testPostsSearchDoesNotMatchLockedBody(): void
    {
        $this->lockedPost();
        foreach (['ap095-rest-body-token', 'ap095-rest-excerpt-token'] as $needle) {
            $res = $this->dispatch('GET', '/ap/v1/posts', ['params' => ['search' => $needle]]);
            $this->assertSame(200, $res['status']);
            $this->assertSame([], $res['data'], 'search must not match a locked body: ' . $needle);
        }
        $byTitle = $this->dispatch('GET', '/ap/v1/posts', ['params' => ['search' => 'Locked REST']]);
        $this->assertCount(1, $byTitle['data']);
        $this->assertSame('', $byTitle['data'][0]['content']['raw']);
        $this->assertSame('', $byTitle['data'][0]['content']['rendered']);
        $this->assertStringNotContainsString('ap095-rest', (string) json_encode($byTitle['data']));
    }

    public function testCommentsOnLockedPostAreNotPublic(): void
    {
        $id = $this->lockedPost();
        $cid = AP_Comment::insert([
            'comment_post_ID' => $id,
            'comment_author' => 'Guest',
            'comment_author_email' => 'g@example.test',
            'comment_content' => 'ap095-rest-comment-token',
            'comment_approved' => '1',
        ], $this->db, ['check_open' => false, 'run_spam' => false]);
        $this->assertGreaterThan(0, $cid);

        $list = $this->dispatch('GET', '/ap/v1/comments');
        $this->assertSame(200, $list['status']);
        $this->assertStringNotContainsString('ap095-rest-comment-token', (string) json_encode($list['data']));
        $byPost = $this->dispatch('GET', '/ap/v1/comments', ['params' => ['post' => $id]]);
        $this->assertStringNotContainsString('ap095-rest-comment-token', (string) json_encode($byPost['data']));

        $one = $this->dispatch('GET', '/ap/v1/comments/' . $cid);
        $this->assertSame(404, $one['status']);

        $private = AP_Post::insert([
            'post_title' => 'Private REST',
            'post_content' => 'x',
            'post_status' => 'private',
            'post_type' => 'post',
            'post_author' => $this->authorId,
        ], $this->db);
        $pcid = AP_Comment::insert([
            'comment_post_ID' => $private,
            'comment_author' => 'Guest',
            'comment_author_email' => 'g@example.test',
            'comment_content' => 'ap095-private-comment-token',
            'comment_approved' => '1',
        ], $this->db, ['check_open' => false, 'run_spam' => false]);
        $list2 = $this->dispatch('GET', '/ap/v1/comments');
        $this->assertStringNotContainsString('ap095-private-comment-token', (string) json_encode($list2['data']));
        $this->assertSame(404, $this->dispatch('GET', '/ap/v1/comments/' . $pcid)['status']);

        $open = AP_Post::insert([
            'post_title' => 'Open REST',
            'post_content' => 'x',
            'post_status' => 'publish',
            'post_type' => 'post',
            'post_author' => $this->authorId,
            'comment_status' => 'open',
        ], $this->db);
        $ocid = AP_Comment::insert([
            'comment_post_ID' => $open,
            'comment_author' => 'Guest',
            'comment_author_email' => 'g@example.test',
            'comment_content' => 'ap095-open-comment-token',
            'comment_approved' => '1',
        ], $this->db, ['check_open' => false, 'run_spam' => false]);
        $list3 = $this->dispatch('GET', '/ap/v1/comments');
        $this->assertStringContainsString('ap095-open-comment-token', (string) json_encode($list3['data']));
        $this->assertSame(200, $this->dispatch('GET', '/ap/v1/comments/' . $ocid)['status']);
    }
}
