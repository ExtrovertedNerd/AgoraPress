<?php

/**
 * Refresh catalog POST: capability, then nonce, then a TTL-bypassing fetch that honors backoff.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Admin_Ext_Action;
use AP_Admin_Ext_Browse;
use AP_Ext_Browse;
use AP_Ext_Catalog_Store;
use AP_Ext_Http;
use AP_Nonce;
use AP_Options;
use AP_Roles;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class AdminExtRefreshTest extends TestCase
{
    use ExtFixtures;

    private const T0 = 1800000000;

    private int $adminId = 0;

    private int $editorId = 0;

    /** @var array{pub: string, sign: callable(string, string): string} */
    private array $signer;

    protected function setUp(): void
    {
        $this->bootAdmin();
        require_once $this->root . '/ap-includes/class-ap-ext-catalog-store.php';
        require_once $this->root . '/ap-includes/class-ap-ext-browse.php';
        require_once $this->root . '/ap-admin/includes/class-ap-admin-ext-browse.php';
        require_once $this->root . '/ap-admin/includes/class-ap-admin-ext-action.php';
        $this->adminId = $this->createUser('boss', 'administrator');
        $this->editorId = $this->createUser('ed', 'editor');
        $this->signer = $this->newSigner();
    }

    protected function tearDown(): void
    {
        $this->shutdownAdmin();
    }

    /**
     * @return array<string, mixed>
     */
    private function post(int $userId, string $type = 'plugin', ?string $nonceAction = null): array
    {
        return [
            'ap_ext_action' => 'refresh',
            'ext_type' => $type,
            '_ap_nonce' => AP_Nonce::create($nonceAction ?? 'ext-refresh-catalog', $userId),
        ];
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private function act(array $post, int $userId, callable $transport, int $now, array $opts = []): array
    {
        $opts['now'] ??= $now;
        $opts['pub_key'] ??= $this->signer['pub'];
        $opts['only_type'] ??= 'plugin';

        return AP_Admin_Ext_Action::handleRefresh(
            'POST',
            $post,
            $userId,
            $this->db,
            $transport,
            $opts
        );
    }

    private function up(): callable
    {
        $cat = $this->signedCatalog($this->signer, '2026-12-01T10:00:00Z', [
            $this->throwawayEntry('plugin', 'ap-buttons', '0.1.0', 'ap-buttons-0.1.0.zip'),
        ]);

        return $this->serveBytes([
            AP_Ext_Http::CATALOG_URL => $cat['json'],
            AP_Ext_Http::CATALOG_SIG_URL => $cat['sig'],
        ]);
    }

    private function down(): callable
    {
        return function (string $url, array $opts): array {
            $this->httpCalls++;

            return ['status' => 0, 'body' => '', 'error' => 'timed out'];
        };
    }

    public function testAdministratorRefreshRedirectsWithAMessage(): void
    {
        $post = $this->post($this->adminId);
        $ignored = AP_Admin_Ext_Action::handle(
            'POST',
            $post,
            $this->adminId,
            $this->db,
            ['ok' => true, 'plugins' => [], 'themes' => []],
            $this->up(),
            ['only_type' => 'plugin']
        );
        $this->assertFalse($ignored['handled']);
        $this->assertSame('ignored', $ignored['status']);
        $this->assertSame(0, $this->httpCalls, 'handle() does not refresh');

        $r = $this->act($post, $this->adminId, $this->up(), self::T0);
        $this->assertTrue($r['handled']);
        $this->assertSame('refreshed', $r['status']);
        $this->assertSame('', $r['notice']);
        $this->assertSame('success', $r['notice_type']);
        $this->assertSame(['message' => 'ext_catalog_refreshed'], $r['redirect_query']);
        $this->assertSame('The catalog was refreshed.', AP_Admin_Ext_Action::successNotice($r['redirect_query']));
        $this->assertSame(
            'The catalog was refreshed.',
            AP_Admin_Ext_Action::successNotice(['message' => 'ext_catalog_refreshed'])
        );
        $this->assertSame(2, $this->httpCalls, 'catalog and signature');
        $this->assertTrue($r['load']['ok']);
        $this->assertSame(self::T0, $r['load']['fetched_at']);
        $this->assertSame(
            'Installed Buttons 0.1.0. Activate it on the Installed Plugins screen.',
            AP_Admin_Ext_Action::successNotice([
                'message' => 'ext_installed',
                'ext_type' => 'plugin',
                'ext_name' => 'Buttons',
                'ext_version' => '0.1.0',
            ])
        );
    }

    public function testCapabilityIsCheckedBeforeTheNonce(): void
    {
        $missing = $this->post($this->editorId);
        unset($missing['_ap_nonce']);
        $noNonce = $this->act($missing, $this->editorId, $this->up(), self::T0);
        $this->assertSame('forbidden', $noNonce['status']);
        $this->assertSame(AP_Admin_Ext_Action::NOTICE_FORBIDDEN, $noNonce['notice']);
        $this->assertSame('error', $noNonce['notice_type']);
        $this->assertNull($noNonce['redirect_query']);
        $this->assertNull($noNonce['load']);

        $ownNonce = $this->act($this->post($this->editorId), $this->editorId, $this->up(), self::T0);
        $this->assertSame('forbidden', $ownNonce['status']);
        $this->assertSame(0, $this->httpCalls);

        $this->assertTrue(AP_Roles::addRole('theme_installer', 'Theme installer', [
            'read' => true,
            'install_themes' => true,
        ], $this->db));
        AP_Roles::flushCache();
        $themer = $this->createUser('themer', 'theme_installer');
        $plugins = $this->act(
            $this->post($themer, 'plugin'),
            $themer,
            $this->up(),
            self::T0,
            ['only_type' => 'plugin']
        );
        $this->assertSame('forbidden', $plugins['status']);
        $this->assertSame(0, $this->httpCalls);

        $themes = $this->act(
            $this->post($themer, 'theme'),
            $themer,
            $this->up(),
            self::T0,
            ['only_type' => 'theme']
        );
        $this->assertSame('refreshed', $themes['status']);
        $this->assertSame(['message' => 'ext_catalog_refreshed'], $themes['redirect_query']);
        $this->assertSame(2, $this->httpCalls);
    }

    public function testNonceIsRequiredAndBoundToTheUser(): void
    {
        $missing = $this->post($this->adminId);
        unset($missing['_ap_nonce']);
        $this->assertSame('bad_nonce', $this->act($missing, $this->adminId, $this->up(), self::T0)['status']);

        $otherUser = $this->act($this->post($this->editorId), $this->adminId, $this->up(), self::T0);
        $this->assertSame('bad_nonce', $otherUser['status']);
        $this->assertSame(AP_Admin_Ext_Action::NOTICE_BAD_NONCE, $otherUser['notice']);

        $upload = $this->act(
            $this->post($this->adminId, 'plugin', 'plugin-upload'),
            $this->adminId,
            $this->up(),
            self::T0
        );
        $this->assertSame('bad_nonce', $upload['status']);
        $this->assertSame(0, $this->httpCalls);

        $get = AP_Admin_Ext_Action::handleRefresh(
            'GET',
            $this->post($this->adminId),
            $this->adminId,
            $this->db,
            $this->up(),
            ['only_type' => 'plugin', 'now' => self::T0, 'pub_key' => $this->signer['pub']]
        );
        $this->assertFalse($get['handled']);
        $this->assertSame('ignored', $get['status']);
        $this->assertSame(0, $this->httpCalls);
    }

    public function testBackoffNoticeMakesNoHttpCall(): void
    {
        $seed = $this->act($this->post($this->adminId), $this->adminId, $this->up(), self::T0);
        $this->assertSame('refreshed', $seed['status']);

        $failedAt = self::T0 + 10;
        $failed = $this->act($this->post($this->adminId), $this->adminId, $this->down(), $failedAt);
        $this->assertSame('stale', $failed['status']);
        $this->assertSame('', $failed['notice']);
        $this->assertNull($failed['redirect_query']);
        $banner = AP_Admin_Ext_Browse::statusNotice($failed['load']);
        $this->assertStringContainsString('Showing the last saved catalog.', $banner);
        $this->assertStringNotContainsString('network', $failed['notice']);

        AP_Options::flushCache();
        $cacheBefore = AP_Options::get(AP_Ext_Catalog_Store::OPTION, false, $this->db);
        $attemptBefore = AP_Options::get(AP_Ext_Catalog_Store::ATTEMPT_OPTION, false, $this->db);
        $this->assertIsArray($attemptBefore);

        $inside = $failedAt + AP_Ext_Catalog_Store::BACKOFF_SECONDS - 1;
        $this->httpCalls = 0;
        $again = $this->act($this->post($this->adminId), $this->adminId, $this->up(), $inside);
        $this->assertSame(0, $this->httpCalls, 'no network inside the backoff window');
        $this->assertTrue($again['handled']);
        $this->assertSame('backoff', $again['status']);
        $this->assertSame('warning', $again['notice_type']);
        $this->assertNull($again['redirect_query']);
        $this->assertSame(
            'The catalog was checked recently after a failed refresh. Try again in a few minutes.',
            $again['notice']
        );
        $this->assertStringNotContainsString('backoff', $again['notice']);
        $this->assertSame('backoff', $again['load']['error']);

        AP_Options::flushCache();
        $this->assertSame($cacheBefore, AP_Options::get(AP_Ext_Catalog_Store::OPTION, false, $this->db));
        $this->assertSame(
            $attemptBefore,
            AP_Options::get(AP_Ext_Catalog_Store::ATTEMPT_OPTION, false, $this->db)
        );
    }

    public function testRefreshFailureWithoutASavedCatalogUsesAFixedNotice(): void
    {
        AP_Options::update(
            AP_Ext_Catalog_Store::ATTEMPT_OPTION,
            ['at' => self::T0, 'error' => 'network'],
            $this->db,
            'no'
        );
        AP_Options::flushCache();
        $this->httpCalls = 0;
        $blocked = $this->act($this->post($this->adminId), $this->adminId, $this->up(), self::T0 + 30);
        $this->assertSame(0, $this->httpCalls);
        $this->assertSame('backoff', $blocked['status']);
        $this->assertFalse($blocked['load']['ok']);
        $this->assertSame(
            'The catalog was checked recently after a failed refresh. Try again in a few minutes.',
            $blocked['notice']
        );

        $this->httpCalls = 0;
        $failed = $this->act($this->post($this->adminId), $this->adminId, $this->down(), self::T0 + 5000);
        $this->assertGreaterThan(0, $this->httpCalls);
        $this->assertSame('failed', $failed['status']);
        $this->assertSame('error', $failed['notice_type']);
        $this->assertNull($failed['redirect_query']);
        $this->assertSame('The catalog could not be refreshed.', $failed['notice']);
        $this->assertStringNotContainsString('network', $failed['notice']);
        $this->assertStringNotContainsString('http_', $failed['notice']);
        $reason = AP_Admin_Ext_Browse::statusNotice($failed['load']);
        $this->assertStringContainsString('The extension catalog could not be loaded.', $reason);
        $this->assertStringContainsString('The catalog server could not be reached.', $reason);
    }

    public function testAMismatchedScreenTypeIsRefusedBeforeAnyFetch(): void
    {
        $r = $this->act(
            $this->post($this->adminId, 'plugin'),
            $this->adminId,
            $this->up(),
            self::T0,
            ['only_type' => 'theme']
        );
        $this->assertSame('bad_request', $r['status']);
        $this->assertSame(AP_Admin_Ext_Action::NOTICE_BAD_REQUEST, $r['notice']);
        $this->assertSame(0, $this->httpCalls);
        $this->assertNull($r['load']);
    }

    public function testToolbarPostsRefreshCatalog(): void
    {
        $rows = AP_Ext_Browse::rows([
            [
                'slug' => 'ap-buttons',
                'name' => 'Buttons',
                'version' => '0.1.0',
                'description' => 'Icon buttons',
                'requires' => '0.4.0-beta',
                'license' => 'GPL-2.0-or-later',
                'type' => 'plugin',
                'tags' => [],
            ],
        ], [], '0.4.0-beta');
        $html = AP_Admin_Ext_Browse::render('plugin', $rows, $this->adminId, $this->db);
        $this->assertSame(1, substr_count($html, '>Refresh catalog</button>'));
        $this->assertSame(1, substr_count($html, 'name="ap_ext_action" value="refresh"'));
        $this->assertStringContainsString('class="ap-ext-refresh"', $html);
        $this->assertStringContainsString('method="post"', $html);
        $this->assertStringContainsString('plugin-install.php', $html);
        $this->assertStringContainsString('name="ext_type" value="plugin"', $html);
        $filter = strpos($html, 'class="ap-ext-filter"');
        $refresh = strpos($html, 'value="refresh"');
        $filterEnd = strpos($html, '</form>', (int) $filter);
        $this->assertNotFalse($filter);
        $this->assertNotFalse($refresh);
        $this->assertNotFalse($filterEnd);
        $this->assertTrue($filterEnd < $refresh, 'the refresh form is not nested in the search form');
        $this->assertNonce($html, 'ext-refresh-catalog', $this->adminId);

        $themes = AP_Admin_Ext_Browse::render('theme', [
            [
                'slug' => 'cedar',
                'name' => 'Cedar',
                'version' => '1.0.0',
                'state' => 'available',
                'description' => '',
                'license' => '',
                'requires' => '',
                'installed_version' => '',
            ],
        ], $this->adminId, $this->db);
        $this->assertStringContainsString('>Refresh catalog</button>', $themes);
        $this->assertStringContainsString('theme-install.php', $themes);
        $this->assertStringContainsString('name="ext_type" value="theme"', $themes);
        $this->assertNonce($themes, 'ext-refresh-catalog', $this->adminId);

        $empty = AP_Admin_Ext_Browse::render('plugin', [], $this->adminId, $this->db);
        $this->assertStringNotContainsString('Refresh catalog', $empty);
        $this->assertStringNotContainsString('<form', $empty);

        $hidden = AP_Admin_Ext_Browse::render('plugin', $rows, $this->editorId, $this->db);
        $this->assertSame('', $hidden);
    }

    public function testScreensRunRefreshBeforeTheCatalogLoad(): void
    {
        $pages = [
            'plugin-install.php' => 'plugin',
            'theme-install.php' => 'theme',
        ];
        foreach ($pages as $file => $type) {
            $src = (string) file_get_contents($this->root . '/ap-admin/' . $file);
            $refresh = strpos($src, 'AP_Admin_Ext_Action::handleRefresh(');
            $load = strpos($src, 'AP_Ext_Catalog_Store::load(');
            $handle = strpos($src, 'AP_Admin_Ext_Action::handle(');
            $this->assertNotFalse($refresh, $file);
            $this->assertNotFalse($load, $file);
            $this->assertNotFalse($handle, $file);
            $this->assertTrue($refresh < $load && $load < $handle, $file);
            $this->assertStringContainsString("['only_type' => '" . $type . "']", $src);
            $this->assertStringContainsString("\$extRefresh['status'] === 'stale'", $src);
        }
    }

    private function assertNonce(string $html, string $action, int $userId): void
    {
        $this->assertGreaterThanOrEqual(1, preg_match_all('/name="_ap_nonce" value="([^"]+)"/', $html, $m));
        $valid = array_reduce(
            $m[1],
            static fn (bool $carry, string $n): bool => $carry || ap_check_nonce($n, $action, $userId),
            false
        );
        $this->assertTrue($valid, $action);
    }
}
