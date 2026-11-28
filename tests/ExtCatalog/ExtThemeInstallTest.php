<?php

/**
 * Install and update official themes through the existing theme installer after verification.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Ext_Installer;
use AP_Theme;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ExtThemeInstallTest extends TestCase
{
    use ExtFixtures;

    protected function setUp(): void
    {
        $this->bootAdmin();
        foreach (['class-ap-ext-browse', 'class-ap-ext-download', 'class-ap-ext-installer'] as $f) {
            require_once $this->root . '/ap-includes/' . $f . '.php';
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
        return ['ok' => true, 'plugins' => [], 'themes' => [$this->throwawayEntry('theme', 'test-theme', $version, 'test-theme-' . $version . '.zip')]];
    }

    private function transport(string $version, string $zipVersion = ''): callable
    {
        $entry = $this->throwawayEntry('theme', 'test-theme', $version, 'test-theme-' . $version . '.zip');
        $zip = 'test-theme-' . ($zipVersion !== '' ? $zipVersion : $version) . '.zip';

        return $this->serveFiles([$entry['download_url'] => $zip, $entry['signature_url'] => 'test-theme-' . $version . '.zip.minisig']);
    }

    /**
     * @return array<string, mixed>
     */
    private function opts(array $extra = []): array
    {
        return $extra + ['content_dir' => $this->contentDir, 'tmp_dir' => $this->work . '/tmp', 'pub_key' => $this->testPub()];
    }

    private function style(): string
    {
        return (string) file_get_contents($this->themesRoot . '/test-theme/style.css');
    }

    public function testVerifiedThemeIsInstalledAndNotActivated(): void
    {
        $r = AP_Ext_Installer::install('theme', 'test-theme', $this->catalog('1.0.0'), $this->transport('1.0.0'), $this->opts());
        $this->assertTrue($r['ok'], $r['code']);
        $this->assertSame('installed', $r['code']);
        $this->assertSame('test-theme', $r['slug']);
        $this->assertSame('1.0.0', $r['version']);
        $this->assertFalse($r['activated']);
        $this->assertFileExists($this->themesRoot . '/test-theme/index.php');
        $this->assertSame('agora', AP_Theme::getStylesheet($this->db), 'installing never switches the active theme');
        $this->assertSame([], array_values(array_diff(scandir($this->work . '/tmp') ?: [], ['.', '..'])));
    }

    public function testInstallRefusalsMakeNoDownload(): void
    {
        $this->writeTheme('test-theme', '1.0.0');
        $have = AP_Ext_Installer::install('theme', 'test-theme', $this->catalog('1.0.0'), $this->transport('1.0.0'), $this->opts());
        $this->assertSame('already_installed', $have['code']);
        $old = AP_Ext_Installer::install('theme', 'test-theme', $this->catalog('1.0.0'), $this->transport('1.0.0'), $this->opts(['ap_version' => '0.3.0-beta']));
        $this->assertSame('incompatible', $old['code']);
        $missing = AP_Ext_Installer::install('theme', 'nope', $this->catalog('1.0.0'), $this->transport('1.0.0'), $this->opts());
        $this->assertSame('not_in_catalog', $missing['code']);
        $this->assertSame(0, $this->httpCalls);
    }

    public function testRealKeyIsEnforcedWithoutTheKeyOption(): void
    {
        $r = AP_Ext_Installer::install('theme', 'test-theme', $this->catalog('1.0.0'), $this->transport('1.0.0'), $this->opts(['pub_key' => null]));
        $this->assertFalse($r['ok']);
        $this->assertSame('key_id_mismatch', $r['code']);
        $this->assertDirectoryDoesNotExist($this->themesRoot . '/test-theme');
    }

    public function testThemeUpdatesAreNotSupportedYet(): void
    {
        $this->writeTheme('test-theme', '1.0.0');
        $r = AP_Ext_Installer::update('theme', 'test-theme', $this->catalog('1.1.0'), $this->transport('1.1.0'), $this->opts());
        $this->assertFalse($r['ok']);
        $this->assertSame('unsupported_type', $r['code']);
        $this->assertSame(0, $this->httpCalls);
        $this->assertStringContainsString('1.0.0', $this->style());
    }

    public function testReservedThemeNameIsRefusedBeforeAnyDownload(): void
    {
        $catalog = $this->catalog('1.0.0');
        $catalog['themes'][0]['slug'] = 'agora';
        $r = AP_Ext_Installer::install('theme', 'agora', $catalog, $this->transport('1.0.0'), $this->opts());
        $this->assertSame('protected_slug', $r['code']);
        $this->assertSame(0, $this->httpCalls);
    }

    public function testMixedCaseThemeFolderCountsAsInstalled(): void
    {
        $this->writeTheme('Test-Theme', '1.0.0');
        $r = AP_Ext_Installer::install('theme', 'test-theme', $this->catalog('1.0.0'), $this->transport('1.0.0'), $this->opts());
        $this->assertSame('already_installed', $r['code']);
        $this->assertSame(0, $this->httpCalls);
        $this->assertSame(['Test-Theme'], array_values(array_diff(scandir($this->themesRoot) ?: [], ['.', '..'])));
    }

    public function testZipChangedAfterDownloadIsRefused(): void
    {
        $other = $this->fx . '/test-theme-1.1.0.zip.bin';
        $swap = static function (string $path) use ($other): void {
            file_put_contents($path, (string) file_get_contents($other));
        };
        $r = AP_Ext_Installer::install('theme', 'test-theme', $this->catalog('1.0.0'), $this->transport('1.0.0'), $this->opts(['after_download' => $swap]));
        $this->assertFalse($r['ok']);
        $this->assertSame('sha256_mismatch', $r['code']);
        $this->assertDirectoryDoesNotExist($this->themesRoot . '/test-theme');
        $this->assertSame([], array_values(array_diff(scandir($this->work . '/tmp') ?: [], ['.', '..'])));
    }

    public function testThemeInstallNeverOverwritesAFolderThatAppearsDuringTheDownload(): void
    {
        $themes = $this->themesRoot;
        $appear = static function (string $path) use ($themes): void {
            mkdir($themes . '/test-theme', 0755, true);
            file_put_contents($themes . '/test-theme/keep.txt', 'mine');
        };
        $r = AP_Ext_Installer::install('theme', 'test-theme', $this->catalog('1.0.0'), $this->transport('1.0.0'), $this->opts(['after_download' => $appear]));
        $this->assertFalse($r['ok']);
        $this->assertSame('install_theme_failed', $r['code']);
        $this->assertSame('mine', file_get_contents($themes . '/test-theme/keep.txt'));
        $this->assertFileDoesNotExist($themes . '/test-theme/index.php', 'nothing from the zip was written');
        $this->assertSame([], array_values(array_diff(scandir($this->work . '/tmp') ?: [], ['.', '..'])));
    }

    public function testStaleCatalogRefusesAThemeInstall(): void
    {
        $catalog = $this->catalog('1.0.0');
        $catalog['too_old'] = true;
        $r = AP_Ext_Installer::install('theme', 'test-theme', $catalog, $this->transport('1.0.0'), $this->opts());
        $this->assertSame('catalog_too_old', $r['code']);
        $this->assertSame(0, $this->httpCalls);
    }

    /**
     * @return array{0: array<string, mixed>, 1: callable, 2: array<string, mixed>}
     */
    private function runtimeTheme(string $zipBytes): array
    {
        $signer = $this->newSigner();
        $rel = $this->runtimeRelease('theme', 'rt-theme', '1.0.0', $zipBytes, $signer);
        $catalog = ['ok' => true, 'plugins' => [], 'themes' => [$rel['entry']]];

        return [$catalog, $this->serveBytes($rel['files']), $this->opts(['pub_key' => $signer['pub']])];
    }

    public function testRuntimeSignedValidThemeInstalls(): void
    {
        $zip = $this->makeZip([
            'rt-theme/style.css' => "/*\nTheme Name: Rt Theme\nVersion: 1.0.0\n*/\n",
            'rt-theme/index.php' => "<?php\n",
        ]);
        [$catalog, $transport, $opts] = $this->runtimeTheme($zip);
        $r = AP_Ext_Installer::install('theme', 'rt-theme', $catalog, $transport, $opts);
        $this->assertTrue($r['ok'], $r['code']);
        $this->assertFileExists($this->themesRoot . '/rt-theme/style.css');
    }

    public function testSignedButInvalidThemeLeavesNothingBehind(): void
    {
        $zip = $this->makeZip(['rt-theme/readme.txt' => 'no style.css and no index.php here']);
        [$catalog, $transport, $opts] = $this->runtimeTheme($zip);
        $r = AP_Ext_Installer::install('theme', 'rt-theme', $catalog, $transport, $opts);
        $this->assertFalse($r['ok']);
        $this->assertSame('install_theme_failed', $r['code']);
        $this->assertDirectoryDoesNotExist($this->themesRoot . '/rt-theme');
        $this->assertSame([], array_values(array_diff(scandir($this->themesRoot) ?: [], ['.', '..'])), 'no half-installed or backup folder');
        $this->assertSame([], array_values(array_diff(scandir($this->work . '/tmp') ?: [], ['.', '..'])));
    }

    public function testSignedThemeWithASymlinkEntryIsRefused(): void
    {
        $zip = $this->makeZip(
            ['rt-theme/style.css' => "/*\nTheme Name: Rt Theme\nVersion: 1.0.0\n*/\n", 'rt-theme/index.php' => "<?php\n"],
            ['rt-theme/link' => '/etc/passwd']
        );
        [$catalog, $transport, $opts] = $this->runtimeTheme($zip);
        $r = AP_Ext_Installer::install('theme', 'rt-theme', $catalog, $transport, $opts);
        $this->assertFalse($r['ok']);
        $this->assertSame('install_theme_failed', $r['code']);
        $this->assertDirectoryDoesNotExist($this->themesRoot . '/rt-theme');
    }
}
