<?php

/**
 * Add Plugins and Add Themes markup: cards, states, install forms, escaping, empty state.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Admin_Ext_Browse;
use AP_Ext_Browse;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class AdminExtBrowseRenderTest extends TestCase
{
    use ExtFixtures;

    protected function setUp(): void
    {
        $this->bootAdmin();
        require_once $this->root . '/ap-includes/class-ap-ext-browse.php';
        $path = $this->root . '/ap-admin/includes/class-ap-admin-ext-browse.php';
        $this->assertFileExists($path, 'ap-admin/includes/class-ap-admin-ext-browse.php must exist');
        require_once $path;
    }

    protected function tearDown(): void
    {
        $this->shutdownAdmin();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        $entries = [
            ['slug' => 'ap-new', 'name' => 'Fresh <script>alert(1)</script>', 'version' => '1.0.0',
                'description' => 'Desc "quoted" <b>bold</b>', 'requires' => '0.4.0-beta', 'license' => 'GPL-2.0-or-later', 'type' => 'plugin'],
            ['slug' => 'ap-have', 'name' => 'Have', 'version' => '1.0.0', 'description' => '', 'requires' => '', 'license' => 'MIT', 'type' => 'plugin'],
            ['slug' => 'ap-old', 'name' => 'Old', 'version' => '2.0.0', 'description' => '', 'requires' => '', 'license' => 'MIT', 'type' => 'plugin'],
            ['slug' => 'ap-future', 'name' => 'Future', 'version' => '1.0.0', 'description' => '', 'requires' => '0.9.0', 'license' => 'MIT', 'type' => 'plugin'],
        ];
        $installed = [
            ['slug' => 'ap-have', 'name' => 'Have', 'version' => '1.0.0', 'active' => true],
            ['slug' => 'ap-old', 'name' => 'Old', 'version' => '1.0.0', 'active' => false],
        ];

        return AP_Ext_Browse::rows($entries, $installed, '0.4.0-beta');
    }

    public function testAdministratorSeesCardsWithStatesAndOneInstallForm(): void
    {
        $adminId = $this->createUser('extadmin', 'administrator');
        $html = AP_Admin_Ext_Browse::render('plugin', $this->rows(), $adminId, $this->db);

        $this->assertStringContainsString('class="ap-ext-browse"', $html);
        $this->assertSame(4, substr_count($html, 'class="ap-ext-card"'));
        $this->assertStringContainsString('data-slug="ap-new"', $html);
        $this->assertStringContainsString('Version 1.0.0', $html);
        $this->assertStringContainsString('GPL-2.0-or-later', $html);
        $this->assertStringContainsString('Installed (1.0.0)', $html);
        $this->assertStringContainsString('Update available: 1.0.0 installed, 2.0.0 available', $html);
        $this->assertStringContainsString('Requires AgoraPress 0.9.0 or newer', $html);

        $this->assertSame(1, substr_count($html, 'name="ap_ext_action" value="install"'), 'only the available plugin has an install form');
        $this->assertStringContainsString('method="post"', $html);
        $this->assertStringContainsString('name="ap_ext_action" value="install"', $html);
        $this->assertStringContainsString('name="ext_type" value="plugin"', $html);
        $this->assertStringContainsString('name="ext_slug" value="ap-new"', $html);
        $this->assertStringContainsString('>Install</button>', $html);
        $this->assertStringContainsString('plugin-install.php', $html, 'the form posts back to the Add Plugins screen');
        $this->assertGreaterThanOrEqual(1, preg_match_all('/name="_ap_nonce" value="([^"]+)"/', $html, $m));
        $valid = static fn (string $action, int $uid): bool => array_reduce(
            $m[1],
            static fn (bool $carry, string $n): bool => $carry || ap_check_nonce($n, $action, $uid),
            false
        );
        $this->assertTrue($valid('ext-install_plugin_ap-new', $adminId));
        $this->assertFalse($valid('ext-install_plugin_ap-have', $adminId));
        $this->assertFalse($valid('ext-install_plugin_ap-new', $adminId + 1));
    }

    public function testAllUserTextIsEscaped(): void
    {
        $adminId = $this->createUser('extadmin2', 'administrator');
        $html = AP_Admin_Ext_Browse::render('plugin', $this->rows(), $adminId, $this->db);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html);
        $this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('on' . 'click=', $html);
    }

    public function testThemeRowsPostToTheThemeScreen(): void
    {
        $adminId = $this->createUser('extadmin3', 'administrator');
        $rows = AP_Ext_Browse::rows([
            ['slug' => 'cedar', 'name' => 'Cedar', 'version' => '1.0.0', 'description' => '', 'requires' => '', 'license' => 'GPL-2.0-or-later', 'type' => 'theme'],
        ], [], '0.4.0-beta');
        $html = AP_Admin_Ext_Browse::render('theme', $rows, $adminId, $this->db);
        $this->assertStringContainsString('theme-install.php', $html);
        $this->assertStringContainsString('name="ext_type" value="theme"', $html);
        $this->assertGreaterThanOrEqual(1, preg_match_all('/name="_ap_nonce" value="([^"]+)"/', $html, $m));
        $valid = static fn (string $action, int $uid): bool => array_reduce(
            $m[1],
            static fn (bool $carry, string $n): bool => $carry || ap_check_nonce($n, $action, $uid),
            false
        );
        $this->assertTrue($valid('ext-install_theme_cedar', $adminId));
    }

    public function testEmptyStatesNameTheKind(): void
    {
        $adminId = $this->createUser('extadmin4', 'administrator');
        $plugins = AP_Admin_Ext_Browse::render('plugin', [], $adminId, $this->db);
        $this->assertStringContainsString('class="ap-ext-empty">No plugins are available yet.</p>', $plugins);
        $this->assertStringNotContainsString('<form', $plugins);
        $themes = AP_Admin_Ext_Browse::render('theme', [], $adminId, $this->db);
        $this->assertStringContainsString('class="ap-ext-empty">No themes are available yet.</p>', $themes);
        $this->assertStringNotContainsString('class="ap-ext-card"', $themes);
    }

    public function testOnlyInstallersGetMarkup(): void
    {
        $editorId = $this->createUser('exteditor', 'editor');
        $this->assertSame('', AP_Admin_Ext_Browse::render('plugin', $this->rows(), $editorId, $this->db));
        $this->assertSame('', AP_Admin_Ext_Browse::render('plugin', $this->rows(), 0, $this->db));
        $this->assertSame('', AP_Admin_Ext_Browse::render('bogus', $this->rows(), $this->createUser('extadmin5', 'administrator'), $this->db));
    }
}
