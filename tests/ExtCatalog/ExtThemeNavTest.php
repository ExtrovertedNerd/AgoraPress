<?php

/**
 * Add Themes: capability map and menu entry.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Admin;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ExtThemeNavTest extends TestCase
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
        $this->assertSame('install_themes', AP_Admin::screenCapabilities()['theme-install.php'] ?? null);

        $items = AP_Admin::menuItems('theme-install', $this->db);
        $ids = array_column($items, 'id');
        $this->assertContains('theme-install', $ids);
        $this->assertSame(array_search('themes', $ids, true) + 1, array_search('theme-install', $ids, true), 'right after Themes');
        $item = array_column($items, null, 'id')['theme-install'];
        $this->assertSame('Add Themes', $item['label']);
        $this->assertSame('appearance', $item['section']);
        $this->assertSame('install_themes', $item['cap']);
        $this->assertSame('', $item['module']);
        $this->assertStringEndsWith('theme-install.php', $item['url']);
        $this->assertTrue($item['active']);
        $this->assertFalse(array_column(AP_Admin::menuItems('themes', $this->db), null, 'id')['theme-install']['active']);
    }
}
