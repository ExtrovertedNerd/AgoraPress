<?php

/**
 * Navigation entries and capability map for Add Plugins and Add Themes.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Admin;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ExtNavTest extends TestCase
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

    public function testCapabilityMapAndMenuEntry(): void
    {
        $this->assertSame('install_plugins', AP_Admin::screenCapabilities()['plugin-install.php'] ?? null);

        $items = AP_Admin::menuItems('plugin-install', $this->db);
        $ids = array_column($items, 'id');
        $this->assertContains('plugin-install', $ids);
        $this->assertSame(array_search('plugins', $ids, true) + 1, array_search('plugin-install', $ids, true), 'right after Installed Plugins');
        $item = array_column($items, null, 'id')['plugin-install'];
        $this->assertSame('Add Plugins', $item['label']);
        $this->assertSame('plugins', $item['section']);
        $this->assertSame('install_plugins', $item['cap']);
        $this->assertSame('', $item['module']);
        $this->assertStringEndsWith('plugin-install.php', $item['url']);
        $this->assertTrue($item['active']);
        $this->assertFalse(array_column(AP_Admin::menuItems('plugins', $this->db), null, 'id')['plugin-install']['active']);
    }
}
