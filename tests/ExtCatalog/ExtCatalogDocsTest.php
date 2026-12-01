<?php

/**
 * Docs describe the Add Plugins / Add Themes screens and no longer list them as "not in core".
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use PHPUnit\Framework\TestCase;

final class ExtCatalogDocsTest extends TestCase
{
    private function doc(string $name): string
    {
        $path = dirname(__DIR__, 2) . '/' . $name;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    public function testAdminGuideNoLongerListsTheRemoteCatalogAsNotInCore(): void
    {
        $t = $this->doc('docs/admin.md');
        $this->assertStringNotContainsString('Official plugin or theme marketplace / directory', $t);
        $this->assertStringNotContainsString('**no** official plugin or theme marketplace', $t);
        $this->assertStringNotContainsString('**no** plugin directory, paid marketplace', $t);
        $this->assertStringContainsString('paid marketplace', $t, 'the paid marketplace stays a non-goal');
    }

    public function testAdminGuideHasTheStorefrontSection(): void
    {
        $t = $this->doc('docs/admin.md');
        $this->assertStringContainsString("\n## Add Plugins and Add Themes\n", $t);
        $section = substr($t, (int) strpos($t, "\n## Add Plugins and Add Themes\n"));
        $section = explode("\n---\n", $section)[0];
        foreach (
            ['plugin-install.php', 'theme-install.php', 'install_plugins', 'install_themes',
            'ExtrovertedNerd/AgoraPress-Extensions', 'minisign', 'sodium', 'ext-install_plugin_', 'ext-update_plugin_',
            'never activates', 'Private extensions', 'ap-includes/class-ap-ext-installer.php',
            'ext_catalog_high_water', 'generated_at', '7 days', '10 minutes',
            'Refresh catalog', 'ext-refresh-catalog', 'query `s`', 'query `tag`',
            'Last checked', 'Update available', 'View update'] as $needle
        ) {
            $this->assertStringContainsString($needle, $section, 'admin.md section must mention ' . $needle);
        }
    }

    public function testAdminGuideSaysThemesAreInstallOnly(): void
    {
        $t = $this->doc('docs/admin.md');
        $section = explode("\n---\n", substr($t, (int) strpos($t, "\n## Add Plugins and Add Themes\n")))[0];
        $this->assertStringContainsString('ext-update_theme_', $section);
        $this->assertStringContainsString('.ap-theme-backups', $section);
        $this->assertStringNotContainsString('Theme updates are not offered yet', $section);
        $notInCore = substr($t, (int) strpos($t, "\n## Not in core\n"));
        $this->assertStringNotContainsString('Theme updates from the catalog', $notInCore);
    }

    public function testAdminGuideKeepsUnofficialListingsNotInCore(): void
    {
        $t = $this->doc('docs/admin.md');
        $notInCore = substr($t, (int) strpos($t, "\n## Not in core\n"));
        $this->assertStringContainsString('Third-party or paid listings', $notInCore);
        $this->assertStringContainsString('Auto-update of plugins or themes', $notInCore);
    }

    public function testPluginsGuidePointsAtAddPlugins(): void
    {
        $plugins = $this->doc('docs/plugins.md');
        $this->assertStringNotContainsString('**no** plugin directory', $plugins);
        $this->assertStringContainsString('Add Plugins', $plugins);
        $this->assertStringContainsString('admin.md#add-plugins-and-add-themes', $plugins);
        $this->assertStringContainsString('Update available', $plugins);
        $this->assertStringContainsString('View update', $plugins);
        $this->assertStringContainsString('plugin-install.php?s=', $plugins);
    }

    public function testThemesGuidePointsAtAddThemes(): void
    {
        $themes = $this->doc('docs/themes.md');
        $this->assertStringContainsString('Add Themes', $themes);
        $this->assertStringContainsString('theme-install.php', $themes);
        $this->assertStringContainsString('admin.md#add-plugins-and-add-themes', $themes);
        $this->assertStringContainsString('Update available', $themes);
        $this->assertStringContainsString('View update', $themes);
        $this->assertStringContainsString('theme-install.php?s=', $themes);
    }

    public function testUpdatesGuideListsTheCatalogRequestInThePrivacyTable(): void
    {
        $t = $this->doc('docs/updates.md');
        $privacy = explode("\n## Public `version.json`", substr($t, (int) strpos($t, "\n## Privacy (no site identity)")))[0];
        $this->assertStringContainsString('AgoraPress/{AP_VERSION} (ExtCatalog; no-site-id)', $privacy);
        $this->assertStringContainsString('raw.githubusercontent.com', $privacy);
        $this->assertStringContainsString('catalog.json', $privacy);
    }

    public function testUpdatesGuideHasTheCatalogFreshnessAndReleaseChecklist(): void
    {
        $t = $this->doc('docs/updates.md');
        $start = (int) strpos($t, "\n## Official extension catalog: freshness and release checklist");
        $this->assertGreaterThan(0, $start, 'section heading is missing');
        $section = explode("\n## ", substr($t, $start + 4))[0];
        $this->assertStringContainsString('7 days', $section);
        $this->assertStringContainsString('catalog_rollback', $section);
        $this->assertStringContainsString('AP_Ext_Catalog::MIN_GENERATED_AT', $section);
        $this->assertStringContainsString('at every core release', $section);
        $this->assertStringContainsString('Never revert catalog.json', $section);
        $this->assertStringContainsString('re-sign through the release tool', $section);
        $this->assertStringContainsString('newest catalog', $section);
        $this->assertStringContainsString('re-signed timestamp file', $section);
    }

    public function testFeatureCatalogNamesBothScreens(): void
    {
        $t = $this->doc('docs/features_and_functions.md');
        $this->assertMatchesRegularExpression('/\| `plugin-install\.php` \| [^|]*Add Plugins[^|]*\| `install_plugins` \|/', $t);
        $this->assertMatchesRegularExpression('/\| `theme-install\.php` \| [^|]*Add Themes[^|]*\| `install_themes` \|/', $t);
        $this->assertMatchesRegularExpression('/\| `theme-install\.php` \| [^|]*update[^|]*\|/', $t, 'catalog updates are named on Add Themes');
    }

    public function testVisionComplianceStillRulesOutAPaidMarketplace(): void
    {
        $t = $this->doc('docs/vision-compliance.md');
        $this->assertStringContainsString('Official SaaS / paid marketplace | Non-goal', $t);
        $this->assertStringContainsString('Official extension catalog (free, signed)', $t);
        $this->assertStringNotContainsString('Non-goals respected (Gutenberg, SaaS marketplace', $t);
        $this->assertStringContainsString('Non-goals respected (Gutenberg, SaaS / paid marketplace', $t);
    }

    public function testChangelogUnreleasedMentionsTheStorefronts(): void
    {
        $t = $this->doc('CHANGELOG.md');
        $start = (int) strpos($t, '## [Unreleased]');
        $end = (int) strpos($t, '## [0.4.0-beta]');
        $this->assertGreaterThan($start, $end);
        $unreleased = substr($t, $start, $end - $start);
        $this->assertStringContainsString('Add Plugins', $unreleased);
        $this->assertStringContainsString('Add Themes', $unreleased);
        $this->assertStringContainsString('signature', $unreleased);
        $this->assertStringContainsString('Search and tag filter', $unreleased);
        $this->assertStringContainsString('manual catalog refresh', $unreleased);
        $this->assertStringContainsString('update-available', $unreleased);
        $this->assertSame(1, substr_count($t, '## [Unreleased]'));
        $this->assertSame(1, substr_count($t, '## [0.4.1-beta]'));
        $this->assertStringContainsString(
            'Core version: `AP_VERSION` in `ap-includes/version.php` (currently **0.4.1-beta**).',
            $t
        );
        $this->assertStringContainsString('(currently **0.4.0-beta**)', $t, 'no version bump');
    }
}
