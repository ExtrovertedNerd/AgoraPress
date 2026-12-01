<?php

/**
 * Installed Plugins and Themes: update badge links to the catalog card.
 *
 * No update form is rendered on those screens. Must-use plugins, protected
 * agora, a too-old catalog, and users without the install cap get no badge.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Admin;
use AP_Admin_Ext_Browse;
use AP_Ext_Catalog_Store;
use AP_Options;
use AP_Plugin;
use AP_Plugin_Installer;
use AP_Roles;
use AP_Theme;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class AdminExtInstalledUpdateBadgeTest extends TestCase
{
    use ExtFixtures;

    protected function setUp(): void
    {
        $this->bootAdmin();
        AP_Plugin::setPluginsRootOverride($this->pluginsRoot);
        AP_Theme::setThemesRootOverride($this->themesRoot);
        require_once $this->root . '/ap-includes/class-ap-ext-catalog-store.php';
        require_once $this->root . '/ap-includes/class-ap-ext-browse.php';
        require_once $this->root . '/ap-admin/includes/class-ap-admin-ext-browse.php';
    }

    protected function tearDown(): void
    {
        AP_Plugin::setPluginsRootOverride(null);
        AP_Plugin::setMuPluginsRootOverride(null);
        AP_Theme::setThemesRootOverride(null);
        $this->shutdownAdmin();
    }

    public function testInstalledPluginWithANewerOfficialVersionLinksToTheCatalogUpdate(): void
    {
        $this->seedOfficial(time());
        $this->writePlugin('ap-buttons', '0.0.1');
        $this->writePlugin('ap-callouts', '0.1.0');
        $this->writePlugin('ap-gallery', '9.0.0');
        $this->writePlugin('local-notes', '1.0.0');
        $adminId = $this->createUser('badgeadmin', 'administrator');

        $file = 'ap-buttons/ap-buttons.php';
        $this->assertSame('ap-buttons', AP_Plugin_Installer::slugFromBasename($file));
        $html = AP_Admin_Ext_Browse::updateBadge(
            'plugin',
            AP_Plugin_Installer::slugFromBasename($file),
            $adminId,
            $this->db
        );
        $this->assertUpdateLink($html, 'plugin-install.php', 'ap-buttons');

        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge('plugin', 'ap-callouts', $adminId, $this->db));
        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge('plugin', 'ap-gallery', $adminId, $this->db));
        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge('plugin', 'local-notes', $adminId, $this->db));
    }

    public function testUserWithoutTheInstallCapGetsNoBadge(): void
    {
        $signer = $this->newSigner();
        $plugin = $this->pluginEntry($signer, 'ap-buttons', '2.0.0');
        $theme = $this->themeEntry($signer, 'cedar', '2.0.0');
        $cat = $this->signedCatalog($signer, '2026-12-01T12:00:00Z', [$plugin], [$theme]);
        $this->seedCache($cat['json'], $cat['sig'], time());
        $this->writePlugin('ap-buttons', '0.1.0');
        $this->writeTheme('cedar', '1.0.0');

        $this->assertTrue(AP_Roles::addRole('plugin_installer', 'Plugin installer', [
            'install_plugins' => true,
        ], $this->db));
        $this->assertTrue(AP_Roles::addRole('theme_installer', 'Theme installer', [
            'install_themes' => true,
        ], $this->db));

        $pluginsUser = $this->createUser('plugonly', 'plugin_installer');
        $themesUser = $this->createUser('themeonly', 'theme_installer');
        $editorId = $this->createUser('badgeed', 'editor');
        $this->assertTrue(AP_Admin::userCan($pluginsUser, 'install_plugins', null, $this->db));
        $this->assertFalse(AP_Admin::userCan($pluginsUser, 'install_themes', null, $this->db));
        $this->assertTrue(AP_Admin::userCan($themesUser, 'install_themes', null, $this->db));
        $this->assertFalse(AP_Admin::userCan($themesUser, 'install_plugins', null, $this->db));

        $pluginHtml = AP_Admin_Ext_Browse::updateBadge(
            'plugin',
            'ap-buttons',
            $pluginsUser,
            $this->db,
            $signer['pub']
        );
        $this->assertUpdateLink($pluginHtml, 'plugin-install.php', 'ap-buttons');
        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge(
            'theme',
            'cedar',
            $pluginsUser,
            $this->db,
            $signer['pub']
        ));

        $themeHtml = AP_Admin_Ext_Browse::updateBadge(
            'theme',
            'cedar',
            $themesUser,
            $this->db,
            $signer['pub']
        );
        $this->assertUpdateLink($themeHtml, 'theme-install.php', 'cedar');
        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge(
            'plugin',
            'ap-buttons',
            $themesUser,
            $this->db,
            $signer['pub']
        ));

        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge(
            'plugin',
            'ap-buttons',
            $editorId,
            $this->db,
            $signer['pub']
        ));
        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge(
            'theme',
            'cedar',
            $editorId,
            $this->db,
            $signer['pub']
        ));
        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge('plugin', 'ap-buttons', 0, $this->db, $signer['pub']));
    }

    public function testProtectedAgoraGetsNoBadgeWhenTheCatalogIsNewer(): void
    {
        $signer = $this->newSigner();
        $cedar = $this->themeEntry($signer, 'cedar', '2.0.0');
        $agora = $this->themeEntry($signer, 'agora', '2.0.0');
        $pine = $this->themeEntry($signer, 'pine', '1.0.0');
        $cat = $this->signedCatalog($signer, '2026-12-01T12:00:00Z', [], [$cedar, $agora, $pine]);
        $this->seedCache($cat['json'], $cat['sig'], time());
        $this->writeTheme('cedar', '1.0.0');
        $this->writeTheme('agora', '1.0.0');
        $this->writeTheme('pine', '1.0.0');
        $adminId = $this->createUser('themeboss', 'administrator');

        $html = AP_Admin_Ext_Browse::updateBadge('theme', 'cedar', $adminId, $this->db, $signer['pub']);
        $this->assertUpdateLink($html, 'theme-install.php', 'cedar');
        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge('theme', 'agora', $adminId, $this->db, $signer['pub']));
        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge('theme', 'pine', $adminId, $this->db, $signer['pub']));
    }

    public function testTooOldCatalogAndAFailedLoadShowNoBadge(): void
    {
        $this->writePlugin('ap-buttons', '0.0.1');
        $adminId = $this->createUser('oldadmin', 'administrator');
        $tooOld = time() - AP_Ext_Catalog_Store::MAX_STALE_SECONDS - 30;
        $this->seedOfficial($tooOld);
        $this->seedBackoff();
        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge('plugin', 'ap-buttons', $adminId, $this->db));

        AP_Options::delete(AP_Ext_Catalog_Store::OPTION, $this->db);
        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge('plugin', 'ap-buttons', $adminId, $this->db));
    }

    public function testStaleCatalogThatIsNotTooOldStillShowsTheBadge(): void
    {
        $this->writePlugin('ap-buttons', '0.0.1');
        $adminId = $this->createUser('staleadmin', 'administrator');
        $stale = time() - AP_Ext_Catalog_Store::TTL_SECONDS - 30;
        $this->seedOfficial($stale);
        $this->seedBackoff();

        $html = AP_Admin_Ext_Browse::updateBadge('plugin', 'ap-buttons', $adminId, $this->db);
        $this->assertUpdateLink($html, 'plugin-install.php', 'ap-buttons');
    }

    public function testIncompatibleNewerCatalogVersionIsNotBadged(): void
    {
        $signer = $this->newSigner();
        $entry = $this->pluginEntry($signer, 'ap-future', '2.0.0');
        $entry['requires'] = '9.9.0';
        $cat = $this->signedCatalog($signer, '2026-12-01T12:00:00Z', [$entry], []);
        $this->seedCache($cat['json'], $cat['sig'], time());
        $this->writePlugin('ap-future', '1.0.0');
        $adminId = $this->createUser('futureadmin', 'administrator');

        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge(
            'plugin',
            'ap-future',
            $adminId,
            $this->db,
            $signer['pub']
        ));
    }

    public function testMustUsePluginIsNotBadged(): void
    {
        $this->seedOfficial(time());
        $mu = $this->contentDir . '/mu-plugins';
        $this->assertTrue(mkdir($mu, 0700, true));
        AP_Plugin::setMuPluginsRootOverride($mu);
        $header = "<?php\n/**\n * Plugin Name: Buttons\n * Version: 0.0.1\n */\n";
        $this->assertNotFalse(file_put_contents($mu . '/ap-buttons.php', $header));
        $adminId = $this->createUser('muadmin', 'administrator');

        $this->assertSame('ap-buttons', AP_Plugin_Installer::slugFromBasename('ap-buttons.php'));
        $this->assertSame('', AP_Admin_Ext_Browse::updateBadge('plugin', 'ap-buttons', $adminId, $this->db));
    }

    public function testPluginsAndThemesScreensShowTheBadgeWithoutAnUpdateForm(): void
    {
        $plugins = (string) file_get_contents($this->root . '/ap-admin/plugins.php');
        $themes = (string) file_get_contents($this->root . '/ap-admin/themes.php');
        $require = "require_once __DIR__ . '/includes/class-ap-admin-ext-browse.php';";

        $this->assertStringContainsString($require, $plugins);
        $this->assertStringContainsString('AP_Plugin_Installer::slugFromBasename(', $plugins);
        $this->assertSame(1, substr_count($plugins, 'updateBadge('));
        $this->assertStringContainsString("updateBadge(\n                                'plugin',", $plugins);
        $badgeAt = strpos($plugins, 'updateBadge(');
        $statusAt = strpos($plugins, '>Status</th>');
        $muAt = strpos($plugins, 'Must-Use Plugins');
        $this->assertNotFalse($badgeAt);
        $this->assertNotFalse($statusAt);
        $this->assertNotFalse($muAt);
        $this->assertGreaterThan($statusAt, $badgeAt);
        $this->assertLessThan($muAt, $badgeAt);
        $this->assertStringNotContainsString('ap_ext_action', $plugins);

        $this->assertStringContainsString($require, $themes);
        $this->assertSame(1, substr_count($themes, 'updateBadge('));
        $this->assertStringContainsString(
            "updateBadge('theme', (string) \$slug, \$userId, \$db)",
            $themes
        );
        $this->assertStringNotContainsString('ap_ext_action', $themes);
        $this->assertStringNotContainsString("updateBadge('plugin'", $themes);
    }

    private function seedOfficial(int $fetchedAt): void
    {
        $this->seedCache(
            $this->fixtureText('catalog.json'),
            $this->fixtureText('catalog.json.minisig'),
            $fetchedAt
        );
    }

    private function seedCache(string $body, string $sig, int $fetchedAt): void
    {
        $ok = AP_Options::update(AP_Ext_Catalog_Store::OPTION, [
            'fetched_at' => $fetchedAt,
            'body' => $body,
            'minisig' => $sig,
        ], $this->db, 'no');
        $this->assertTrue($ok);
    }

    private function seedBackoff(): void
    {
        $ok = AP_Options::update(AP_Ext_Catalog_Store::ATTEMPT_OPTION, [
            'at' => time() - 5,
            'error' => 'network',
        ], $this->db, 'no');
        $this->assertTrue($ok);
    }

    /**
     * @param array{pub: string, sign: callable(string, string): string} $signer
     * @return array<string, mixed>
     */
    private function pluginEntry(array $signer, string $slug, string $version): array
    {
        $php = "<?php\n/**\n * Plugin Name: " . ucfirst($slug) . "\n * Version: " . $version . "\n */\n";
        $zip = $this->makeZip([$slug . '/' . $slug . '.php' => $php]);
        $made = $this->runtimeRelease('plugin', $slug, $version, $zip, $signer);

        return $made['entry'];
    }

    /**
     * @param array{pub: string, sign: callable(string, string): string} $signer
     * @return array<string, mixed>
     */
    private function themeEntry(array $signer, string $slug, string $version): array
    {
        $css = "/*\nTheme Name: " . ucfirst($slug) . "\nVersion: " . $version . "\n*/\n";
        $zip = $this->makeZip([
            $slug . '/style.css' => $css,
            $slug . '/index.php' => "<?php\n",
        ]);
        $made = $this->runtimeRelease('theme', $slug, $version, $zip, $signer);

        return $made['entry'];
    }

    private function assertUpdateLink(string $html, string $screen, string $slug): void
    {
        $href = $screen . '?s=' . $slug . '#ap-ext-' . $slug;
        $this->assertStringContainsString('class="ap-badge">Update available</span>', $html);
        $this->assertStringContainsString('>View update</a>', $html);
        $this->assertStringContainsString($href, $html);
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('ap_ext_action', $html);
        $this->assertStringNotContainsString('method="post"', $html);
    }
}
