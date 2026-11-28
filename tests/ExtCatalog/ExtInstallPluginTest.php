<?php

/**
 * Install an official plugin through the existing installer, only after the download verified.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Ext_Catalog;
use AP_Ext_Installer;
use AP_Plugin_Installer;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ExtInstallPluginTest extends TestCase
{
    use ExtFixtures;

    /** @var array<string, mixed> */
    private array $catalog = [];

    protected function setUp(): void
    {
        $this->bootAdmin();
        $path = $this->root . '/ap-includes/class-ap-ext-installer.php';
        $this->assertFileExists($path, 'ap-includes/class-ap-ext-installer.php must exist');
        require_once $this->root . '/ap-includes/class-ap-ext-browse.php';
        require_once $this->root . '/ap-includes/class-ap-ext-download.php';
        require_once $path;
        $this->catalog = $this->realCatalog();
    }

    protected function tearDown(): void
    {
        $this->shutdownAdmin();
    }

    /**
     * @return array<string, mixed>
     */
    private function opts(array $extra = []): array
    {
        return $extra + ['plugins_root' => $this->pluginsRoot, 'content_dir' => $this->contentDir, 'tmp_dir' => $this->work . '/tmp'];
    }

    private function entry(): array
    {
        return AP_Ext_Catalog::find($this->catalog, 'plugin', 'ap-buttons') ?? [];
    }

    private function tmpFiles(): array
    {
        return array_values(array_diff(scandir($this->work . '/tmp') ?: [], ['.', '..']));
    }

    public function testVerifiedPluginIsInstalledButNotActivated(): void
    {
        $r = AP_Ext_Installer::install('plugin', 'ap-buttons', $this->catalog, $this->serveFiles($this->realReleaseMap($this->entry())), $this->opts());
        $this->assertTrue($r['ok'], $r['code']);
        $this->assertSame('installed', $r['code']);
        $this->assertSame('ap-buttons', $r['slug']);
        $this->assertSame('0.1.0', $r['version']);
        $this->assertSame('', $r['previous_version']);
        $this->assertFalse($r['activated']);
        $this->assertFileExists($this->pluginsRoot . '/ap-buttons/ap-buttons.php');
        $rows = AP_Plugin_Installer::listInstalled(['plugins_root' => $this->pluginsRoot]);
        $this->assertSame('ap-buttons', $rows[0]['slug']);
        $this->assertFalse($rows[0]['active']);
        $this->assertSame([], $this->tmpFiles(), 'the downloaded zip is removed');
        $this->assertSame(2, $this->httpCalls);
    }

    public function testTamperedDownloadInstallsNothing(): void
    {
        $map = $this->realReleaseMap($this->entry(), 'ap-buttons-0.1.0-tampered.zip');
        $r = AP_Ext_Installer::install('plugin', 'ap-buttons', $this->catalog, $this->serveFiles($map), $this->opts());
        $this->assertFalse($r['ok']);
        $this->assertSame('sha256_mismatch', $r['code']);
        $this->assertDirectoryDoesNotExist($this->pluginsRoot . '/ap-buttons');
        $this->assertSame([], $this->tmpFiles());
    }

    public function testBadSignatureInstallsNothing(): void
    {
        $catalog = $this->catalog;
        $catalog['plugins'][0]['sha256'] = hash_file('sha256', $this->fx . '/ap-buttons-0.1.0-tampered.zip.bin');
        $map = $this->realReleaseMap($this->entry(), 'ap-buttons-0.1.0-tampered.zip');
        $r = AP_Ext_Installer::install('plugin', 'ap-buttons', $catalog, $this->serveFiles($map), $this->opts());
        $this->assertSame('bad_signature', $r['code']);
        $this->assertDirectoryDoesNotExist($this->pluginsRoot . '/ap-buttons');
        $this->assertSame([], $this->tmpFiles());
    }

    public function testRefusalsHappenBeforeAnyDownload(): void
    {
        $transport = $this->serveFiles($this->realReleaseMap($this->entry()));
        $missing = AP_Ext_Installer::install('plugin', 'ap-nope', $this->catalog, $transport, $this->opts());
        $this->assertSame('not_in_catalog', $missing['code']);
        $bogus = AP_Ext_Installer::install('bogus', 'ap-buttons', $this->catalog, $transport, $this->opts());
        $this->assertSame('unsupported_type', $bogus['code']);
        $old = AP_Ext_Installer::install('plugin', 'ap-buttons', $this->catalog, $transport, $this->opts(['ap_version' => '0.3.0-beta']));
        $this->assertSame('incompatible', $old['code']);
        $this->assertFalse($old['ok']);

        $this->writePlugin('ap-buttons', '0.0.1');
        $before = (string) file_get_contents($this->pluginsRoot . '/ap-buttons/ap-buttons.php');
        $have = AP_Ext_Installer::install('plugin', 'ap-buttons', $this->catalog, $transport, $this->opts());
        $this->assertSame('already_installed', $have['code']);
        $this->assertSame($before, (string) file_get_contents($this->pluginsRoot . '/ap-buttons/ap-buttons.php'));
        $this->assertSame(0, $this->httpCalls);
    }

    public function testInstallerRejectionIsPrefixedAndCleansUp(): void
    {
        $entry = $this->throwawayEntry('plugin', 'test-theme', '1.0.0', 'test-theme-1.0.0.zip');
        $catalog = ['ok' => true, 'plugins' => [$entry], 'themes' => []];
        $map = [$entry['download_url'] => 'test-theme-1.0.0.zip', $entry['signature_url'] => 'test-theme-1.0.0.zip.minisig'];
        $r = AP_Ext_Installer::install('plugin', 'test-theme', $catalog, $this->serveFiles($map), $this->opts(['pub_key' => $this->testPub()]));
        $this->assertFalse($r['ok']);
        $this->assertSame('install_theme_package', $r['code'], 'a verified zip the plugin installer refuses');
        $this->assertSame([], $this->tmpFiles());
        $this->assertSame([], array_values(array_diff(scandir($this->pluginsRoot) ?: [], ['.', '..'])));
    }
}
