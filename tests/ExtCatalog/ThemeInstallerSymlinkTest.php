<?php

/**
 * The core theme installer refuses zip entries that are symbolic links, as the plugin installer does.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Theme_Installer;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ThemeInstallerSymlinkTest extends TestCase
{
    use ExtFixtures;

    protected function setUp(): void
    {
        $this->bootAdmin();
    }

    protected function tearDown(): void
    {
        $this->shutdownAdmin();
    }

    private function install(string $zipBytes): array
    {
        $path = $this->work . '/theme.zip';
        file_put_contents($path, $zipBytes);

        return AP_Theme_Installer::installFromZip($path, ['overwrite' => false, 'slug' => 'sym-theme', 'themes_root' => $this->themesRoot]);
    }

    private function files(): array
    {
        return ['sym-theme/style.css' => "/*\nTheme Name: Sym Theme\nVersion: 1.0.0\n*/\n", 'sym-theme/index.php' => "<?php\n"];
    }

    public function testASymlinkEntryIsRefusedAndNothingIsInstalled(): void
    {
        $r = $this->install($this->makeZip($this->files(), ['sym-theme/escape' => '../../../etc/passwd']));
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('symbolic link', implode(' ', $r['errors']));
        $this->assertDirectoryDoesNotExist($this->themesRoot . '/sym-theme');
    }

    public function testAPlainThemeStillInstalls(): void
    {
        $r = $this->install($this->makeZip($this->files()));
        $this->assertTrue($r['ok'], implode(' ', $r['errors']));
        $this->assertFileExists($this->themesRoot . '/sym-theme/style.css');
    }

    public function testRegularFilesWithUnixModesStillInstall(): void
    {
        $path = $this->work . '/modes.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        foreach ($this->files() as $name => $body) {
            $zip->addFromString($name, $body);
            $zip->setExternalAttributesName($name, \ZipArchive::OPSYS_UNIX, 0100644 << 16);
        }
        $zip->close();
        $r = $this->install((string) file_get_contents($path));
        $this->assertTrue($r['ok'], implode(' ', $r['errors']));
    }
}
