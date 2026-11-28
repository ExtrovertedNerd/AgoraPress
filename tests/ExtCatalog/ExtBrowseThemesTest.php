<?php

/**
 * Installed themes as browse rows, and the empty Add Themes state against the real catalog.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Admin_Ext_Browse;
use AP_Ext_Browse;
use AP_Theme;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ExtBrowseThemesTest extends TestCase
{
    use ExtFixtures;

    protected function setUp(): void
    {
        $this->bootAdmin();
        require_once $this->root . '/ap-includes/class-ap-ext-browse.php';
        require_once $this->root . '/ap-admin/includes/class-ap-admin-ext-browse.php';
        $this->assertTrue(method_exists('AP_Ext_Browse', 'installedThemes'), 'AP_Ext_Browse::installedThemes() must exist');
        AP_Theme::setThemesRootOverride($this->themesRoot);
    }

    protected function tearDown(): void
    {
        AP_Theme::setThemesRootOverride(null);
        AP_Theme::setActiveOverride(null);
        $this->shutdownAdmin();
    }

    public function testInstalledThemesAreListedBySlugWithTheActiveOne(): void
    {
        $this->assertSame([], AP_Ext_Browse::installedThemes());
        $this->writeTheme('beta', '2.0.0');
        $this->writeTheme('alpha', '1.0.0');
        AP_Theme::setActiveOverride('beta');
        $this->assertSame([
            ['slug' => 'alpha', 'name' => 'Alpha', 'version' => '1.0.0', 'active' => false],
            ['slug' => 'beta', 'name' => 'Beta', 'version' => '2.0.0', 'active' => true],
        ], AP_Ext_Browse::installedThemes());
    }

    public function testInstalledThemeRowsFeedRowsForUpdateDetection(): void
    {
        $this->writeTheme('test-theme', '1.0.0');
        $entry = $this->throwawayEntry('theme', 'test-theme', '1.1.0', 'test-theme-1.1.0.zip');
        $rows = AP_Ext_Browse::rows([$entry], AP_Ext_Browse::installedThemes(), '0.4.0-beta');
        $this->assertSame('update', $rows[0]['state']);
        $this->assertSame('1.0.0', $rows[0]['installed_version']);
    }

    public function testRealCatalogHasNoThemesSoTheScreenShowsTheEmptyState(): void
    {
        $adminId = $this->createUser('themeadmin', 'administrator');
        $catalog = $this->realCatalog();
        $rows = AP_Ext_Browse::rows($catalog['themes'], AP_Ext_Browse::installedThemes(), '0.4.0-beta');
        $this->assertSame([], $rows);
        $html = AP_Admin_Ext_Browse::render('theme', $rows, $adminId, $this->db);
        $this->assertStringContainsString('class="ap-ext-empty">No themes are available yet.</p>', $html);
    }
}
