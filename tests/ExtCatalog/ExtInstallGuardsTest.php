<?php

/**
 * Install guards: stale catalog, zip changed after download, staging folder, lock, mixed-case folders.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Ext_Catalog;
use AP_Ext_Installer;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ExtInstallGuardsTest extends TestCase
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

    private function transport(): callable
    {
        return $this->serveFiles($this->realReleaseMap(AP_Ext_Catalog::find($this->catalog, 'plugin', 'ap-buttons') ?? []));
    }

    public function testStaleCatalogRefusesInstallBeforeAnyDownload(): void
    {
        $catalog = $this->catalog;
        $catalog['too_old'] = true;
        $r = AP_Ext_Installer::install('plugin', 'ap-buttons', $catalog, $this->transport(), $this->opts());
        $this->assertFalse($r['ok']);
        $this->assertSame('catalog_too_old', $r['code']);
        $this->assertSame(0, $this->httpCalls);
        $this->assertDirectoryDoesNotExist($this->pluginsRoot . '/ap-buttons');
    }

    public function testCatalogThatIsNotTooOldStillInstalls(): void
    {
        $catalog = $this->catalog;
        $catalog['too_old'] = false;
        $r = AP_Ext_Installer::install('plugin', 'ap-buttons', $catalog, $this->transport(), $this->opts());
        $this->assertTrue($r['ok'], $r['code']);
    }

    public function testZipChangedAfterDownloadIsRefusedByTheExpectedHash(): void
    {
        $tampered = $this->fx . '/ap-buttons-0.1.0-tampered.zip.bin';
        $swap = static function (string $path) use ($tampered): void {
            file_put_contents($path, (string) file_get_contents($tampered));
        };
        $r = AP_Ext_Installer::install('plugin', 'ap-buttons', $this->catalog, $this->transport(), $this->opts(['after_download' => $swap]));
        $this->assertFalse($r['ok']);
        $this->assertSame('install_sha256_mismatch', $r['code']);
        $this->assertDirectoryDoesNotExist($this->pluginsRoot . '/ap-buttons');
        $this->assertSame([], array_values(array_diff(scandir($this->work . '/tmp') ?: [], ['.', '..'])));
    }

    public function testDefaultStagingFolderIsPrivateAndInsideTheContentDir(): void
    {
        $seen = [];
        $spy = function (string $path) use (&$seen): void {
            $seen['path'] = $path;
            $seen['dir_mode'] = fileperms(dirname($path)) & 0777;
            $seen['file_mode'] = fileperms($path) & 0777;
        };
        $opts = ['plugins_root' => $this->pluginsRoot, 'content_dir' => $this->contentDir, 'after_download' => $spy];
        $r = AP_Ext_Installer::install('plugin', 'ap-buttons', $this->catalog, $this->transport(), $opts);
        $this->assertTrue($r['ok'], $r['code']);
        $this->assertSame($this->contentDir . '/.ap-ext-staging', dirname($seen['path']));
        $this->assertSame(0700, $seen['dir_mode']);
        $this->assertSame(0600, $seen['file_mode']);
        $this->assertFileDoesNotExist($seen['path']);
    }

    public function testASecondInstallWhileOneIsRunningIsToldToWait(): void
    {
        $this->assertDirectoryExists($this->contentDir);
        $fh = fopen($this->contentDir . '/.ap-ext-lock', 'c');
        $this->assertNotFalse($fh);
        $this->assertTrue(flock($fh, LOCK_EX | LOCK_NB));
        try {
            $r = AP_Ext_Installer::install('plugin', 'ap-buttons', $this->catalog, $this->transport(), $this->opts());
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        $this->assertSame('busy', $r['code']);
        $this->assertSame(0, $this->httpCalls);
        $this->assertDirectoryDoesNotExist($this->pluginsRoot . '/ap-buttons');

        $again = AP_Ext_Installer::install('plugin', 'ap-buttons', $this->catalog, $this->transport(), $this->opts());
        $this->assertTrue($again['ok'], $again['code']);
    }

    public function testMixedCaseInstalledFolderCountsAsInstalled(): void
    {
        $this->writePlugin('AP-Buttons', '0.0.1');
        $r = AP_Ext_Installer::install('plugin', 'ap-buttons', $this->catalog, $this->transport(), $this->opts());
        $this->assertFalse($r['ok']);
        $this->assertSame('already_installed', $r['code']);
        $this->assertSame(0, $this->httpCalls);
        $this->assertSame(['AP-Buttons'], array_values(array_diff(scandir($this->pluginsRoot) ?: [], ['.', '..'])));
    }
}
