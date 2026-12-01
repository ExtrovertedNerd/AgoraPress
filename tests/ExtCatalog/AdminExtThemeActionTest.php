<?php

/**
 * The same POST handler for themes: install_themes capability, theme nonces, theme wording.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Admin_Ext_Action;
use AP_Nonce;
use AP_Theme;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class AdminExtThemeActionTest extends TestCase
{
    use ExtFixtures;

    private int $adminId = 0;

    private int $editorId = 0;

    protected function setUp(): void
    {
        $this->bootAdmin();
        foreach (['class-ap-ext-browse', 'class-ap-ext-download', 'class-ap-ext-installer'] as $f) {
            require_once $this->root . '/ap-includes/' . $f . '.php';
        }
        require_once $this->root . '/ap-admin/includes/class-ap-admin-ext-action.php';
        AP_Theme::setThemesRootOverride($this->themesRoot);
        AP_Theme::setActiveOverride('agora');
        $this->adminId = $this->createUser('boss', 'administrator');
        $this->editorId = $this->createUser('ed', 'editor');
    }

    protected function tearDown(): void
    {
        AP_Theme::setThemesRootOverride(null);
        AP_Theme::setActiveOverride(null);
        $this->shutdownAdmin();
    }

    /**
     * @return array<string, mixed>
     */
    private function post(string $action, ?string $nonceAction = null, ?int $nonceUser = null): array
    {
        return [
            'ap_ext_action' => $action,
            'ext_type' => 'theme',
            'ext_slug' => 'test-theme',
            '_ap_nonce' => AP_Nonce::create($nonceAction ?? 'ext-' . $action . '_theme_test-theme', $nonceUser ?? $this->adminId),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function act(array $post, int $userId, string $version = '1.0.0'): array
    {
        $entry = $this->throwawayEntry('theme', 'test-theme', $version, 'test-theme-' . $version . '.zip');
        $catalog = ['ok' => true, 'plugins' => [], 'themes' => [$entry]];
        $transport = $this->serveFiles([$entry['download_url'] => 'test-theme-' . $version . '.zip', $entry['signature_url'] => 'test-theme-' . $version . '.zip.minisig']);

        return AP_Admin_Ext_Action::handle(
            'POST',
            $post,
            $userId,
            $this->db,
            $catalog,
            $transport,
            ['content_dir' => $this->contentDir, 'tmp_dir' => $this->work . '/tmp', 'pub_key' => $this->testPub()]
        );
    }

    public function testAdministratorInstallsATheme(): void
    {
        $r = $this->act($this->post('install'), $this->adminId);
        $this->assertSame('installed', $r['status']);
        $this->assertSame(['message' => 'ext_installed', 'ext_type' => 'theme', 'ext_name' => 'Test-theme', 'ext_version' => '1.0.0'], $r['redirect_query']);
        $this->assertFileExists($this->themesRoot . '/test-theme/style.css');
    }

    public function testAdministratorUpdatesATheme(): void
    {
        $this->writeTheme('test-theme', '1.0.0');
        $r = $this->act($this->post('update'), $this->adminId, '1.1.0');
        $this->assertTrue($r['handled']);
        $this->assertSame('updated', $r['status']);
        $this->assertSame(
            ['message' => 'ext_updated', 'ext_type' => 'theme', 'ext_name' => 'Test-theme', 'ext_version' => '1.1.0'],
            $r['redirect_query']
        );
        $query = $r['redirect_query'];
        $this->assertIsArray($query);
        $this->assertSame(
            'Updated Test-theme to 1.1.0. The previous version was kept as a backup.',
            AP_Admin_Ext_Action::successNotice($query)
        );
        $this->assertStringContainsString('1.1.0', (string) file_get_contents($this->themesRoot . '/test-theme/style.css'));
    }

    public function testThemeNoticesNameTheThemesScreen(): void
    {
        $this->assertSame(
            'Installed Cedar 1.0.0. Activate it on the Themes screen.',
            AP_Admin_Ext_Action::successNotice(['message' => 'ext_installed', 'ext_type' => 'theme', 'ext_name' => 'Cedar', 'ext_version' => '1.0.0'])
        );
        $this->assertSame(
            'Updated Cedar to 1.1.0. The previous version was kept as a backup.',
            AP_Admin_Ext_Action::successNotice(['message' => 'ext_updated', 'ext_type' => 'theme', 'ext_name' => 'Cedar', 'ext_version' => '1.1.0'])
        );
        $this->assertSame(
            'Installed Buttons 0.1.0. Activate it on the Installed Plugins screen.',
            AP_Admin_Ext_Action::successNotice(['message' => 'ext_installed', 'ext_type' => 'plugin', 'ext_name' => 'Buttons', 'ext_version' => '0.1.0'])
        );
        $this->assertSame('', AP_Admin_Ext_Action::successNotice(['message' => 'ext_installed', 'ext_type' => 'bogus', 'ext_name' => 'X', 'ext_version' => '1']));
    }

    public function testGatesApplyToThemes(): void
    {
        $editor = $this->act($this->post('install', null, $this->editorId), $this->editorId);
        $this->assertSame('forbidden', $editor['status']);

        $pluginNonce = $this->act($this->post('install', 'ext-install_plugin_test-theme'), $this->adminId);
        $this->assertSame('bad_nonce', $pluginNonce['status'], 'a plugin nonce cannot install a theme');

        $this->assertSame(0, $this->httpCalls);
        $this->assertDirectoryDoesNotExist($this->themesRoot . '/test-theme');
    }

    public function testThemeFailureWording(): void
    {
        $this->writeTheme('test-theme', '1.0.0');
        $have = $this->act($this->post('install'), $this->adminId);
        $this->assertSame('That extension is already installed.', $have['notice']);
        $update = $this->act($this->post('update'), $this->adminId, '1.0.0');
        $this->assertSame('failed', $update['status']);
        $this->assertSame('That extension is already up to date.', $update['notice']);
        $this->assertSame(0, $this->httpCalls);
    }

    public function testThemeInstallNeedsTheThemeCapabilityNotThePluginOne(): void
    {
        $plugger = $this->createUser('plugger', 'subscriber');
        \AP_Roles::addUserCap($plugger, 'install_plugins', true, $this->db);
        \AP_Roles::flushCache();
        $no = $this->act($this->post('install', null, $plugger), $plugger);
        $this->assertSame('forbidden', $no['status'], 'install_plugins does not allow themes');
        $this->assertSame(0, $this->httpCalls);
        $this->assertDirectoryDoesNotExist($this->themesRoot . '/test-theme');

        $themer = $this->createUser('themer', 'subscriber');
        \AP_Roles::addUserCap($themer, 'install_themes', true, $this->db);
        \AP_Roles::flushCache();
        $yes = $this->act($this->post('install', null, $themer), $themer);
        $this->assertSame('installed', $yes['status'], 'install_themes is enough for themes');
        $this->assertFileExists($this->themesRoot . '/test-theme/style.css');
    }

    public function testScreenPinRefusesAPluginPostedToTheThemeScreen(): void
    {
        $post = $this->post('install');
        $post['ext_type'] = 'plugin';
        $post['_ap_nonce'] = AP_Nonce::create('ext-install_plugin_test-theme', $this->adminId);
        $entry = $this->throwawayEntry('theme', 'test-theme', '1.0.0', 'test-theme-1.0.0.zip');
        $r = AP_Admin_Ext_Action::handle('POST', $post, $this->adminId, $this->db, ['ok' => true, 'plugins' => [], 'themes' => [$entry]], null, ['only_type' => 'theme']);
        $this->assertSame('bad_request', $r['status']);
        $this->assertSame(0, $this->httpCalls);
    }

    public function testReservedThemeNameGetsAFixedNotice(): void
    {
        $entry = $this->throwawayEntry('theme', 'agora', '1.0.0', 'test-theme-1.0.0.zip');
        $post = $this->post('install', 'ext-install_theme_agora');
        $post['ext_slug'] = 'agora';
        $r = AP_Admin_Ext_Action::handle('POST', $post, $this->adminId, $this->db, ['ok' => true, 'plugins' => [], 'themes' => [$entry]], null, ['content_dir' => $this->contentDir]);
        $this->assertSame('failed', $r['status']);
        $this->assertStringContainsString('reserved', $r['notice']);
        $this->assertStringNotContainsString('protected_slug', $r['notice']);
        $this->assertDirectoryDoesNotExist($this->themesRoot . '/agora');
    }
}
