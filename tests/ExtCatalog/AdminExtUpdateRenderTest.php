<?php

/**
 * The Update button on an installed plugin or theme card that has a newer catalog version.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Admin_Ext_Browse;
use AP_Ext_Browse;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class AdminExtUpdateRenderTest extends TestCase
{
    use ExtFixtures;

    protected function setUp(): void
    {
        $this->bootAdmin();
        require_once $this->root . '/ap-includes/class-ap-ext-browse.php';
        require_once $this->root . '/ap-admin/includes/class-ap-admin-ext-browse.php';
    }

    protected function tearDown(): void
    {
        $this->shutdownAdmin();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $type): array
    {
        $entries = [
            ['slug' => 'ap-old', 'name' => 'Old', 'version' => '2.0.0', 'description' => '', 'requires' => '', 'license' => 'MIT', 'type' => $type],
            ['slug' => 'ap-have', 'name' => 'Have', 'version' => '1.0.0', 'description' => '', 'requires' => '', 'license' => 'MIT', 'type' => $type],
            ['slug' => 'ap-future', 'name' => 'Future', 'version' => '3.0.0', 'description' => '', 'requires' => '0.9.0', 'license' => 'MIT', 'type' => $type],
        ];
        $installed = [
            ['slug' => 'ap-old', 'name' => 'Old', 'version' => '1.0.0', 'active' => true],
            ['slug' => 'ap-have', 'name' => 'Have', 'version' => '1.0.0', 'active' => false],
            ['slug' => 'ap-future', 'name' => 'Future', 'version' => '1.0.0', 'active' => false],
        ];

        return AP_Ext_Browse::rows($entries, $installed, '0.4.0-beta');
    }

    public function testOnlyTheUpdatableCardGetsAnUpdateForm(): void
    {
        $adminId = $this->createUser('updadmin', 'administrator');
        $html = AP_Admin_Ext_Browse::render('plugin', $this->rows('plugin'), $adminId, $this->db);

        $this->assertSame(1, substr_count($html, 'name="ap_ext_action" value="update"'));
        $this->assertSame(0, substr_count($html, 'name="ap_ext_action" value="install"'));
        $this->assertStringContainsString('name="ext_type" value="plugin"', $html);
        $this->assertStringContainsString('name="ext_slug" value="ap-old"', $html);
        $this->assertStringContainsString('>Update to 2.0.0</button>', $html);
        $this->assertStringContainsString('Update available: 1.0.0 installed, 2.0.0 available', $html);
        $this->assertStringContainsString('plugin-install.php', $html);

        $this->assertGreaterThanOrEqual(1, preg_match_all('/name="_ap_nonce" value="([^"]+)"/', $html, $m));
        $valid = static fn (string $action, int $uid): bool => array_reduce(
            $m[1],
            static fn (bool $carry, string $n): bool => $carry || ap_check_nonce($n, $action, $uid),
            false
        );
        $this->assertTrue($valid('ext-update_plugin_ap-old', $adminId));
        $this->assertFalse($valid('ext-install_plugin_ap-old', $adminId), 'an install nonce is not an update nonce');
        $this->assertFalse($valid('ext-update_plugin_ap-old', $adminId + 1));
    }

    public function testUpdateFormsAreHiddenFromUsersWithoutTheCapability(): void
    {
        $editorId = $this->createUser('updeditor', 'editor');
        $html = AP_Admin_Ext_Browse::render('plugin', $this->rows('plugin'), $editorId, $this->db);
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('Update to 2.0.0', $html);
    }

    public function testThemeWithANewerVersionGetsAnUpdateForm(): void
    {
        $adminId = $this->createUser('updadmin2', 'administrator');
        $html = AP_Admin_Ext_Browse::render('theme', $this->rows('theme'), $adminId, $this->db);

        $this->assertSame(1, substr_count($html, 'name="ap_ext_action" value="update"'));
        $this->assertSame(0, substr_count($html, 'name="ap_ext_action" value="install"'));
        $this->assertStringContainsString('name="ext_type" value="theme"', $html);
        $this->assertStringContainsString('name="ext_slug" value="ap-old"', $html);
        $this->assertStringContainsString('>Update to 2.0.0</button>', $html);
        $this->assertStringContainsString('Update available: 1.0.0 installed, 2.0.0 available', $html);
        $this->assertStringContainsString('theme-install.php', $html);
        $this->assertStringContainsString('Installed (1.0.0)', $html);
        $this->assertStringContainsString('Requires AgoraPress 0.9.0 or newer', $html);

        $this->assertGreaterThanOrEqual(1, preg_match_all('/name="_ap_nonce" value="([^"]+)"/', $html, $m));
        $valid = static fn (string $action, int $uid): bool => array_reduce(
            $m[1],
            static fn (bool $carry, string $n): bool => $carry || ap_check_nonce($n, $action, $uid),
            false
        );
        $this->assertTrue($valid('ext-update_theme_ap-old', $adminId));
        $this->assertFalse($valid('ext-install_theme_ap-old', $adminId), 'an install nonce is not an update nonce');
        $this->assertFalse($valid('ext-update_plugin_ap-old', $adminId), 'a plugin nonce is not a theme nonce');
        $this->assertFalse($valid('ext-update_theme_ap-old', $adminId + 1));
    }
}
