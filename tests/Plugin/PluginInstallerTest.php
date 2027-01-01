<?php

/**
 * Tests for AP_Plugin_Installer — plugin zip upload.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Plugin;

use AP_DB;
use AP_Migrator;
use AP_Options;
use AP_Plugin;
use AP_Plugin_Installer;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZipArchive;

#[CoversClass(AP_Plugin_Installer::class)]
final class PluginInstallerTest extends TestCase
{
    private string $root;

    private string $tempPlugins;

    private string $workDir;

    private AP_DB $db;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/version.php';
        require_once $this->root . '/ap-includes/hooks.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';
        require_once $this->root . '/ap-includes/class-ap-options.php';
        require_once $this->root . '/ap-includes/class-ap-plugin.php';
        require_once $this->root . '/ap-includes/class-ap-plugin-installer.php';
        require_once $this->root . '/ap-includes/functions.php';

        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        AP_Plugin::reset();
        AP_Options::flushCache();

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        (new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath()))->migrate();
        $GLOBALS['apdb'] = $this->db;

        $this->db->insert('options', [
            'option_name' => 'active_plugins',
            'option_value' => '[]',
            'autoload' => 'yes',
        ]);

        $this->tempPlugins = sys_get_temp_dir() . '/ap-plugin-install-dest-' . uniqid('', true);
        $this->workDir = sys_get_temp_dir() . '/ap-plugin-install-work-' . uniqid('', true);
        $this->assertTrue(mkdir($this->tempPlugins, 0700, true));
        $this->assertTrue(mkdir($this->workDir, 0700, true));
        AP_Plugin::setPluginsRootOverride($this->tempPlugins);
    }

    protected function tearDown(): void
    {
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        AP_Plugin::reset();
        AP_Options::flushCache();
        unset($GLOBALS['apdb']);
        $this->removeDir($this->tempPlugins);
        $this->removeDir($this->workDir);
    }

    public function testInstallFolderPluginFromZip(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive not available');
        }

        $zip = $this->buildFolderPluginZip('classic-upload', [
            'Plugin Name: Classic Upload',
            'Description: A test plugin',
            'Version: 1.0.0',
            'Author: Tester',
        ]);

        $result = AP_Plugin_Installer::installFromZip($zip, [
            'plugins_root' => $this->tempPlugins,
        ]);

        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('classic-upload', $result['slug']);
        $this->assertSame('classic-upload/classic-upload.php', $result['plugin']);
        $this->assertTrue($result['is_folder']);
        $this->assertFileExists($this->tempPlugins . '/classic-upload/classic-upload.php');
        $this->assertSame('Classic Upload', $result['headers']['Plugin Name'] ?? '');

        $plugins = AP_Plugin::listPlugins();
        $this->assertArrayHasKey('classic-upload/classic-upload.php', $plugins);

        $activated = AP_Plugin::activate('classic-upload/classic-upload.php', $this->db);
        $this->assertTrue($activated['ok'], implode('; ', $activated['errors']));
        $this->assertTrue(AP_Plugin::isActive('classic-upload/classic-upload.php', $this->db));
    }

    public function testInstallFromZipRejectsSha256MismatchBeforeExtraction(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive not available');
        }

        $zip = $this->buildFolderPluginZip('checksum-plugin', [
            'Plugin Name: Checksum Plugin',
            'Version: 1.0.0',
        ]);
        $before = glob(sys_get_temp_dir() . '/ap-plugin-install-*') ?: [];

        $result = AP_Plugin_Installer::installFromZip($zip, [
            'plugins_root' => $this->tempPlugins,
            'expected_sha256' => str_repeat('ab', 32),
        ]);

        $after = glob(sys_get_temp_dir() . '/ap-plugin-install-*') ?: [];
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('does not match', strtolower(implode(' ', $result['errors'])));
        $this->assertFileDoesNotExist($this->tempPlugins . '/checksum-plugin/checksum-plugin.php');
        $this->assertSame([], array_values(array_diff($after, $before)));
    }

    public function testInstallFromZipAcceptsMatchingSha256(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive not available');
        }

        $zip = $this->buildFolderPluginZip('checksum-ok', [
            'Plugin Name: Checksum Ok',
            'Version: 3.1.0',
        ]);
        $hash = hash_file('sha256', $zip);
        $this->assertIsString($hash);

        $result = AP_Plugin_Installer::installFromZip($zip, [
            'plugins_root' => $this->tempPlugins,
            'expected_sha256' => 'sha256:' . strtoupper($hash),
        ]);

        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('checksum-ok', $result['slug']);
        $this->assertFileExists($this->tempPlugins . '/checksum-ok/checksum-ok.php');
    }

    public function testInstallSingleFilePluginFromZipRoot(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive not available');
        }

        $zipPath = $this->workDir . '/hello.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString(
            'hello.php',
            "<?php\n/**\n * Plugin Name: Hello Flat\n * Version: 0.1\n */\n"
        );
        $zip->close();

        $result = AP_Plugin_Installer::installFromZip($zipPath, [
            'plugins_root' => $this->tempPlugins,
        ]);

        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('hello', $result['slug']);
        $this->assertSame('hello.php', $result['plugin']);
        $this->assertFalse($result['is_folder']);
        $this->assertFileExists($this->tempPlugins . '/hello.php');
    }

    public function testRejectsMissingPluginName(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive not available');
        }

        $src = $this->workDir . '/noname';
        mkdir($src, 0700, true);
        file_put_contents($src . '/noname.php', "<?php\n// no headers\n");

        $zipPath = $this->workDir . '/noname.zip';
        $this->zipDirectory($src, $zipPath, 'noname');

        $result = AP_Plugin_Installer::installFromZip($zipPath, [
            'plugins_root' => $this->tempPlugins,
        ]);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Plugin Name', implode(' ', $result['errors']));
    }

    public function testOverwriteRequiresFlag(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive not available');
        }

        $zip = $this->buildFolderPluginZip('twice-plugin', [
            'Plugin Name: Twice Plugin',
            'Version: 1.0',
        ]);

        $first = AP_Plugin_Installer::installFromZip($zip, [
            'plugins_root' => $this->tempPlugins,
        ]);
        $this->assertTrue($first['ok'], implode('; ', $first['errors']));

        $zip2 = $this->buildFolderPluginZip('twice-plugin', [
            'Plugin Name: Twice Plugin',
            'Version: 2.0',
        ]);
        $second = AP_Plugin_Installer::installFromZip($zip2, [
            'plugins_root' => $this->tempPlugins,
        ]);
        $this->assertFalse($second['ok']);

        $third = AP_Plugin_Installer::installFromZip($zip2, [
            'plugins_root' => $this->tempPlugins,
            'overwrite' => true,
        ]);
        $this->assertTrue($third['ok'], implode('; ', $third['errors']));
        $this->assertTrue($third['overwritten']);
        $this->assertSame('2.0', $third['headers']['Version'] ?? '');
    }

    public function testHandleUploadTestMode(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive not available');
        }

        $zip = $this->buildFolderPluginZip('upload-mode', [
            'Plugin Name: Upload Mode',
            'Version: 1.0',
        ]);

        $result = AP_Plugin_Installer::handleUpload([
            'name' => 'upload-mode.zip',
            'type' => 'application/zip',
            'tmp_name' => $zip,
            'error' => UPLOAD_ERR_NO_FILE,
            'size' => filesize($zip),
        ], [
            'plugins_root' => $this->tempPlugins,
            'test_mode' => true,
        ]);
        $this->assertFalse($result['ok']);

        $result = AP_Plugin_Installer::handleUpload([
            'name' => 'upload-mode.zip',
            'type' => 'application/zip',
            'tmp_name' => $zip,
            'error' => UPLOAD_ERR_OK,
            'size' => (int) filesize($zip),
        ], [
            'plugins_root' => $this->tempPlugins,
            'test_mode' => true,
        ]);
        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertSame('upload-mode', $result['slug']);
    }

    public function testRejectsNonZipExtension(): void
    {
        $txt = $this->workDir . '/not-a-plugin.txt';
        file_put_contents($txt, 'hello');

        $result = AP_Plugin_Installer::handleUpload([
            'name' => 'not-a-plugin.txt',
            'type' => 'text/plain',
            'tmp_name' => $txt,
            'error' => UPLOAD_ERR_OK,
            'size' => 5,
        ], [
            'plugins_root' => $this->tempPlugins,
            'test_mode' => true,
        ]);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('.zip', implode(' ', $result['errors']));
    }

    public function testPathTraversalRejected(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive not available');
        }

        $zipPath = $this->workDir . '/evil.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString(
            'evil/evil.php',
            "<?php\n/**\n * Plugin Name: Evil\n * Version: 1\n */\n"
        );
        $zip->addFromString('../outside.php', "<?php\n// pwned\n");
        $zip->close();

        $result = AP_Plugin_Installer::installFromZip($zipPath, [
            'plugins_root' => $this->tempPlugins,
        ]);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('unsafe', strtolower(implode(' ', $result['errors'])));
    }

    public function testDeletePluginAndProtectActive(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive not available');
        }

        $zip = $this->buildFolderPluginZip('doomed', [
            'Plugin Name: Doomed',
            'Version: 1.0',
        ]);
        $install = AP_Plugin_Installer::installFromZip($zip, [
            'plugins_root' => $this->tempPlugins,
        ]);
        $this->assertTrue($install['ok'], implode('; ', $install['errors']));

        $activated = AP_Plugin::activate('doomed/doomed.php', $this->db);
        $this->assertTrue($activated['ok'], implode('; ', $activated['errors']));
        $delActive = AP_Plugin_Installer::deletePlugin('doomed/doomed.php', $this->db);
        $this->assertFalse($delActive['ok']);

        $deactivated = AP_Plugin::deactivate('doomed/doomed.php', $this->db);
        $this->assertTrue($deactivated['ok'], implode('; ', $deactivated['errors']));
        $del = AP_Plugin_Installer::deletePlugin('doomed/doomed.php', $this->db);
        $this->assertTrue($del['ok'], implode('; ', $del['errors']));
        $this->assertDirectoryDoesNotExist($this->tempPlugins . '/doomed');
    }

    public function testInstallFromZipRejectsThemePackage(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive not available');
        }

        $zipPath = $this->workDir . '/theme.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString(
            'example-theme/style.css',
            "/*\nTheme Name: Example Theme\nVersion: 1.0.0\n*/\n"
        );
        $zip->addFromString('example-theme/index.php', "<?php\n");
        $zip->addFromString(
            'example-theme/functions.php',
            "<?php\n/**\n * Plugin Name: Sneaky\n * Version: 1.0.0\n */\n"
        );
        $zip->close();

        $result = AP_Plugin_Installer::installFromZip($zipPath, [
            'plugins_root' => $this->tempPlugins,
        ]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('theme', strtolower(implode(' ', $result['errors'])));
        $this->assertDirectoryDoesNotExist($this->tempPlugins . '/example-theme');
    }

    public function testInstallFromZipRejectsCorePackage(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive not available');
        }

        $zipPath = $this->workDir . '/core.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('AgoraPress/index.php', "<?php\n");
        $zip->addFromString('AgoraPress/ap-admin/index.php', "<?php\n");
        $zip->addFromString('AgoraPress/ap-includes/version.php', "<?php\ndefine('AP_VERSION', '9.9.9');\n");
        $zip->addFromString(
            'AgoraPress/ap-content/plugins/demo/demo.php',
            "<?php\n/**\n * Plugin Name: Nested\n * Version: 1\n */\n"
        );
        $zip->close();

        $result = AP_Plugin_Installer::installFromZip($zipPath, [
            'plugins_root' => $this->tempPlugins,
        ]);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('core', strtolower(implode(' ', $result['errors'])));
        $this->assertDirectoryDoesNotExist($this->tempPlugins . '/AgoraPress');
        $this->assertDirectoryDoesNotExist($this->tempPlugins . '/demo');
    }

    public function testRejectsDeeplyNestedPlugin(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('ZipArchive not available');
        }

        $zipPath = $this->workDir . '/deep.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString(
            'wrap/nested/deep.php',
            "<?php\n/**\n * Plugin Name: Too Deep\n * Version: 1\n */\n"
        );
        $zip->close();

        $result = AP_Plugin_Installer::installFromZip($zipPath, [
            'plugins_root' => $this->tempPlugins,
        ]);
        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('deeply', strtolower(implode(' ', $result['errors'])));
    }

    public function testProceduralHelpersExist(): void
    {
        $this->assertTrue(function_exists('ap_install_plugin_from_zip'));
        $this->assertTrue(function_exists('ap_upload_plugin'));
        $this->assertTrue(function_exists('ap_delete_plugin'));
    }

    public function testAdminPluginsScreenHasUploader(): void
    {
        $path = $this->root . '/ap-admin/plugins.php';
        $this->assertFileExists($path);
        $src = (string) file_get_contents($path);
        $this->assertStringContainsString("requireCapability('activate_plugins')", $src);
        $this->assertStringContainsString('AP_Admin_Plugin_Upload::handle', $src);
        $this->assertStringContainsString('AP_Admin_Plugin_Upload::render', $src);
        $this->assertStringContainsString('install_plugins', $src);
        $this->assertStringContainsString('plugin-upload', $src);
        $this->assertStringNotContainsString('handleUpload', $src);

        $form = (string) file_get_contents(
            $this->root . '/ap-admin/includes/class-ap-admin-plugin-upload.php'
        );
        $this->assertStringContainsString('AP_Plugin_Installer::install', $form);
        $this->assertStringContainsString('plugin-upload', $form);
        $this->assertStringContainsString('pluginzip', $form);
        $this->assertStringContainsString('Upload plugin (.zip)', $form);
        $this->assertStringContainsString('method="post"', $form);
        $this->assertStringContainsString('enctype="multipart/form-data"', $form);
    }

    /**
     * @param list<string> $headerLines
     */
    private function buildFolderPluginZip(string $slug, array $headerLines): string
    {
        $dir = $this->workDir . '/' . $slug;
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $php = "<?php\n/**\n * " . implode("\n * ", $headerLines) . "\n */\n";
        file_put_contents($dir . '/' . $slug . '.php', $php);
        file_put_contents($dir . '/readme.txt', "Test plugin {$slug}\n");

        $zipPath = $this->workDir . '/' . $slug . '.zip';
        $this->zipDirectory($dir, $zipPath, $slug);

        return $zipPath;
    }

    private function zipDirectory(string $sourceDir, string $zipPath, string $rootName): void
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($sourceDir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile()) {
                continue;
            }
            $full = $file->getPathname();
            $rel = ltrim(str_replace('\\', '/', substr($full, strlen($sourceDir))), '/');
            $zip->addFile($full, $rootName . '/' . $rel);
        }
        $zip->close();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($dir);
    }

    public function testLegacyUploadLimitIs40MiBAndLargerZipIsRefused(): void
    {
        $this->assertSame(40 * 1024 * 1024, AP_Plugin_Installer::DEFAULT_MAX_BYTES);

        $zipPath = $this->workDir . '/too-large.zip';
        $fh = fopen($zipPath, 'wb');
        $this->assertNotFalse($fh);
        ftruncate($fh, AP_Plugin_Installer::DEFAULT_MAX_BYTES + 1);
        fclose($fh);
        clearstatcache(true, $zipPath);
        $this->assertSame(41943041, filesize($zipPath));

        // PHP does not allow changing these upload limits at runtime, so run
        // the installer in a new PHP process with both limits above 40 MiB.
        $code = <<<'PHP'
require $argv[1] . '/ap-includes/class-ap-plugin-installer.php';
$result = AP_Plugin_Installer::installFromZip($argv[2], ['plugins_root' => $argv[3]]);
echo json_encode([
    'upload_max_filesize' => ini_get('upload_max_filesize'),
    'post_max_size' => ini_get('post_max_size'),
    'max' => AP_Plugin_Installer::maxUploadBytes(),
    'result' => $result,
]);
PHP;
        $cmd = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY !== '' ? PHP_BINARY : 'php',
            '-d',
            'upload_max_filesize=128M',
            '-d',
            'post_max_size=128M',
            '-d',
            'memory_limit=512M',
            '-r',
            $code,
            '--',
            $this->root,
            $zipPath,
            $this->tempPlugins,
        ])) . ' 2>&1';
        $output = [];
        $exit = 0;
        exec($cmd, $output, $exit);
        $this->assertSame(0, $exit, implode("\n", $output));
        $data = json_decode(implode("\n", $output), true);
        $this->assertIsArray($data, implode("\n", $output));
        $this->assertSame('128M', $data['upload_max_filesize']);
        $this->assertSame('128M', $data['post_max_size']);
        $this->assertSame(41943040, $data['max']);
        $result = $data['result'];
        $this->assertFalse($result['ok']);
        $this->assertSame(
            ['Plugin zip exceeds the maximum size of 40 MB.'],
            $result['errors']
        );
        $this->assertSame([], glob($this->tempPlugins . '/*') ?: []);
    }
}
