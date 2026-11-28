<?php

/**
 * Update an installed official plugin: newer only, verified first, old version kept as a backup.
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

final class ExtUpdatePluginTest extends TestCase
{
    use ExtFixtures;

    /** @var array<string, mixed> */
    private array $catalog = [];

    protected function setUp(): void
    {
        $this->bootAdmin();
        foreach (['class-ap-ext-browse', 'class-ap-ext-download', 'class-ap-ext-installer'] as $f) {
            $path = $this->root . '/ap-includes/' . $f . '.php';
            $this->assertFileExists($path);
            require_once $path;
        }
        $this->assertTrue(method_exists('AP_Ext_Installer', 'update'), 'AP_Ext_Installer::update() must exist');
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

    private function transport(string $zip = ''): callable
    {
        $entry = AP_Ext_Catalog::find($this->catalog, 'plugin', 'ap-buttons') ?? [];

        return $this->serveFiles($this->realReleaseMap($entry, $zip));
    }

    private function mainFile(): string
    {
        return $this->pluginsRoot . '/ap-buttons/ap-buttons.php';
    }

    public function testNewerCatalogVersionReplacesTheInstalledOneAndKeepsABackup(): void
    {
        $this->writePlugin('ap-buttons', '0.0.9');
        $r = AP_Ext_Installer::update('plugin', 'ap-buttons', $this->catalog, $this->transport(), $this->opts());
        $this->assertTrue($r['ok'], $r['code']);
        $this->assertSame('updated', $r['code']);
        $this->assertSame('ap-buttons', $r['slug']);
        $this->assertSame('0.1.0', $r['version']);
        $this->assertSame('0.0.9', $r['previous_version']);
        $this->assertNotSame('', $r['backup_path']);
        $this->assertDirectoryExists($r['backup_path']);
        $this->assertStringContainsString('0.1.0', (string) file_get_contents($this->mainFile()));
        $this->assertSame([], array_values(array_diff(scandir($this->work . '/tmp') ?: [], ['.', '..'])));

        $back = AP_Plugin_Installer::restorePrevious('ap-buttons', $this->opts());
        $this->assertSame('0.0.9', $back->version(), 'the backup is a real, restorable previous version');
    }

    public function testRefusalsMakeNoDownloadAndChangeNothing(): void
    {
        $transport = $this->transport();
        $none = AP_Ext_Installer::update('plugin', 'ap-buttons', $this->catalog, $transport, $this->opts());
        $this->assertSame('not_installed', $none['code']);
        $this->assertFalse($none['ok']);

        $this->writePlugin('ap-buttons', '0.1.0');
        $same = AP_Ext_Installer::update('plugin', 'ap-buttons', $this->catalog, $transport, $this->opts());
        $this->assertSame('not_newer', $same['code'], 'same version');
        $this->rrmdir($this->pluginsRoot . '/ap-buttons');

        $this->writePlugin('ap-buttons', '9.0.0');
        $newer = AP_Ext_Installer::update('plugin', 'ap-buttons', $this->catalog, $transport, $this->opts());
        $this->assertSame('not_newer', $newer['code'], 'a downgrade is never offered');
        $this->rrmdir($this->pluginsRoot . '/ap-buttons');

        $this->writePlugin('ap-buttons', '0.0.9');
        $old = AP_Ext_Installer::update('plugin', 'ap-buttons', $this->catalog, $transport, $this->opts(['ap_version' => '0.3.0-beta']));
        $this->assertSame('incompatible', $old['code']);
        $missing = AP_Ext_Installer::update('plugin', 'ap-nope', $this->catalog, $transport, $this->opts());
        $this->assertSame('not_in_catalog', $missing['code']);
        $bogus = AP_Ext_Installer::update('bogus', 'ap-buttons', $this->catalog, $transport, $this->opts());
        $this->assertSame('unsupported_type', $bogus['code']);

        $this->assertSame(0, $this->httpCalls);
        $this->assertStringContainsString('0.0.9', (string) file_get_contents($this->mainFile()));
    }

    public function testUpToDateCheckRunsInsideTheLock(): void
    {
        $this->writePlugin('ap-buttons', '0.1.0');
        $fh = fopen($this->contentDir . '/.ap-ext-lock', 'c');
        $this->assertNotFalse($fh);
        $this->assertTrue(flock($fh, LOCK_EX | LOCK_NB));
        try {
            $r = AP_Ext_Installer::update('plugin', 'ap-buttons', $this->catalog, $this->transport(), $this->opts());
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        $this->assertSame('busy', $r['code'], 'not_newer is only decided while holding the lock');
        $this->assertSame(0, $this->httpCalls);
        $again = AP_Ext_Installer::update('plugin', 'ap-buttons', $this->catalog, $this->transport(), $this->opts());
        $this->assertSame('not_newer', $again['code']);
    }

    public function testFailedVerificationLeavesTheOldVersionUntouched(): void
    {
        $this->writePlugin('ap-buttons', '0.0.9');
        $before = (string) file_get_contents($this->mainFile());
        $r = AP_Ext_Installer::update('plugin', 'ap-buttons', $this->catalog, $this->transport('ap-buttons-0.1.0-tampered.zip'), $this->opts());
        $this->assertFalse($r['ok']);
        $this->assertSame('sha256_mismatch', $r['code']);
        $this->assertSame($before, (string) file_get_contents($this->mainFile()));
        $this->assertDirectoryDoesNotExist($this->contentDir . '/.ap-plugin-backups');
        $this->assertSame([], array_values(array_diff(scandir($this->work . '/tmp') ?: [], ['.', '..'])));
    }

    public function testStaleCatalogRefusesUpdateBeforeAnyDownload(): void
    {
        $this->writePlugin('ap-buttons', '0.0.9');
        $catalog = $this->catalog;
        $catalog['too_old'] = true;
        $r = AP_Ext_Installer::update('plugin', 'ap-buttons', $catalog, $this->transport(), $this->opts());
        $this->assertFalse($r['ok']);
        $this->assertSame('catalog_too_old', $r['code']);
        $this->assertSame(0, $this->httpCalls);
        $this->assertStringContainsString('0.0.9', (string) file_get_contents($this->mainFile()));
    }
}
