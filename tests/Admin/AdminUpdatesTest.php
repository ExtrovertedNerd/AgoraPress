<?php

/**
 * Unified Updates page and conditional sidebar badge regression tests.
 *
 * Covers:
 * - Sidebar Updates link/badge hidden when 0 updates are available, shown with
 *   accurate total count when >= 1 update is available (core, theme, plugin, combined).
 * - Unified Updates page rendering all three categories and clean empty state.
 * - Capability and CSRF nonce enforcement on single update and Update All POST actions.
 * - Update All orchestration (success order + partial-failure reporting).
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Admin;

use AP_Admin;
use AP_Admin_Updates;
use AP_Ext_Catalog_Store;
use AP_Options;
use AP_Session;
use AP_Transient;
use AP_Version_Check;
use AgoraPress\Tests\ExtCatalog\ExtFixtures;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/ExtCatalog/ExtFixtures.php';

final class AdminUpdatesTest extends TestCase
{
    use ExtFixtures;

    protected function setUp(): void
    {
        $this->bootAdmin();
        foreach (
            [
                'ap-includes/class-ap-transient.php',
                'ap-includes/class-ap-version-check.php',
                'ap-includes/class-ap-ext-catalog-store.php',
                'ap-includes/class-ap-ext-browse.php',
                'ap-includes/class-ap-ext-download.php',
                'ap-includes/class-ap-ext-installer.php',
                'ap-admin/includes/class-ap-admin-updates.php',
            ] as $rel
        ) {
            require_once $this->root . '/' . $rel;
        }
        $GLOBALS['apdb'] = $this->db;
        AP_Admin_Updates::setInstalledProvider(null);
        AP_Admin_Updates::setCatalogPubKeyOverride(null);
        AP_Session::enableTestMode();
        AP_Session::resetCurrentUser();
    }

    protected function tearDown(): void
    {
        AP_Admin_Updates::setInstalledProvider(null);
        AP_Admin_Updates::setCatalogPubKeyOverride(null);
        AP_Session::resetCurrentUser();
        AP_Session::disableTestMode();
        $this->shutdownAdmin();
    }

    private function seedCachedCoreUpdate(string $remoteVersion = '99.0.0'): void
    {
        AP_Transient::set(AP_Version_Check::TRANSIENT_KEY, [
            'ok' => true,
            'version' => $remoteVersion,
            'download_url' => 'https://example.test/agorapress-' . $remoteVersion . '.zip',
            'changelog_url' => 'https://example.test/changelog',
            'sha256' => str_repeat('a', 64),
            'checked_at' => time(),
        ], 3600, $this->db);
    }

    private function seedCachedCatalog(): void
    {
        AP_Admin_Updates::setCatalogPubKeyOverride($this->testPub());
        AP_Options::update(AP_Ext_Catalog_Store::OPTION, [
            'fetched_at' => time(),
            'body' => $this->fixtureText('catalog-test-ok.json'),
            'minisig' => $this->fixtureText('catalog-test-ok.json.minisig'),
        ], $this->db, 'no');
    }

    /**
     * @return array<string, mixed>
     */
    private function sampleCatalog(): array
    {
        return [
            'ok' => true,
            'too_old' => false,
            'fetched_at' => 1766500000,
            'plugins' => [
                [
                    'slug' => 'sample-plugin',
                    'name' => 'Sample <Plugin>',
                    'version' => '2.0.0',
                    'description' => 'Plugin desc',
                    'requires' => '0.4.0-beta',
                    'license' => 'GPL-2.0-or-later',
                    'type' => 'plugin',
                ],
            ],
            'themes' => [
                [
                    'slug' => 'sample-theme',
                    'name' => 'Sample "Theme"',
                    'version' => '1.5.0',
                    'description' => 'Theme desc',
                    'requires' => '0.4.0-beta',
                    'license' => 'GPL-2.0-or-later',
                    'type' => 'theme',
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function sampleCollectOpts(): array
    {
        return [
            'core_info' => [
                'ok' => true,
                'version' => '9.9.9',
                'download_url' => 'https://example.test/core.zip',
                'changelog_url' => 'https://example.test/changelog',
                'checked_at' => 1766500100,
            ],
            'current_core_version' => '0.4.4-beta',
            'catalog' => $this->sampleCatalog(),
            'installed_plugins' => [
                ['slug' => 'sample-plugin', 'name' => 'Sample Plugin', 'version' => '1.0.0', 'active' => true],
            ],
            'installed_themes' => [
                ['slug' => 'sample-theme', 'name' => 'Sample Theme', 'version' => '1.0.0', 'active' => false],
            ],
        ];
    }

    public function testSidebarUpdatesItemHiddenWhenZeroAndShownWithAccurateBadgeCounts(): void
    {
        $this->createUser('upd_admin', 'administrator');
        AP_Session::login('upd_admin', 'password123', false, $this->db);

        // 0 updates: sidebar link and badge must be completely hidden.
        AP_Admin_Updates::setInstalledProvider(static fn (string $type): array => []);
        $itemsZero = array_column(AP_Admin::menuItems('dashboard', $this->db), null, 'id');
        $this->assertArrayNotHasKey('updates', $itemsZero, 'Updates sidebar item must be hidden when 0 updates');

        // Core only (1 update).
        $this->seedCachedCoreUpdate('99.0.0');
        $itemsCore = array_column(AP_Admin::menuItems('updates', $this->db), null, 'id');
        $this->assertArrayHasKey('updates', $itemsCore);
        $this->assertSame(1, $itemsCore['updates']['badge']);
        $this->assertTrue($itemsCore['updates']['active']);
        $this->assertStringContainsString('updates.php', $itemsCore['updates']['url']);

        // Theme only (1 update).
        AP_Transient::delete(AP_Version_Check::TRANSIENT_KEY, $this->db);
        $this->seedCachedCatalog();
        AP_Admin_Updates::setInstalledProvider(static fn (string $type): array => $type === 'theme'
            ? [['slug' => 'test-theme', 'name' => 'Test Theme', 'version' => '0.5.0', 'active' => false]]
            : []);
        $itemsTheme = array_column(AP_Admin::menuItems('dashboard', $this->db), null, 'id');
        $this->assertArrayHasKey('updates', $itemsTheme);
        $this->assertSame(1, $itemsTheme['updates']['badge']);

        // Plugin only (1 update).
        AP_Admin_Updates::setInstalledProvider(static fn (string $type): array => $type === 'plugin'
            ? [['slug' => 'ap-buttons', 'name' => 'Buttons', 'version' => '0.0.1', 'active' => true]]
            : []);
        $itemsPlugin = array_column(AP_Admin::menuItems('dashboard', $this->db), null, 'id');
        $this->assertArrayHasKey('updates', $itemsPlugin);
        $this->assertSame(1, $itemsPlugin['updates']['badge']);

        // Combined: core + theme + plugin = 3 updates.
        $this->seedCachedCoreUpdate('99.0.0');
        AP_Admin_Updates::setInstalledProvider(static fn (string $type): array => $type === 'theme'
            ? [['slug' => 'test-theme', 'name' => 'Test Theme', 'version' => '0.5.0', 'active' => false]]
            : [['slug' => 'ap-buttons', 'name' => 'Buttons', 'version' => '0.0.1', 'active' => true]]);
        $itemsAll = array_column(AP_Admin::menuItems('dashboard', $this->db), null, 'id');
        $this->assertArrayHasKey('updates', $itemsAll);
        $this->assertSame(3, $itemsAll['updates']['badge']);

        // Subscriber without update capabilities must not see the Updates item.
        $this->createUser('upd_sub', 'subscriber');
        AP_Session::logout($this->db);
        AP_Session::login('upd_sub', 'password123', false, $this->db);
        $itemsSub = array_column(AP_Admin::menuItems('dashboard', $this->db), null, 'id');
        $this->assertArrayNotHasKey('updates', $itemsSub);
    }

    public function testRenderEmptyStateAndAllThreeCategories(): void
    {
        $adminId = $this->createUser('upd_render', 'administrator');

        // Empty state.
        $emptyData = AP_Admin_Updates::collect($this->db, [
            'user_id' => $adminId,
            'core_info' => ['ok' => true, 'version' => '0.4.4-beta', 'download_url' => '', 'changelog_url' => '', 'checked_at' => 1766500000],
            'current_core_version' => '0.4.4-beta',
            'catalog' => ['ok' => true, 'too_old' => false, 'fetched_at' => 1766500000, 'plugins' => [], 'themes' => []],
            'installed_plugins' => [],
            'installed_themes' => [],
        ]);
        $emptyHtml = AP_Admin_Updates::render($emptyData, $adminId, $this->db);
        $this->assertStringContainsString('Everything is up to date', $emptyHtml);
        $this->assertStringContainsString('Check Again', $emptyHtml);
        $this->assertStringNotContainsString('value="update_all"', $emptyHtml);

        // Combined state (core + theme + plugin).
        $data = AP_Admin_Updates::collect($this->db, array_merge($this->sampleCollectOpts(), ['user_id' => $adminId]));
        $this->assertSame(3, $data['counts']['total']);
        $html = AP_Admin_Updates::render($data, $adminId, $this->db);

        $this->assertStringContainsString('3 updates are available.', $html);
        $this->assertStringContainsString('Update All (3)', $html);
        $this->assertStringContainsString('AgoraPress Core', $html);
        $this->assertStringContainsString('0.4.4-beta', $html);
        $this->assertStringContainsString('9.9.9', $html);
        $this->assertStringContainsString('Themes', $html);
        $this->assertStringContainsString('Sample &quot;Theme&quot;', $html);
        $this->assertStringContainsString('1.5.0', $html);
        $this->assertStringContainsString('Plugins', $html);
        $this->assertStringContainsString('Sample &lt;Plugin&gt;', $html);
        $this->assertStringContainsString('2.0.0', $html);
        $this->assertStringContainsString('value="update_core"', $html);
        $this->assertStringContainsString('value="update_theme"', $html);
        $this->assertStringContainsString('value="update_plugin"', $html);
        $this->assertStringContainsString('value="update_all"', $html);
        $this->assertStringNotContainsString('<Plugin>', $html);
    }

    public function testCapabilityAndCsrfNonceEnforcement(): void
    {
        $adminId = $this->createUser('upd_sec_admin', 'administrator');
        $editorId = $this->createUser('upd_sec_editor', 'editor');

        // GET is ignored.
        $getRes = AP_Admin_Updates::handlePost('GET', ['ap_updates_action' => 'update_all'], $adminId, $this->db);
        $this->assertFalse($getRes['handled']);

        // Unauthorized user rejected on every action.
        foreach (
            [
                ['ap_updates_action' => 'check'],
                ['ap_updates_action' => 'update_core'],
                ['ap_updates_action' => 'update_theme', 'ext_slug' => 'sample-theme'],
                ['ap_updates_action' => 'update_plugin', 'ext_slug' => 'sample-plugin'],
                ['ap_updates_action' => 'update_all'],
            ] as $payload
        ) {
            $res = AP_Admin_Updates::handlePost('POST', $payload, $editorId, $this->db);
            $this->assertTrue($res['handled']);
            $this->assertSame('forbidden', $res['status'], 'Editor must be forbidden for ' . $payload['ap_updates_action']);
        }

        // Bad/missing nonce rejected for administrator on every action.
        foreach (
            [
                ['ap_updates_action' => 'check', '_ap_nonce' => 'bad'],
                ['ap_updates_action' => 'update_core', '_ap_nonce' => 'bad'],
                ['ap_updates_action' => 'update_theme', 'ext_slug' => 'sample-theme', '_ap_nonce' => 'bad'],
                ['ap_updates_action' => 'update_plugin', 'ext_slug' => 'sample-plugin', '_ap_nonce' => 'bad'],
                ['ap_updates_action' => 'update_all', '_ap_nonce' => 'bad'],
            ] as $payload
        ) {
            $res = AP_Admin_Updates::handlePost('POST', $payload, $adminId, $this->db);
            $this->assertTrue($res['handled']);
            $this->assertSame('bad_nonce', $res['status'], 'Bad nonce rejected for ' . $payload['ap_updates_action']);
        }

        // Protected theme slug rejected.
        $protectedRes = AP_Admin_Updates::handlePost('POST', [
            'ap_updates_action' => 'update_theme',
            'ext_slug' => 'agora',
            '_ap_nonce' => ap_create_nonce(AP_Admin_Updates::itemNonceAction('theme', 'agora'), $adminId),
        ], $adminId, $this->db);
        $this->assertSame('bad_request', $protectedRes['status']);

        // Valid individual updates succeed.
        $coreRes = AP_Admin_Updates::handlePost('POST', [
            'ap_updates_action' => 'update_core',
            '_ap_nonce' => ap_create_nonce(AP_Admin_Updates::NONCE_UPDATE_CORE, $adminId),
        ], $adminId, $this->db, [
            'core_update_runner' => static fn (): array => ['ok' => true, 'to_version' => '9.9.9'],
        ]);
        $this->assertSame('updated', $coreRes['status']);
        $this->assertSame('success', $coreRes['notices'][0]['type']);

        $themeRes = AP_Admin_Updates::handlePost('POST', [
            'ap_updates_action' => 'update_theme',
            'ext_slug' => 'sample-theme',
            '_ap_nonce' => ap_create_nonce(AP_Admin_Updates::itemNonceAction('theme', 'sample-theme'), $adminId),
        ], $adminId, $this->db, [
            'catalog' => $this->sampleCatalog(),
            'ext_update_runner' => static fn (string $type, string $slug): array => ['ok' => true, 'version' => '1.5.0'],
        ]);
        $this->assertSame('updated', $themeRes['status']);
    }

    public function testUpdateAllOrchestratesInSafeOrderAndReportsPartialFailures(): void
    {
        $adminId = $this->createUser('upd_all_admin', 'administrator');
        $nonce = ap_create_nonce(AP_Admin_Updates::NONCE_UPDATE_ALL, $adminId);

        // Full success: plugins -> themes -> core.
        $order = [];
        $allOk = AP_Admin_Updates::handlePost('POST', [
            'ap_updates_action' => 'update_all',
            '_ap_nonce' => $nonce,
        ], $adminId, $this->db, array_merge($this->sampleCollectOpts(), [
            'ext_update_runner' => static function (string $type, string $slug) use (&$order): array {
                $order[] = $type . ':' . $slug;

                return ['ok' => true, 'version' => $type === 'plugin' ? '2.0.0' : '1.5.0'];
            },
            'core_update_runner' => static function () use (&$order): array {
                $order[] = 'core';

                return ['ok' => true, 'to_version' => '9.9.9'];
            },
        ]));

        $this->assertSame('updated_all', $allOk['status']);
        $this->assertSame(['plugin:sample-plugin', 'theme:sample-theme', 'core'], $order);
        $this->assertCount(3, $allOk['results']['succeeded']);
        $this->assertSame([], $allOk['results']['failed']);
        $this->assertSame('success', $allOk['notices'][0]['type']);

        // Partial failure: plugin fails, theme and core still run and succeed.
        $partialOrder = [];
        $partial = AP_Admin_Updates::handlePost('POST', [
            'ap_updates_action' => 'update_all',
            '_ap_nonce' => $nonce,
        ], $adminId, $this->db, array_merge($this->sampleCollectOpts(), [
            'ext_update_runner' => static function (string $type, string $slug) use (&$partialOrder): array {
                $partialOrder[] = $type . ':' . $slug;
                if ($type === 'plugin') {
                    return ['ok' => false, 'message' => 'Signature verification failed.'];
                }

                return ['ok' => true, 'version' => '1.5.0'];
            },
            'core_update_runner' => static function () use (&$partialOrder): array {
                $partialOrder[] = 'core';

                return ['ok' => true, 'to_version' => '9.9.9'];
            },
        ]));

        $this->assertSame('partial', $partial['status']);
        $this->assertSame(['plugin:sample-plugin', 'theme:sample-theme', 'core'], $partialOrder);
        $this->assertCount(2, $partial['results']['succeeded']);
        $this->assertCount(1, $partial['results']['failed']);
        $this->assertSame('success', $partial['notices'][0]['type']);
        $this->assertSame('warning', $partial['notices'][1]['type']);
        $this->assertStringContainsString('Signature verification failed.', $partial['notices'][1]['message']);
    }

    public function testUpdatesScreenWiringAndCapabilities(): void
    {
        $screen = $this->root . '/ap-admin/updates.php';
        $this->assertFileExists($screen);
        $src = (string) file_get_contents($screen);
        $this->assertStringContainsString('AP_Admin_Updates::canAccess', $src);
        $this->assertStringContainsString('requireCapability', $src);
        $this->assertStringContainsString('AP_Admin_Updates::handlePost', $src);
        $this->assertStringContainsString('AP_Admin_Updates::render', $src);

        $map = AP_Admin::screenCapabilities();
        $this->assertSame('update_core', $map['updates.php'] ?? null);
    }
}
