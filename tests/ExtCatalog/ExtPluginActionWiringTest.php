<?php

/**
 * Add Plugins page: the POST handler runs after the catalog loads and before the rows are built.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use PHPUnit\Framework\TestCase;

final class ExtPluginActionWiringTest extends TestCase
{
    public function testPageRunsTheHandlerBetweenLoadAndRows(): void
    {
        $root = dirname(__DIR__, 2);
        $src = (string) file_get_contents($root . '/ap-admin/plugin-install.php');
        $this->assertStringContainsString("require_once __DIR__ . '/includes/class-ap-admin-ext-action.php';", $src);
        $load = strpos($src, 'AP_Ext_Catalog_Store::load(');
        $handle = strpos($src, 'AP_Admin_Ext_Action::handle(');
        $rows = strpos($src, 'AP_Ext_Browse::rows(');
        $this->assertNotFalse($load);
        $this->assertNotFalse($handle);
        $this->assertNotFalse($rows);
        $this->assertTrue($load < $handle && $handle < $rows);
        $this->assertStringContainsString("AP_Admin::redirect(AP_Admin::url('plugin-install.php', ", $src);
        $this->assertStringContainsString('AP_Admin_Ext_Action::successNotice($_GET)', $src);
        $this->assertStringContainsString("\$_SERVER['REQUEST_METHOD']", $src);
        $this->assertStringContainsString("AP_Admin::addNotice(", $src);
        $this->assertStringContainsString("['only_type' => 'plugin']", $src, 'the screen pins its own type');
    }
}
