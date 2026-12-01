<?php

/**
 * Update an installed official theme: newer only, verified first, old version kept as a backup.
 *
 * Updating never switches the active stylesheet.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Ext_Installer;
use AP_Theme;
use AP_Theme_Installer;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ExtUpdateThemeTest extends TestCase
{
    use ExtFixtures;

    protected function setUp(): void
    {
        $this->bootAdmin();
        foreach (['class-ap-ext-browse', 'class-ap-ext-download', 'class-ap-ext-installer'] as $f) {
            $path = $this->root . '/ap-includes/' . $f . '.php';
            $this->assertFileExists($path);
            require_once $path;
        }
        AP_Theme::setThemesRootOverride($this->themesRoot);
        AP_Theme::setActiveOverride('agora');
    }

    protected function tearDown(): void
    {
        AP_Theme::setThemesRootOverride(null);
        AP_Theme::setActiveOverride(null);
        $this->shutdownAdmin();
    }

    /**
     * @return array<string, mixed>
     */
    private function catalog(string $version): array
    {
        return [
            'ok' => true,
            'plugins' => [],
            'themes' => [
                $this->throwawayEntry('theme', 'test-theme', $version, 'test-theme-' . $version . '.zip'),
            ],
        ];
    }

    private function transport(string $version): callable
    {
        $entry = $this->throwawayEntry('theme', 'test-theme', $version, 'test-theme-' . $version . '.zip');

        return $this->serveFiles([
            $entry['download_url'] => 'test-theme-' . $version . '.zip',
            $entry['signature_url'] => 'test-theme-' . $version . '.zip.minisig',
        ]);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function opts(array $extra = []): array
    {
        return $extra + [
            'content_dir' => $this->contentDir,
            'tmp_dir' => $this->work . '/tmp',
            'pub_key' => $this->testPub(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function location(): array
    {
        return ['themes_root' => $this->themesRoot, 'content_dir' => $this->contentDir];
    }

    private function style(string $folder = 'test-theme'): string
    {
        return (string) file_get_contents($this->themesRoot . '/' . $folder . '/style.css');
    }

    private function assertTmpEmpty(): void
    {
        $left = array_values(array_diff(scandir($this->work . '/tmp') ?: [], ['.', '..']));
        $this->assertSame([], $left);
    }

    public function testNewerCatalogVersionReplacesTheInstalledThemeAndKeepsABackup(): void
    {
        $this->writeTheme('test-theme', '1.0.0');
        $r = AP_Ext_Installer::update(
            'theme',
            'test-theme',
            $this->catalog('1.1.0'),
            $this->transport('1.1.0'),
            $this->opts()
        );
        $this->assertTrue($r['ok'], $r['code']);
        $this->assertSame('updated', $r['code']);
        $this->assertSame('test-theme', $r['slug']);
        $this->assertSame('1.1.0', $r['version']);
        $this->assertSame('1.0.0', $r['previous_version']);
        $this->assertNotSame('', $r['backup_path']);
        $this->assertDirectoryExists($r['backup_path']);
        $this->assertFalse($r['activated']);
        $this->assertStringContainsString('1.1.0', $this->style());
        $this->assertTmpEmpty();

        $back = AP_Theme_Installer::restorePrevious('test-theme', $this->location());
        $this->assertTrue($back['ok'], implode('; ', $back['errors']));
        $this->assertSame('1.0.0', $back['version']);
        $this->assertStringContainsString('1.0.0', $this->style());
    }

    public function testRefusalsMakeNoDownloadAndChangeNothing(): void
    {
        $transport = $this->transport('1.1.0');
        $catalog = $this->catalog('1.1.0');
        $none = AP_Ext_Installer::update('theme', 'test-theme', $catalog, $transport, $this->opts());
        $this->assertSame('not_installed', $none['code']);
        $this->assertFalse($none['ok']);

        $this->writeTheme('test-theme', '1.1.0');
        $same = AP_Ext_Installer::update('theme', 'test-theme', $catalog, $transport, $this->opts());
        $this->assertSame('not_newer', $same['code'], 'same version');
        $this->rrmdir($this->themesRoot . '/test-theme');

        $this->writeTheme('test-theme', '9.0.0');
        $newer = AP_Ext_Installer::update('theme', 'test-theme', $catalog, $transport, $this->opts());
        $this->assertSame('not_newer', $newer['code'], 'a downgrade is never offered');
        $this->rrmdir($this->themesRoot . '/test-theme');

        $this->writeTheme('test-theme', '1.0.0');
        $old = AP_Ext_Installer::update(
            'theme',
            'test-theme',
            $catalog,
            $transport,
            $this->opts(['ap_version' => '0.3.0-beta'])
        );
        $this->assertSame('incompatible', $old['code']);
        $missing = AP_Ext_Installer::update('theme', 'nope', $catalog, $transport, $this->opts());
        $this->assertSame('not_in_catalog', $missing['code']);
        $bogus = AP_Ext_Installer::update('bogus', 'test-theme', $catalog, $transport, $this->opts());
        $this->assertSame('unsupported_type', $bogus['code']);

        $this->assertSame(0, $this->httpCalls);
        $this->assertStringContainsString('1.0.0', $this->style());
    }

    public function testUpToDateCheckRunsInsideTheLock(): void
    {
        $this->writeTheme('test-theme', '1.1.0');
        $fh = fopen($this->contentDir . '/.ap-ext-lock', 'c');
        $this->assertNotFalse($fh);
        $this->assertTrue(flock($fh, LOCK_EX | LOCK_NB));
        try {
            $r = AP_Ext_Installer::update(
                'theme',
                'test-theme',
                $this->catalog('1.1.0'),
                $this->transport('1.1.0'),
                $this->opts()
            );
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        $this->assertSame('busy', $r['code'], 'not_newer is only decided while holding the lock');
        $this->assertSame(0, $this->httpCalls);
        $again = AP_Ext_Installer::update(
            'theme',
            'test-theme',
            $this->catalog('1.1.0'),
            $this->transport('1.1.0'),
            $this->opts()
        );
        $this->assertSame('not_newer', $again['code']);
    }

    public function testFailedVerificationLeavesTheOldVersionUntouched(): void
    {
        $this->writeTheme('test-theme', '1.0.0');
        AP_Theme::setActiveOverride('test-theme');
        $before = $this->style();
        $other = $this->fx . '/test-theme-1.0.0.zip.bin';
        $swap = static function (string $path) use ($other): void {
            file_put_contents($path, (string) file_get_contents($other));
        };
        $r = AP_Ext_Installer::update(
            'theme',
            'test-theme',
            $this->catalog('1.1.0'),
            $this->transport('1.1.0'),
            $this->opts(['after_download' => $swap])
        );
        $this->assertFalse($r['ok']);
        $this->assertSame('sha256_mismatch', $r['code']);
        $this->assertSame($before, $this->style());
        $this->assertSame('test-theme', AP_Theme::getStylesheet($this->db));
        $this->assertDirectoryDoesNotExist($this->contentDir . '/.ap-theme-backups');
        $this->assertTmpEmpty();
    }

    public function testStaleCatalogRefusesUpdateBeforeAnyDownload(): void
    {
        $this->writeTheme('test-theme', '1.0.0');
        $catalog = $this->catalog('1.1.0');
        $catalog['too_old'] = true;
        $r = AP_Ext_Installer::update('theme', 'test-theme', $catalog, $this->transport('1.1.0'), $this->opts());
        $this->assertFalse($r['ok']);
        $this->assertSame('catalog_too_old', $r['code']);
        $this->assertSame(0, $this->httpCalls);
        $this->assertStringContainsString('1.0.0', $this->style());
    }

    public function testUpdatingTheActiveThemeDoesNotSwitchTheStylesheet(): void
    {
        $this->writeTheme('test-theme', '1.0.0');
        AP_Theme::setActiveOverride('test-theme');
        $r = AP_Ext_Installer::update(
            'theme',
            'test-theme',
            $this->catalog('1.1.0'),
            $this->transport('1.1.0'),
            $this->opts()
        );
        $this->assertTrue($r['ok'], $r['code']);
        $this->assertSame('updated', $r['code']);
        $this->assertFalse($r['activated']);
        $this->assertSame('test-theme', AP_Theme::getStylesheet($this->db));
        $this->assertStringContainsString('1.1.0', $this->style());
    }

    public function testReservedThemeNameIsRefusedBeforeAnyDownload(): void
    {
        $catalog = $this->catalog('1.0.0');
        $catalog['themes'][0]['slug'] = 'agora';
        $r = AP_Ext_Installer::update('theme', 'agora', $catalog, $this->transport('1.0.0'), $this->opts());
        $this->assertSame('protected_slug', $r['code']);
        $this->assertSame(0, $this->httpCalls);
    }

    public function testMixedCaseThemeFolderIsUpdatedInPlace(): void
    {
        $this->writeTheme('Test-Theme', '1.0.0');
        $r = AP_Ext_Installer::update(
            'theme',
            'test-theme',
            $this->catalog('1.1.0'),
            $this->transport('1.1.0'),
            $this->opts()
        );
        $this->assertTrue($r['ok'], $r['code']);
        $this->assertSame('updated', $r['code']);
        $names = array_values(array_diff(scandir($this->themesRoot) ?: [], ['.', '..']));
        $this->assertSame(['Test-Theme'], $names);
        $this->assertDirectoryDoesNotExist($this->themesRoot . '/test-theme');
        $this->assertStringContainsString('1.1.0', $this->style('Test-Theme'));
    }
}
