<?php

/**
 * Add Plugins screen file.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Admin;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ExtPluginScreenTest extends TestCase
{
    use ExtFixtures;

    protected function setUp(): void
    {
        $this->bootAdmin();
    }

    protected function tearDown(): void
    {
        $this->shutdownAdmin();
    }

    public function testScreenFileGatesOnInstallPluginsAndUsesTheCatalogPipeline(): void
    {
        $path = $this->root . '/ap-admin/plugin-install.php';
        $this->assertFileExists($path, 'ap-admin/plugin-install.php must exist');
        $src = (string) file_get_contents($path);
        $this->assertStringContainsString("require_once __DIR__ . '/admin-bootstrap.php';", $src);
        $this->assertStringContainsString("require_once __DIR__ . '/includes/class-ap-admin-ext-browse.php';", $src);
        $this->assertStringContainsString("AP_Admin::requireCapability('install_plugins');", $src);
        $this->assertStringContainsString('AP_Ext_Catalog_Store::load(', $src);
        $this->assertStringContainsString('AP_Plugin_Installer::listInstalled(', $src);
        $this->assertStringContainsString("AP_Ext_Browse::rows(\$load['plugins']", $src);
        $this->assertStringContainsString('AP_Admin_Ext_Browse::statusNotice(', $src);
        $this->assertStringContainsString("AP_Admin_Ext_Browse::render('plugin'", $src);
        $this->assertStringContainsString("\$ap_admin_title = 'Add Plugins';", $src);
        $this->assertStringContainsString("\$ap_admin_screen = 'plugin-install';", $src);
        $this->assertStringContainsString("require __DIR__ . '/admin-header.php';", $src);
        $this->assertStringContainsString("require __DIR__ . '/admin-footer.php';", $src);
        $this->assertStringNotContainsString('$_REQUEST', $src);
        $this->assertStringNotContainsString('file_get_contents(', $src, 'the screen never fetches by itself');
        $this->assertStringNotContainsString('curl_', $src);
    }
}
