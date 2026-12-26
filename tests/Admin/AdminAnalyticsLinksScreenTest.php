<?php

/**
 * ACP short-link screen: manage_options, nonce-protected CRUD, validation.
 *
 * SPEC D12: list slug, full short URL, destination, tags, active flag, and
 * 30-day hits. Create, edit, activate/deactivate, and delete forms.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Admin;

use AP_Admin_Analytics_Links;
use AP_Admin_Menu;
use AP_Analytics;
use AP_Analytics_Links;
use AP_DB;
use AP_Migrator;
use AP_Options;
use AP_Roles;
use AP_User;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Admin_Analytics_Links::class)]
final class AdminAnalyticsLinksScreenTest extends TestCase
{
    private string $root;

    private AP_DB $db;

    private int $adminId = 0;

    private int $subscriberId = 0;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/version.php';
        require_once $this->root . '/ap-includes/hooks.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';
        require_once $this->root . '/ap-includes/class-ap-options.php';
        require_once $this->root . '/ap-includes/class-ap-user.php';
        require_once $this->root . '/ap-includes/class-ap-session.php';
        require_once $this->root . '/ap-includes/class-ap-roles.php';
        require_once $this->root . '/ap-includes/class-ap-analytics.php';
        require_once $this->root . '/ap-includes/class-ap-analytics-links.php';
        require_once $this->root . '/ap-includes/class-ap-nonce.php';
        require_once $this->root . '/ap-includes/class-ap-admin-menu.php';
        require_once $this->root . '/ap-includes/functions.php';
        require_once $this->root . '/ap-admin/includes/class-ap-admin.php';

        if (!defined('AP_ANALYTICS_LINKS_LIBRARY')) {
            define('AP_ANALYTICS_LINKS_LIBRARY', true);
        }
        require_once $this->root . '/ap-admin/analytics-links.php';

        if (!defined('AP_NONCE_KEY')) {
            define('AP_NONCE_KEY', 'test-nonce-key-' . str_repeat('a', 32));
        }
        if (!defined('AP_NONCE_SALT')) {
            define('AP_NONCE_SALT', 'test-nonce-salt-' . str_repeat('b', 32));
        }
        if (!defined('AP_LOGGED_IN_KEY')) {
            define('AP_LOGGED_IN_KEY', 'test-logged-in-key-' . str_repeat('c', 32));
        }
        if (!defined('AP_LOGGED_IN_SALT')) {
            define('AP_LOGGED_IN_SALT', 'test-logged-in-salt-' . str_repeat('d', 32));
        }

        AP_Roles::flushCache();
        AP_Options::flushCache();
        AP_Analytics::resetRequestState();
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
        AP_Roles::ensureDefaults($this->db);
        $GLOBALS['apdb'] = $this->db;

        $admin = AP_User::create([
            'user_login' => 'linkadmin',
            'user_email' => 'linkadmin@example.com',
            'password' => 'password123',
            'role' => 'administrator',
        ], $this->db);
        $this->adminId = (int) $admin['id'];

        $sub = AP_User::create([
            'user_login' => 'linksub',
            'user_email' => 'linksub@example.com',
            'password' => 'password123',
            'role' => 'subscriber',
        ], $this->db);
        $this->subscriberId = (int) $sub['id'];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['apdb']);
        AP_Roles::flushCache();
        AP_Options::flushCache();
        AP_Analytics::resetRequestState();
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
    }

    public function testLinksScreenRequiresManageOptions(): void
    {
        $src = (string) file_get_contents($this->root . '/ap-admin/analytics-links.php');
        $this->assertStringContainsString("requireCapability('manage_options')", $src);
        $this->assertSame('manage_options', AP_Admin_Analytics_Links::CAPABILITY);

        $menuSrc = (string) file_get_contents($this->root . '/ap-includes/class-ap-admin-menu.php');
        $this->assertStringContainsString(
            "'analytics.php' => 'tools',\n            'analytics-links.php' => 'tools',",
            $menuSrc
        );
        $this->assertSame('tools', AP_Admin_Menu::wpParentMap()['analytics-links.php'] ?? null);

        $nonce = ap_create_nonce(AP_Admin_Analytics_Links::NONCE_SAVE, $this->subscriberId);
        $denied = AP_Admin_Analytics_Links::handlePost([
            'ap_analytics_link_action' => 'save',
            '_ap_nonce' => $nonce,
            'slug' => 'press',
            'destination' => '/offer',
        ], $this->subscriberId, $this->db);

        $this->assertFalse($denied['ok']);
        $this->assertStringContainsString('permission', strtolower($denied['error']));
        $this->assertSame([], AP_Analytics_Links::listLinks($this->db));
    }

    public function testCreateEditDeactivateAndDeleteLink(): void
    {
        $now = strtotime('2026-08-15 15:00:00');
        $this->assertNotFalse($now);

        $created = $this->savePost([
            'slug' => '  Press  ',
            'destination' => '/offer',
            'utm_source' => '  <b>Classifieds</b>  ',
            'utm_medium' => 'Social',
            'utm_campaign' => 'Spring',
            'utm_content' => 'Banner_A',
            'is_active' => '1',
        ]);
        $this->assertTrue($created['ok'], $created['error']);
        $this->assertSame('link_created', $created['message_key']);

        $link = AP_Analytics_Links::getBySlug('press', $this->db);
        $this->assertNotNull($link);
        $this->assertSame('/offer', $link['destination']);
        $this->assertSame('classifieds', $link['utm_source']);
        $this->assertSame('social', $link['utm_medium']);
        $this->assertSame('spring', $link['utm_campaign']);
        $this->assertSame('banner_a', $link['utm_content']);
        $this->assertSame(1, $link['is_active']);

        $this->insertHit('2026-08-15 10:00:00', 'press');
        $this->insertHit('2026-07-01 10:00:00', 'press');
        $this->assertSame(1, AP_Admin_Analytics_Links::hitsInLast30Days('press', $this->db, $now));

        AP_Options::update('home', 'https://example.com', $this->db);
        AP_Options::flushCache();
        if (class_exists('AP_Rewrite', false)) {
            AP_Rewrite::resetCache();
        }

        $html = AP_Admin_Analytics_Links::renderPage($this->db, [], [], '', $this->adminId, $now);
        $this->assertStringContainsString('press', $html);
        $this->assertStringContainsString('https://example.com/go/press', $html);
        $this->assertStringContainsString('/offer', $html);
        $this->assertStringContainsString('classifieds / social / spring / banner_a', $html);
        $this->assertStringContainsString('>Active<', $html);
        $this->assertStringContainsString('Hits (30 days)', $html);
        $this->assertStringContainsString('class="ap-num ap-analytics-link-hits">1<', $html);
        $this->assertStringContainsString('name="_ap_nonce"', $html);
        $this->assertStringContainsString('value="save"', $html);
        $this->assertStringContainsString('value="deactivate"', $html);
        $this->assertStringContainsString('>Deactivate<', $html);
        $this->assertStringContainsString('value="delete"', $html);
        $this->assertStringContainsString('>Delete<', $html);
        $this->assertStringContainsString('>Edit<', $html);
        $this->assertStringContainsString('name="slug"', $html);
        $this->assertStringContainsString('name="destination"', $html);
        $this->assertStringContainsString('name="utm_source"', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringNotContainsString('<script', $html);

        $edited = $this->savePost([
            'slug' => 'press',
            'destination' => 'https://example.com/offer',
            'utm_source' => 'classifieds',
            'utm_medium' => 'social',
            'utm_campaign' => 'summer',
            'utm_content' => 'banner_a',
            'is_active' => '1',
            'ap_link_editing' => '1',
        ]);
        $this->assertTrue($edited['ok'], $edited['error']);
        $this->assertSame('link_updated', $edited['message_key']);
        $updated = AP_Analytics_Links::getBySlug('press', $this->db);
        $this->assertNotNull($updated);
        $this->assertSame('https://example.com/offer', $updated['destination']);
        $this->assertSame('summer', $updated['utm_campaign']);
        $this->assertSame('classifieds', $updated['utm_source']);
        $this->assertSame(1, $updated['is_active']);

        $editHtml = AP_Admin_Analytics_Links::renderPage(
            $this->db,
            ['edit' => 'press'],
            [],
            '',
            $this->adminId,
            $now
        );
        $this->assertStringContainsString('Edit short link', $editHtml);
        $this->assertStringContainsString('value="press"', $editHtml);
        $this->assertStringContainsString('readonly', $editHtml);
        $this->assertStringContainsString('https://example.com/offer', $editHtml);

        $deactivated = AP_Admin_Analytics_Links::handlePost([
            'ap_analytics_link_action' => 'deactivate',
            '_ap_nonce' => $this->nonce(AP_Admin_Analytics_Links::NONCE_DEACTIVATE . ':press'),
            'slug' => 'press',
        ], $this->adminId, $this->db);
        $this->assertTrue($deactivated['ok'], $deactivated['error']);
        $this->assertSame('link_deactivated', $deactivated['message_key']);
        $inactive = AP_Analytics_Links::getBySlug('press', $this->db);
        $this->assertNotNull($inactive);
        $this->assertSame(0, $inactive['is_active']);
        $this->assertSame('https://example.com/offer', $inactive['destination']);

        $inactiveHtml = AP_Admin_Analytics_Links::renderPage($this->db, [], [], '', $this->adminId, $now);
        $this->assertStringContainsString('>Inactive<', $inactiveHtml);
        $this->assertStringContainsString('value="activate"', $inactiveHtml);
        $this->assertStringContainsString('>Activate<', $inactiveHtml);

        $activated = AP_Admin_Analytics_Links::handlePost([
            'ap_analytics_link_action' => 'activate',
            '_ap_nonce' => $this->nonce(AP_Admin_Analytics_Links::NONCE_ACTIVATE . ':press'),
            'slug' => 'press',
        ], $this->adminId, $this->db);
        $this->assertTrue($activated['ok'], $activated['error']);
        $this->assertSame(1, AP_Analytics_Links::getBySlug('press', $this->db)['is_active'] ?? 0);

        $deactivatedAgain = AP_Admin_Analytics_Links::handlePost([
            'ap_analytics_link_action' => 'deactivate',
            '_ap_nonce' => $this->nonce(AP_Admin_Analytics_Links::NONCE_DEACTIVATE . ':press'),
            'slug' => 'press',
        ], $this->adminId, $this->db);
        $this->assertTrue($deactivatedAgain['ok'], $deactivatedAgain['error']);

        $deleted = AP_Admin_Analytics_Links::handlePost([
            'ap_analytics_link_action' => 'delete',
            '_ap_nonce' => $this->nonce(AP_Admin_Analytics_Links::NONCE_DELETE . ':press'),
            'slug' => 'press',
        ], $this->adminId, $this->db);
        $this->assertTrue($deleted['ok'], $deleted['error']);
        $this->assertSame('link_deleted', $deleted['message_key']);
        $this->assertNull(AP_Analytics_Links::getBySlug('press', $this->db));

        $empty = AP_Admin_Analytics_Links::renderPage($this->db, [], [], '', $this->adminId, $now);
        $this->assertStringContainsString('No short links yet.', $empty);
        $this->assertStringContainsString('Create short link', $empty);
        $this->assertStringNotContainsString('https://example.com/go/press', $empty);
    }

    public function testLinkFormsRejectBadNonce(): void
    {
        $saved = $this->savePost([
            'slug' => 'press',
            'destination' => '/offer',
            'utm_source' => 'classifieds',
            'utm_medium' => 'social',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner_a',
            'is_active' => '1',
        ]);
        $this->assertTrue($saved['ok'], $saved['error']);

        $bad = 'not-a-valid-nonce';
        $cases = [
            [
                'ap_analytics_link_action' => 'save',
                '_ap_nonce' => $bad,
                'slug' => 'other',
                'destination' => '/news',
                'is_active' => '1',
            ],
            [
                'ap_analytics_link_action' => 'save',
                '_ap_nonce' => $bad,
                'slug' => 'press',
                'destination' => 'https://example.com/changed',
                'utm_source' => 'classifieds',
                'is_active' => '1',
                'ap_link_editing' => '1',
            ],
            [
                'ap_analytics_link_action' => 'deactivate',
                '_ap_nonce' => $bad,
                'slug' => 'press',
            ],
            [
                'ap_analytics_link_action' => 'activate',
                '_ap_nonce' => $bad,
                'slug' => 'press',
            ],
            [
                'ap_analytics_link_action' => 'delete',
                '_ap_nonce' => $bad,
                'slug' => 'press',
            ],
        ];

        foreach ($cases as $post) {
            $result = AP_Admin_Analytics_Links::handlePost($post, $this->adminId, $this->db);
            $this->assertFalse($result['ok']);
            $this->assertStringContainsString('Security check failed', $result['error']);
            $html = AP_Admin_Analytics_Links::renderPage(
                $this->db,
                [],
                $result['form'],
                $result['error'],
                $this->adminId
            );
            $this->assertStringContainsString('Security check failed', $html);
        }

        $link = AP_Analytics_Links::getBySlug('press', $this->db);
        $this->assertNotNull($link);
        $this->assertSame('/offer', $link['destination']);
        $this->assertSame('classifieds', $link['utm_source']);
        $this->assertSame(1, $link['is_active']);
        $this->assertNull(AP_Analytics_Links::getBySlug('other', $this->db));
        $this->assertCount(1, AP_Analytics_Links::listLinks($this->db));

        $wrongAction = AP_Admin_Analytics_Links::handlePost([
            'ap_analytics_link_action' => 'delete',
            '_ap_nonce' => $this->nonce(AP_Admin_Analytics_Links::NONCE_SAVE),
            'slug' => 'press',
        ], $this->adminId, $this->db);
        $this->assertFalse($wrongAction['ok']);
        $this->assertNotNull(AP_Analytics_Links::getBySlug('press', $this->db));
    }

    public function testInvalidSlugOrDestinationIsRejected(): void
    {
        $badSlug = $this->savePost([
            'slug' => 'Bad Slug',
            'destination' => '/offer',
        ]);
        $this->assertFalse($badSlug['ok']);
        $this->assertNotSame('', $badSlug['error']);
        $slugHtml = AP_Admin_Analytics_Links::renderPage(
            $this->db,
            [],
            $badSlug['form'],
            $badSlug['error'],
            $this->adminId
        );
        $this->assertStringContainsString($badSlug['error'], $slugHtml);
        $this->assertStringContainsString('ap-analytics-link-error', $slugHtml);
        $this->assertStringContainsString('role="alert"', $slugHtml);
        $this->assertSame([], AP_Analytics_Links::listLinks($this->db));

        foreach (['javascript:alert(1)', '//news.example/x', 'offer'] as $destination) {
            $rejected = $this->savePost([
                'slug' => 'classifieds',
                'destination' => $destination,
            ]);
            $this->assertFalse($rejected['ok'], 'Expected reject for ' . $destination);
            $this->assertStringContainsString('Destination', $rejected['error']);
            $html = AP_Admin_Analytics_Links::renderPage(
                $this->db,
                [],
                $rejected['form'],
                $rejected['error'],
                $this->adminId
            );
            $this->assertStringContainsString($rejected['error'], $html);
            $this->assertStringContainsString('role="alert"', $html);
        }

        $this->assertNull(AP_Analytics_Links::getBySlug('classifieds', $this->db));
        $this->assertSame([], AP_Analytics_Links::listLinks($this->db));
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array{ok: bool, error: string, message_key: string, form: array<string, string>}
     */
    private function savePost(array $fields): array
    {
        $post = array_merge([
            'ap_analytics_link_action' => 'save',
            '_ap_nonce' => $this->nonce(AP_Admin_Analytics_Links::NONCE_SAVE),
            'slug' => '',
            'destination' => '',
            'utm_source' => '',
            'utm_medium' => '',
            'utm_campaign' => '',
            'utm_content' => '',
            'is_active' => '1',
        ], $fields);

        return AP_Admin_Analytics_Links::handlePost($post, $this->adminId, $this->db);
    }

    private function nonce(string $action): string
    {
        return ap_create_nonce($action, $this->adminId);
    }

    private function insertHit(string $hitTime, string $slug): void
    {
        $result = $this->db->insert('analytics_hits', [
            'hit_time' => $hitTime,
            'path' => '/offer',
            'object_id' => 0,
            'status_code' => 302,
            'referrer' => '',
            'ua_class' => 'browser',
            'is_admin' => 0,
            'go_slug' => $slug,
        ]);
        $this->assertNotFalse($result);
    }
}
