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

    private function noBackups(): bool
    {
        return glob($this->themesRoot . '/.ap-ext-backup-*') === [];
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

    public function testNewerVersionUpdatesAndTheOldFolderIsKeptAsAHiddenBackup(): void
    {
        $this->writeTheme('test-theme', '1.0.0');
        $r = AP_Ext_Installer::update('theme', 'test-theme', $this->catalog('1.1.0'), $this->transport('1.1.0'), $this->opts());
        $this->assertTrue($r['ok'], $r['code']);
        $this->assertSame('updated', $r['code']);
        $this->assertSame('1.1.0', $r['version']);
        $this->assertSame('1.0.0', $r['previous_version']);
        $this->assertStringContainsString('1.1.0', $this->style());
        $this->assertNotSame('', $r['backup_path']);
        $this->assertDirectoryExists($r['backup_path']);
        $this->assertStringStartsWith($this->themesRoot . '/.ap-ext-backup-test-theme-', $r['backup_path']);
        $this->assertStringContainsString('1.0.0', (string) file_get_contents($r['backup_path'] . '/style.css'));
        $this->assertCount(1, AP_Theme::listThemes());
    }

    public function testUpdateRefusalsAndFailedVerificationLeaveTheThemeAlone(): void
    {
        $none = AP_Ext_Installer::update('theme', 'test-theme', $this->catalog('1.1.0'), $this->transport('1.1.0'), $this->opts());
        $this->assertSame('not_installed', $none['code']);

        $this->writeTheme('test-theme', '1.1.0');
        $same = AP_Ext_Installer::update('theme', 'test-theme', $this->catalog('1.1.0'), $this->transport('1.1.0'), $this->opts());
        $this->assertSame('not_newer', $same['code']);
        $this->assertSame(0, $this->httpCalls);
        $this->rrmdir($this->themesRoot . '/test-theme');

        $this->writeTheme('test-theme', '1.0.0');
        $before = $this->style();
        $bad = AP_Ext_Installer::update('theme', 'test-theme', $this->catalog('1.1.0'), $this->transport('1.1.0', '1.0.0'), $this->opts());
        $this->assertFalse($bad['ok']);
        $this->assertContains($bad['code'], ['size_mismatch', 'sha256_mismatch']);
        $this->assertSame($before, $this->style());
        $this->assertTrue($this->noBackups());
        $this->assertSame([], array_values(array_diff(scandir($this->work . '/tmp') ?: [], ['.', '..'])));
    }
}
