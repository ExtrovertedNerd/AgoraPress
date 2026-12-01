<?php

/**
 * Theme overwrite keeps a restorable backup and puts it back when placement fails.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Theme_Installer;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class ThemeInstallerBackupTest extends TestCase
{
    private string $work = '';

    private string $contentDir = '';

    private string $themesRoot = '';

    protected function setUp(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive not available');
        }

        require_once dirname(__DIR__, 2) . '/ap-includes/class-ap-theme-installer.php';

        $this->work = sys_get_temp_dir() . '/ap-theme-backup-' . uniqid('', true);
        $this->contentDir = $this->work . '/content';
        $this->themesRoot = $this->contentDir . '/themes';
        $this->assertTrue(mkdir($this->themesRoot, 0700, true));
    }

    protected function tearDown(): void
    {
        if ($this->work !== '') {
            $this->removeTree($this->work);
        }
    }

    public function testOverwriteKeepsARestorableBackup(): void
    {
        $slug = 'plain-theme';
        $this->assertNull(AP_Theme_Installer::latestBackup($slug, $this->locationArgs()));

        $first = $this->install($slug, '1.0.0', false);
        $this->assertTrue($first['ok'], implode('; ', $first['errors']));
        $this->assertFalse($first['overwritten']);
        $this->assertSame('', $first['previous_version']);
        $this->assertSame('', $first['backup_path']);
        $this->assertDirectoryDoesNotExist($this->contentDir . '/.ap-theme-backups');

        $second = $this->install($slug, '1.1.0', true);
        $this->assertTrue($second['ok'], implode('; ', $second['errors']));
        $this->assertTrue($second['overwritten']);
        $this->assertSame('1.0.0', $second['previous_version']);
        $this->assertNotSame('', $second['backup_path']);
        $this->assertDirectoryExists($second['backup_path']);
        $this->assertStringContainsString(
            '/.ap-theme-backups/' . $slug . '/',
            str_replace('\\', '/', $second['backup_path'])
        );
        $this->assertMatchesRegularExpression(
            '/\A[0-9]{20}-[a-f0-9]{8}\z/',
            basename($second['backup_path'])
        );
        $this->assertSame('1.1.0', $this->liveVersion($slug));
        $this->assertStringContainsString(
            'Version: 1.0.0',
            (string) file_get_contents($second['backup_path'] . '/' . $slug . '/style.css')
        );

        $deny = $this->contentDir . '/.ap-theme-backups/.htaccess';
        $this->assertFileExists($deny);
        $rules = (string) file_get_contents($deny);
        $this->assertStringContainsString('Require all denied', $rules);
        $this->assertStringContainsString('Deny from all', $rules);

        $latest = AP_Theme_Installer::latestBackup($slug, $this->locationArgs());
        $this->assertIsArray($latest);
        $this->assertSame($slug, $latest['slug']);
        $this->assertSame('1.0.0', $latest['version']);
        $this->assertSame($second['backup_path'], $latest['path']);
        $this->assertSame('1.1.0', $this->liveVersion($slug));

        $restored = AP_Theme_Installer::restorePrevious($slug, $this->locationArgs());
        $this->assertTrue($restored['ok'], implode('; ', $restored['errors']));
        $this->assertSame($slug, $restored['slug']);
        $this->assertSame('1.0.0', $restored['version']);
        $this->assertNotSame('', $restored['backup_path']);
        $this->assertSame([], $restored['errors']);
        $this->assertSame('1.0.0', $this->liveVersion($slug));
        $this->assertStringContainsString(
            'Version: 1.1.0',
            (string) file_get_contents($restored['backup_path'] . '/' . $slug . '/style.css')
        );
    }

    public function testFailedOverwriteRestoresThePreviousTheme(): void
    {
        $slug = 'sample-theme';
        $first = $this->install($slug, '1.0.0', false);
        $this->assertTrue($first['ok'], implode('; ', $first['errors']));
        $before = (string) file_get_contents($this->themesRoot . '/' . $slug . '/style.css');

        $second = $this->install($slug, '1.1.0', true, ['after_backup' => true]);
        $this->assertFalse($second['ok']);
        $this->assertNotEmpty($second['errors']);
        $this->assertFalse($second['overwritten']);
        $this->assertSame($before, (string) file_get_contents($this->themesRoot . '/' . $slug . '/style.css'));
        $this->assertSame('1.0.0', $this->liveVersion($slug));
        $this->assertStringNotContainsString('1.1.0', $before);
        $this->assertDoesNotMatchRegularExpression(
            '/1\.1\.0/',
            (string) file_get_contents($this->themesRoot . '/' . $slug . '/style.css')
        );
        $this->assertNull(AP_Theme_Installer::latestBackup($slug, $this->locationArgs()));
        $this->assertSame([], $this->stampDirs($slug));
    }

    public function testOverwriteStillRefusesTheProtectedSlug(): void
    {
        $dest = $this->themesRoot . '/agora';
        $this->assertTrue(mkdir($dest, 0700, true));
        $original = "/*\nTheme Name: Agora\nVersion: 1.2.3\n*/\n/* marker-agora-original */\n";
        file_put_contents($dest . '/style.css', $original);
        file_put_contents($dest . '/index.php', "<?php\n");

        $result = $this->install('agora', '9.9.9', true);
        $this->assertFalse($result['ok']);
        $this->assertFalse($result['overwritten']);
        $this->assertSame('', $result['backup_path']);
        $this->assertSame('', $result['previous_version']);
        $joined = implode(' ', $result['errors']);
        $this->assertStringContainsString('cannot be overwritten', $joined);
        $this->assertSame($original, (string) file_get_contents($dest . '/style.css'));
        $this->assertDirectoryDoesNotExist($this->contentDir . '/.ap-theme-backups');
        $this->assertNull(AP_Theme_Installer::latestBackup('agora', $this->locationArgs()));
    }

    public function testKeepsTheLastFiveBackups(): void
    {
        $slug = 'kept-theme';
        $first = $this->install($slug, '1.0.0', false);
        $this->assertTrue($first['ok'], implode('; ', $first['errors']));

        for ($i = 1; $i <= 6; $i++) {
            $result = $this->install($slug, '1.0.' . $i, true);
            $this->assertTrue($result['ok'], implode('; ', $result['errors']));
            $this->assertSame('1.0.' . ($i - 1), $result['previous_version']);
        }

        $this->assertCount(AP_Theme_Installer::DEFAULT_MAX_BACKUPS, $this->stampDirs($slug));
        $this->assertSame(5, AP_Theme_Installer::DEFAULT_MAX_BACKUPS);
        $latest = AP_Theme_Installer::latestBackup($slug, $this->locationArgs());
        $this->assertIsArray($latest);
        $this->assertSame('1.0.5', $latest['version']);
        $this->assertSame('1.0.6', $this->liveVersion($slug));
        foreach ($this->stampDirs($slug) as $stamp) {
            $css = (string) file_get_contents($stamp . '/' . $slug . '/style.css');
            $this->assertStringNotContainsString("Version: 1.0.0\n", $css);
        }
    }

    public function testContentDirArgumentWins(): void
    {
        $slug = 'placed-theme';
        $themes = $this->work . '/elsewhere/themes';
        $chosen = $this->work . '/chosen';
        $this->assertTrue(mkdir($themes, 0700, true));
        $this->assertTrue(mkdir($chosen, 0700, true));
        $args = ['themes_root' => $themes, 'content_dir' => $chosen];

        $first = AP_Theme_Installer::installFromZip($this->makeZip($slug, '1.0.0'), $args);
        $this->assertTrue($first['ok'], implode('; ', $first['errors']));
        $second = AP_Theme_Installer::installFromZip(
            $this->makeZip($slug, '1.1.0'),
            array_merge($args, ['overwrite' => true])
        );
        $this->assertTrue($second['ok'], implode('; ', $second['errors']));
        $this->assertStringContainsString(
            '/chosen/.ap-theme-backups/' . $slug . '/',
            str_replace('\\', '/', $second['backup_path'])
        );
        $this->assertDirectoryDoesNotExist($this->work . '/elsewhere/.ap-theme-backups');
    }

    public function testOmittedContentDirUsesParentOfThemesRoot(): void
    {
        if (defined('AP_CONTENT_DIR') && is_string(AP_CONTENT_DIR) && AP_CONTENT_DIR !== '') {
            $this->markTestSkipped('AP_CONTENT_DIR is defined in this process.');
        }

        $slug = 'parent-theme';
        $themes = $this->work . '/themes-only/themes';
        $this->assertTrue(mkdir($themes, 0700, true));
        $args = ['themes_root' => $themes, 'slug' => $slug];

        $first = AP_Theme_Installer::installFromZip($this->makeZip($slug, '1.0.0'), $args);
        $this->assertTrue($first['ok'], implode('; ', $first['errors']));
        $second = AP_Theme_Installer::installFromZip(
            $this->makeZip($slug, '1.1.0'),
            array_merge($args, ['overwrite' => true])
        );
        $this->assertTrue($second['ok'], implode('; ', $second['errors']));
        $this->assertStringContainsString(
            '/themes-only/.ap-theme-backups/' . $slug . '/',
            str_replace('\\', '/', $second['backup_path'])
        );
    }

    public function testRestoreOfAMissingThemeWritesNoNewBackup(): void
    {
        $slug = 'gone-theme';
        $first = $this->install($slug, '1.0.0', false);
        $this->assertTrue($first['ok'], implode('; ', $first['errors']));
        $updated = $this->install($slug, '1.1.0', true);
        $this->assertTrue($updated['ok'], implode('; ', $updated['errors']));
        $oldBackup = $updated['backup_path'];

        $this->removeTree($this->themesRoot . '/' . $slug);
        $restored = AP_Theme_Installer::restorePrevious($slug, $this->locationArgs());
        $this->assertTrue($restored['ok'], implode('; ', $restored['errors']));
        $this->assertSame('1.0.0', $restored['version']);
        $this->assertSame('', $restored['backup_path']);
        $this->assertSame('1.0.0', $this->liveVersion($slug));
        $this->assertNull(AP_Theme_Installer::latestBackup($slug, $this->locationArgs()));
        $this->assertDirectoryDoesNotExist($oldBackup);
    }

    public function testFailedRestorePutsTheInstalledThemeBack(): void
    {
        $slug = 'stuck-theme';
        $first = $this->install($slug, '1.0.0', false);
        $this->assertTrue($first['ok'], implode('; ', $first['errors']));
        $updated = $this->install($slug, '1.1.0', true);
        $this->assertTrue($updated['ok'], implode('; ', $updated['errors']));
        $before = (string) file_get_contents($this->themesRoot . '/' . $slug . '/style.css');

        $restored = AP_Theme_Installer::restorePrevious($slug, array_merge(
            $this->locationArgs(),
            ['after_backup' => true]
        ));
        $this->assertFalse($restored['ok']);
        $this->assertNotEmpty($restored['errors']);
        $this->assertSame('', $restored['backup_path']);
        $this->assertSame($before, (string) file_get_contents($this->themesRoot . '/' . $slug . '/style.css'));
        $this->assertSame('1.1.0', $this->liveVersion($slug));
        $latest = AP_Theme_Installer::latestBackup($slug, $this->locationArgs());
        $this->assertIsArray($latest);
        $this->assertSame('1.0.0', $latest['version']);
        $this->assertCount(1, $this->stampDirs($slug));
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function install(string $slug, string $version, bool $overwrite, array $extra = []): array
    {
        $args = array_merge($this->locationArgs(), [
            'slug' => $slug,
            'overwrite' => $overwrite,
        ], $extra);

        return AP_Theme_Installer::installFromZip($this->makeZip($slug, $version), $args);
    }

    /**
     * @return array{themes_root: string, content_dir: string}
     */
    private function locationArgs(): array
    {
        return [
            'themes_root' => $this->themesRoot,
            'content_dir' => $this->contentDir,
        ];
    }

    private function makeZip(string $slug, string $version): string
    {
        $path = $this->work . '/' . $slug . '-' . $version . '-' . bin2hex(random_bytes(3)) . '.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $css = "/*\nTheme Name: " . $slug . "\nVersion: " . $version . "\n*/\n";
        $zip->addFromString($slug . '/style.css', $css);
        $zip->addFromString($slug . '/index.php', "<?php\n");
        $zip->close();

        return $path;
    }

    private function liveVersion(string $slug): string
    {
        $css = (string) file_get_contents($this->themesRoot . '/' . $slug . '/style.css');
        $this->assertSame(1, preg_match('/^Version:\s*(.+)$/m', $css, $matches));

        return trim((string) $matches[1]);
    }

    /**
     * @return list<string>
     */
    private function stampDirs(string $slug): array
    {
        $slugDir = $this->contentDir . '/.ap-theme-backups/' . $slug;
        if (!is_dir($slugDir)) {
            return [];
        }
        $found = [];
        foreach (scandir($slugDir) ?: [] as $entry) {
            if (preg_match('/\A[0-9]{20}-[a-f0-9]{8}\z/', $entry) !== 1) {
                continue;
            }
            $path = $slugDir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $found[] = $path;
            }
        }
        sort($found);

        return $found;
    }

    private function removeTree(string $dir): void
    {
        if (is_link($dir) || !is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
