<?php

/**
 * Installed-versus-available logic for the Add Plugins and Add Themes screens.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Ext_Browse;
use PHPUnit\Framework\TestCase;

final class ExtBrowseTest extends TestCase
{
    protected function setUp(): void
    {
        $path = dirname(__DIR__, 2) . '/ap-includes/class-ap-ext-browse.php';
        $this->assertFileExists($path, 'ap-includes/class-ap-ext-browse.php must exist');
        require_once $path;
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(string $slug, string $name, string $version, string $requires = '0.4.0-beta'): array
    {
        return ['slug' => $slug, 'name' => $name, 'version' => $version, 'description' => 'd ' . $slug,
            'requires' => $requires, 'license' => 'GPL-2.0-or-later', 'type' => 'plugin'];
    }

    public function testCompatibleComparesTheRequiredCoreVersion(): void
    {
        $this->assertTrue(AP_Ext_Browse::compatible('', '0.4.0-beta'));
        $this->assertTrue(AP_Ext_Browse::compatible('0.4.0-beta', '0.4.0-beta'));
        $this->assertTrue(AP_Ext_Browse::compatible('0.4.0-beta', '0.4.1-beta'));
        $this->assertTrue(AP_Ext_Browse::compatible('0.3.9-beta', '0.4.0-beta'));
        $this->assertFalse(AP_Ext_Browse::compatible('0.4.1-beta', '0.4.0-beta'));
        $this->assertFalse(AP_Ext_Browse::compatible('1.0.0', '0.4.0-beta'));
    }

    public function testRowsMergeCatalogWithInstalledPlugins(): void
    {
        $entries = [
            $this->entry('ap-d', 'Delta', '1.0.0'),
            $this->entry('ap-a', 'Alpha', '0.2.0'),
            $this->entry('ap-c', 'gamma', '1.0.0', ''),
            $this->entry('ap-b', 'beta', '1.0.0', '0.9.0'),
            $this->entry('ap-e', 'Echo', '2.0.0', '0.9.0'),
            $this->entry('ap-f', 'Foxtrot', '1.0.0'),
        ];
        $installed = [
            ['slug' => 'ap-a', 'name' => 'Alpha', 'version' => '0.1.0', 'active' => true],
            ['slug' => 'ap-c', 'name' => 'Gamma', 'version' => '1.0.0', 'active' => false],
            ['slug' => 'ap-d', 'name' => 'Delta', 'version' => '1.1.0', 'active' => true],
            ['slug' => 'ap-e', 'name' => 'Echo', 'version' => '1.0.0', 'active' => false],
            ['slug' => 'private-thing', 'name' => 'Private', 'version' => '9.9.9', 'active' => true],
        ];
        $rows = AP_Ext_Browse::rows($entries, $installed, '0.4.0-beta');

        $this->assertSame(['ap-a', 'ap-b', 'ap-d', 'ap-e', 'ap-f', 'ap-c'], array_column($rows, 'slug'), 'sorted by name, case-insensitive');
        $by = array_column($rows, null, 'slug');
        $this->assertSame('update', $by['ap-a']['state']);
        $this->assertSame('0.1.0', $by['ap-a']['installed_version']);
        $this->assertTrue($by['ap-a']['active']);
        $this->assertSame('0.2.0', $by['ap-a']['version']);
        $this->assertSame('incompatible', $by['ap-b']['state']);
        $this->assertSame('', $by['ap-b']['installed_version']);
        $this->assertSame('installed', $by['ap-c']['state']);
        $this->assertFalse($by['ap-c']['active']);
        $this->assertSame('installed', $by['ap-d']['state'], 'a newer installed version is not an update');
        $this->assertSame('incompatible', $by['ap-e']['state'], 'no update is offered when core is too old');
        $this->assertSame('available', $by['ap-f']['state']);
        $this->assertSame('', $by['ap-f']['installed_version']);
        $this->assertFalse($by['ap-f']['active']);
        foreach (
            ['slug', 'name', 'version', 'description', 'tags', 'license', 'requires', 'type', 'state',
            'installed_version', 'active'] as $key
        ) {
            $this->assertArrayHasKey($key, $by['ap-f']);
        }
        $this->assertSame([], $by['ap-f']['tags']);
        $this->assertArrayNotHasKey('private-thing', $by);
    }

    public function testRowsKeepValidTagsInOrderAndDropTheRest(): void
    {
        $tags = ['Blocks', 'blocks'];
        for ($i = 0; $i < 18; $i++) {
            $tags[] = sprintf('t%02d', $i);
        }
        $tags[] = 'blocks';
        $rows = AP_Ext_Browse::rows([
            ['slug' => 'ap-many', 'name' => 'Many', 'version' => '1.0.0', 'tags' => $tags],
            ['slug' => 'ap-none', 'name' => 'None', 'version' => '1.0.0'],
            ['slug' => 'ap-text', 'name' => 'Text', 'version' => '1.0.0', 'tags' => 'blocks'],
        ], [], '0.4.0-beta');
        $by = array_column($rows, null, 'slug');
        $expected = ['blocks'];
        for ($i = 0; $i < 15; $i++) {
            $expected[] = sprintf('t%02d', $i);
        }
        $this->assertSame($expected, $by['ap-many']['tags']);
        $this->assertSame([], $by['ap-none']['tags']);
        $this->assertSame([], $by['ap-text']['tags']);
    }

    public function testEmptyCatalogGivesNoRows(): void
    {
        $this->assertSame([], AP_Ext_Browse::rows([], [['slug' => 'x', 'name' => 'X', 'version' => '1.0.0', 'active' => true]], '0.4.0-beta'));
    }
}
