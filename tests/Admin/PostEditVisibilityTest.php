<?php

/**
 * Regression tests for editor status, visibility, and publish date handling.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Admin;

use AP_Admin_Post_Edit;
use AP_DB;
use AP_Migrator;
use AP_Options;
use AP_Post;
use AP_Roles;
use AP_Taxonomy;
use AP_User;
use PDO;
use PHPUnit\Framework\TestCase;

final class PostEditVisibilityTest extends TestCase
{
    private AP_DB $db;

    private int $actorId = 0;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/ap-includes/version.php';
        require_once $root . '/ap-includes/class-ap-db.php';
        require_once $root . '/ap-includes/class-ap-migrator.php';
        require_once $root . '/ap-includes/class-ap-post.php';
        require_once $root . '/ap-includes/class-ap-taxonomy.php';
        require_once $root . '/ap-includes/functions.php';
        require_once $root . '/ap-admin/includes/class-ap-admin.php';
        require_once $root . '/ap-admin/includes/class-ap-admin-post-edit.php';

        foreach (
            [
            'AP_NONCE_KEY' => 'test-nonce-key-' . str_repeat('n', 32),
            'AP_NONCE_SALT' => 'test-nonce-salt-' . str_repeat('s', 32),
            'AP_LOGGED_IN_KEY' => 'test-logged-in-key-' . str_repeat('a', 32),
            'AP_LOGGED_IN_SALT' => 'test-logged-in-salt-' . str_repeat('b', 32),
            ] as $const => $value
        ) {
            if (!defined($const)) {
                define($const, $value);
            }
        }

        AP_Roles::flushCache();
        AP_Options::flushCache();
        AP_Post::resetRegistry();
        AP_Taxonomy::resetRegistry();

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        (new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath()))->migrate();
        AP_Roles::ensureDefaults($this->db);
        AP_Post::ensureBuiltins();
        AP_Taxonomy::ensureBuiltins();

        $admin = AP_User::create([
            'user_login' => 'editadmin',
            'user_email' => 'editadmin@example.test',
            'password' => 'password123',
            'role' => 'administrator',
        ], $this->db);
        $this->actorId = (int) $admin['id'];
    }

    private function makePost(string $status, string $password = ''): int
    {
        return AP_Post::insert([
            'post_title' => 'Visibility sample',
            'post_content' => 'Body',
            'post_type' => 'post',
            'post_status' => $status,
            'post_password' => $password,
            'post_author' => $this->actorId,
        ], $this->db);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array{ok: bool, id: int, message_key: string, errors: list<string>, post: ?AP_Post}
     */
    private function saveExisting(int $id, array $fields): array
    {
        $input = array_merge([
            'post_ID' => $id,
            'post_title' => 'Visibility sample',
            'post_content' => 'Body',
            'post_type' => 'post',
            '_ap_nonce' => ap_create_nonce('update-post-' . $id, $this->actorId),
        ], $fields);

        return AP_Admin_Post_Edit::save($input, $this->actorId, $this->db);
    }

    public function testStatusPrivateWithDefaultPublicVisibilityMakesPostPrivate(): void
    {
        $id = $this->makePost('publish');
        $result = $this->saveExisting($id, [
            'post_status' => 'private',
            'visibility' => 'public',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('private', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testPrivatePostCanBeMadePublicAgain(): void
    {
        $id = $this->makePost('private');
        $result = $this->saveExisting($id, [
            'post_status' => 'private',
            'visibility' => 'public',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('publish', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testPrivatePostCanReturnToDraftViaStatus(): void
    {
        $id = $this->makePost('private');
        $result = $this->saveExisting($id, [
            'post_status' => 'draft',
            'visibility' => 'private',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('draft', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testPrivatePostCanReturnToDraftViaSaveDraftButton(): void
    {
        $id = $this->makePost('private');
        $result = $this->saveExisting($id, [
            'post_status' => 'private',
            'visibility' => 'private',
            'save_action' => 'draft',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('draft', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testPrivateVisibilityStillKeepsPublishedChoicePrivate(): void
    {
        $id = $this->makePost('publish');
        $result = $this->saveExisting($id, [
            'post_status' => 'publish',
            'visibility' => 'private',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('private', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testPasswordProtectedWithEmptyPasswordIsRejected(): void
    {
        $id = $this->makePost('publish');
        $result = $this->saveExisting($id, [
            'post_status' => 'publish',
            'visibility' => 'password',
            'post_password' => '',
            'save_action' => 'publish',
        ]);
        $this->assertFalse($result['ok']);
        $this->assertNotSame([], $result['errors']);
        $post = AP_Post::get($id, $this->db);
        $this->assertSame('publish', $post?->post_status);
        $this->assertSame('', $post?->post_password);
    }

    public function testPasswordProtectedKeepsExistingPasswordWhenFieldLeftEmpty(): void
    {
        $id = $this->makePost('publish', 'keepme');
        $result = $this->saveExisting($id, [
            'post_status' => 'publish',
            'visibility' => 'password',
            'post_password' => '',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('keepme', AP_Post::get($id, $this->db)?->post_password);
    }

    public function testInvalidPublishDateIsRejected(): void
    {
        $id = $this->makePost('publish');
        $before = AP_Post::get($id, $this->db)?->post_date;
        foreach (['next tuesday', '2026-02-31 10:00:00', '2026-01-01 25:00:00'] as $bad) {
            $result = $this->saveExisting($id, [
                'post_status' => 'publish',
                'visibility' => 'public',
                'save_action' => 'publish',
                'post_date' => $bad,
            ]);
            $this->assertFalse($result['ok'], $bad);
            $this->assertSame($before, AP_Post::get($id, $this->db)?->post_date, $bad);
        }
    }

    public function testValidPublishDateIsSaved(): void
    {
        $id = $this->makePost('publish');
        $result = $this->saveExisting($id, [
            'post_status' => 'publish',
            'visibility' => 'public',
            'save_action' => 'publish',
            'post_date' => '2026-03-04 05:06:07',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('2026-03-04 05:06:07', AP_Post::get($id, $this->db)?->post_date);
    }

    public function testPrivatePostDropdownDraftWithUpdateButtonBecomesDraft(): void
    {
        $id = $this->makePost('private');
        $result = $this->saveExisting($id, [
            'post_status' => 'draft',
            'visibility' => 'private',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('draft', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testPrivatePostDropdownPendingWithUpdateButtonBecomesPending(): void
    {
        $id = $this->makePost('private');
        $result = $this->saveExisting($id, [
            'post_status' => 'pending',
            'visibility' => 'private',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('pending', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testPrivatePostDropdownDraftWithPublicVisibilityBecomesDraft(): void
    {
        $id = $this->makePost('private');
        $result = $this->saveExisting($id, [
            'post_status' => 'draft',
            'visibility' => 'public',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('draft', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testPublishedPostDropdownDraftWithUpdateButtonBecomesDraft(): void
    {
        $id = $this->makePost('publish');
        $result = $this->saveExisting($id, [
            'post_status' => 'draft',
            'visibility' => 'public',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('draft', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testPublishedPostDropdownPendingWithUpdateButtonBecomesPending(): void
    {
        $id = $this->makePost('publish');
        $result = $this->saveExisting($id, [
            'post_status' => 'pending',
            'visibility' => 'public',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('pending', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testPublishedPostUpdateWithoutDropdownChangeStaysPublished(): void
    {
        $id = $this->makePost('publish');
        $result = $this->saveExisting($id, [
            'post_status' => 'publish',
            'visibility' => 'public',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('publish', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testPrivatePostUpdateWithoutDropdownChangeStaysPrivate(): void
    {
        $id = $this->makePost('private');
        $result = $this->saveExisting($id, [
            'post_status' => 'private',
            'visibility' => 'private',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('private', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testExistingDraftPublishButtonStillPublishes(): void
    {
        $id = $this->makePost('draft');
        $result = $this->saveExisting($id, [
            'post_status' => 'draft',
            'visibility' => 'public',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('publish', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testExistingPendingPublishButtonStillPublishes(): void
    {
        $id = $this->makePost('pending');
        $result = $this->saveExisting($id, [
            'post_status' => 'pending',
            'visibility' => 'public',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('publish', AP_Post::get($id, $this->db)?->post_status);
    }

    public function testPasswordProtectedWithWhitespaceOnlyPasswordIsRejected(): void
    {
        $id = $this->makePost('publish');
        $result = $this->saveExisting($id, [
            'post_status' => 'publish',
            'visibility' => 'password',
            'post_password' => '   ',
            'save_action' => 'publish',
        ]);
        $this->assertFalse($result['ok']);
        $this->assertNotSame([], $result['errors']);
        $post = AP_Post::get($id, $this->db);
        $this->assertSame('publish', $post?->post_status);
        $this->assertSame('', $post?->post_password);
    }

    public function testNewPasswordProtectedPostWithWhitespaceOnlyPasswordIsNotCreated(): void
    {
        $result = AP_Admin_Post_Edit::save([
            'post_title' => 'Spaces only',
            'post_content' => 'Body',
            'post_type' => 'post',
            'post_status' => 'draft',
            'visibility' => 'password',
            'post_password' => " \t ",
            'save_action' => 'publish',
            '_ap_nonce' => ap_create_nonce('new-post', $this->actorId),
        ], $this->actorId, $this->db);
        $this->assertFalse($result['ok']);
        $this->assertSame(0, $result['id']);
    }

    public function testPasswordProtectedKeepsExistingPasswordWhenFieldIsWhitespaceOnly(): void
    {
        $id = $this->makePost('publish', 'keepme');
        $result = $this->saveExisting($id, [
            'post_status' => 'publish',
            'visibility' => 'password',
            'post_password' => '   ',
            'save_action' => 'publish',
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('keepme', AP_Post::get($id, $this->db)?->post_password);
    }
}
