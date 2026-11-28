<?php

/**
 * Add Themes: page file and navigation entry.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ExtThemeScreenTest extends TestCase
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

    public function testScreenFileGatesOnInstallThemesAndRunsTheHandlerBeforeTheRows(): void
    {
        $path = $this->root . '/ap-admin/theme-install.php';
        $this->assertFileExists($path, 'ap-admin/theme-install.php must exist');
        $src = (string) file_get_contents($path);
        $this->assertStringContainsString("require_once __DIR__ . '/admin-bootstrap.php';", $src);
        $this->assertStringContainsString("require_once __DIR__ . '/includes/class-ap-admin-ext-browse.php';", $src);
        $this->assertStringContainsString("require_once __DIR__ . '/includes/class-ap-admin-ext-action.php';", $src);
        $this->assertStringContainsString("AP_Admin::requireCapability('install_themes');", $src);
        $load = strpos($src, 'AP_Ext_Catalog_Store::load(');
        $handle = strpos($src, 'AP_Admin_Ext_Action::handle(');
        $rows = strpos($src, 'AP_Ext_Browse::rows(');
        $this->assertNotFalse($load);
        $this->assertNotFalse($handle);
        $this->assertNotFalse($rows);
        $this->assertTrue($load < $handle && $handle < $rows);
        $this->assertStringContainsString("AP_Ext_Browse::rows(\$load['themes'], AP_Ext_Browse::installedThemes(", $src);
        $this->assertStringContainsString("AP_Admin::redirect(AP_Admin::url('theme-install.php', ", $src);
        $this->assertStringContainsString('AP_Admin_Ext_Action::successNotice($_GET)', $src);
        $this->assertStringContainsString("['only_type' => 'theme']", $src, 'the screen pins its own type');
        $this->assertStringContainsString('AP_Admin_Ext_Browse::statusNotice(', $src);
        $this->assertStringContainsString("AP_Admin_Ext_Browse::render('theme'", $src);
        $this->assertStringContainsString("\$ap_admin_title = 'Add Themes';", $src);
        $this->assertStringContainsString("\$ap_admin_screen = 'theme-install';", $src);
        $this->assertStringContainsString("require __DIR__ . '/admin-header.php';", $src);
        $this->assertStringContainsString("require __DIR__ . '/admin-footer.php';", $src);
        $this->assertStringNotContainsString('$_REQUEST', $src);
        $this->assertStringNotContainsString('curl_', $src);
        $this->assertStringNotContainsString('file_get_contents(', $src);
    }
}
