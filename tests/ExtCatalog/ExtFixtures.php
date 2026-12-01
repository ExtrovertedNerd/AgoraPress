<?php

/**
 * Shared Hand-owned test helpers for the extension catalog tests (not a test itself).
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_DB;
use AP_Ext_Catalog;
use AP_Migrator;
use AP_Options;
use AP_Roles;
use AP_User;
use PDO;

trait ExtFixtures
{
    private string $root;

    private string $fx;

    private AP_DB $db;

    private string $work = '';

    private string $pluginsRoot = '';

    private string $themesRoot = '';

    private string $contentDir = '';

    private function bootAdmin(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->fx = $this->root . '/tests/ExtCatalog/fixtures';
        foreach (
            ['version', 'class-ap-db', 'class-ap-migrator', 'class-ap-options', 'class-ap-user',
            'class-ap-session', 'class-ap-roles', 'class-ap-nonce', 'class-ap-plugin', 'class-ap-theme',
            'class-ap-plugin-install-result', 'class-ap-plugin-installer', 'class-ap-theme-installer',
            'functions', 'hooks', 'class-ap-minisign', 'class-ap-ext-http', 'class-ap-ext-catalog'] as $f
        ) {
            require_once $this->root . '/ap-includes/' . $f . '.php';
        }
        require_once $this->root . '/ap-admin/includes/class-ap-admin.php';
        foreach (
            ['AP_NONCE_KEY' => 'test-nonce-key-', 'AP_NONCE_SALT' => 'test-nonce-salt-',
            'AP_LOGGED_IN_KEY' => 'test-logged-in-key-', 'AP_LOGGED_IN_SALT' => 'test-logged-in-salt-'] as $const => $prefix
        ) {
            if (!defined($const)) {
                define($const, $prefix . str_repeat('x', 32));
            }
        }
        ap_reset_hooks();
        AP_Roles::flushCache();
        AP_Options::flushCache();
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        (new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath()))->migrate();
        AP_Roles::ensureDefaults($this->db);

        $this->work = sys_get_temp_dir() . '/ap-ext-test-' . uniqid('', true);
        $this->contentDir = $this->work . '/content';
        $this->pluginsRoot = $this->contentDir . '/plugins';
        $this->themesRoot = $this->contentDir . '/themes';
        $this->assertTrue(mkdir($this->pluginsRoot, 0700, true));
        $this->assertTrue(mkdir($this->themesRoot, 0700, true));
        $this->assertTrue(mkdir($this->work . '/tmp', 0700, true));
    }

    private function shutdownAdmin(): void
    {
        ap_reset_hooks();
        AP_Roles::flushCache();
        AP_Options::flushCache();
        unset($GLOBALS['apdb']);
        if ($this->work !== '') {
            $this->rrmdir($this->work);
        }
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $p = $dir . '/' . $e;
            is_dir($p) && !is_link($p) ? $this->rrmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    private function createUser(string $login, string $role): int
    {
        $created = AP_User::create([
            'user_login' => $login,
            'user_email' => $login . '@example.test',
            'password' => 'password123',
            'role' => $role,
        ], $this->db);
        $this->assertTrue($created['ok'], implode('; ', $created['errors'] ?? []));

        return $created['id'];
    }

    private function fixtureText(string $name): string
    {
        return (string) file_get_contents($this->fx . '/' . $name);
    }

    private function testPub(): string
    {
        return trim((string) file($this->fx . '/test.pub')[1]);
    }

    /**
     * @return array<string, mixed> parse() result of the real published catalog fixture.
     */
    private function realCatalog(): array
    {
        $r = AP_Ext_Catalog::parse($this->fixtureText('catalog.json'), $this->fixtureText('catalog.json.minisig'));
        $this->assertTrue($r['ok'], $r['error']);

        return $r;
    }

    /**
     * Catalog entry for a fixture zip signed with the throwaway key (use with the `pub_key` option).
     *
     * @return array<string, mixed>
     */
    private function throwawayEntry(string $type, string $slug, string $version, string $zipFixture): array
    {
        $zip = $this->fx . '/' . $zipFixture . '.bin'; // zip fixtures are stored as .zip.bin (git add -A must not see .zip)
        $sig = explode("\n", $this->fixtureText($zipFixture . '.minisig'));
        $raw = 'https://raw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/master/'
            . $type . 's/' . $slug . '/releases/' . $slug . '-' . $version . '.zip';

        return [
            'slug' => $slug, 'name' => ucfirst($slug), 'version' => $version, 'description' => '',
            'requires' => '0.4.0-beta', 'license' => 'GPL-2.0-or-later', 'type' => $type,
            'download_url' => $raw, 'signature_url' => $raw . '.minisig',
            'sha256' => hash_file('sha256', $zip), 'size' => (int) filesize($zip),
            'signature' => $sig[1], 'signature_trusted_comment' => substr($sig[2], strlen('trusted comment: ')),
        ];
    }

    /**
     * Transport that serves fixture files by URL and counts calls in $this->httpCalls.
     *
     * @param array<string, string> $map URL => fixture file name
     */
    private function serveFiles(array $map): callable
    {
        return function (string $url, array $opts) use ($map): array {
            $this->httpCalls++;
            if (!isset($map[$url])) {
                return ['status' => 404, 'body' => '', 'error' => ''];
            }

            return ['status' => 200, 'body' => (string) file_get_contents($this->fx . '/' . $map[$url] . (str_ends_with($map[$url], '.zip') ? '.bin' : '')), 'error' => ''];
        };
    }

    /**
     * URL map for one real release (zip plus signature) of the published catalog.
     *
     * @param array<string, mixed> $entry
     *
     * @return array<string, string>
     */
    private function realReleaseMap(array $entry, string $zipFixture = ''): array
    {
        $zip = $zipFixture !== '' ? $zipFixture : $entry['slug'] . '-' . $entry['version'] . '.zip';

        return [
            $entry['download_url'] => $zip,
            $entry['signature_url'] => $entry['slug'] . '-' . $entry['version'] . '.zip.minisig',
        ];
    }

    private int $httpCalls = 0;

    private function writePlugin(string $slug, string $version): void
    {
        $dir = $this->pluginsRoot . '/' . $slug;
        mkdir($dir, 0700, true);
        file_put_contents(
            $dir . '/' . $slug . '.php',
            "<?php\n/**\n * Plugin Name: " . ucfirst($slug) . "\n * Version: " . $version . "\n */\n"
        );
    }

    private function writeTheme(string $slug, string $version): void
    {
        $dir = $this->themesRoot . '/' . $slug;
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/style.css', "/*\nTheme Name: " . ucfirst($slug) . "\nVersion: " . $version . "\n*/\n");
        file_put_contents($dir . '/index.php', "<?php\n");
    }

    /**
     * A throwaway signing key made in memory for one test (never written to disk).
     *
     * @return array{pub: string, sign: callable(string, string): string}
     */
    private function newSigner(): array
    {
        $kp = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($kp);
        $id = random_bytes(8);

        return [
            'pub' => base64_encode('Ed' . $id . sodium_crypto_sign_publickey($kp)),
            'sign' => static function (string $data, string $trustedComment) use ($secret, $id): string {
                $sig = sodium_crypto_sign_detached(sodium_crypto_generichash($data, '', 64), $secret);
                $global = sodium_crypto_sign_detached($sig . $trustedComment, $secret);

                return "untrusted comment: runtime test signature\n" . base64_encode('ED' . $id . $sig) . "\n"
                    . 'trusted comment: ' . $trustedComment . "\n" . base64_encode($global) . "\n";
            },
        ];
    }

    /**
     * A signed catalog made at run time.
     *
     * @param array{pub: string, sign: callable(string, string): string} $signer
     * @param list<array<string, mixed>> $plugins
     * @param list<array<string, mixed>> $themes
     *
     * @return array{json: string, sig: string}
     */
    private function signedCatalog(array $signer, string $generatedAt, array $plugins = [], array $themes = [], ?string $comment = null): array
    {
        $json = (string) json_encode(
            ['catalog_version' => 1, 'generated_at' => $generatedAt, 'plugins' => $plugins, 'themes' => $themes],
            JSON_UNESCAPED_SLASHES
        );

        return ['json' => $json, 'sig' => ($signer['sign'])($json, $comment ?? 'catalog.json generated_at:' . $generatedAt)];
    }

    /**
     * Catalog entry plus the in-memory files for a zip made and signed at run time.
     *
     * @param array{pub: string, sign: callable(string, string): string} $signer
     *
     * @return array{entry: array<string, mixed>, files: array<string, string>}
     */
    private function runtimeRelease(string $type, string $slug, string $version, string $zipBytes, array $signer): array
    {
        $zipName = $slug . '-' . $version . '.zip';
        $sha = hash('sha256', $zipBytes);
        $sigText = ($signer['sign'])($zipBytes, $zipName . ' sha256:' . $sha . ' source:runtime');
        $lines = explode("\n", $sigText);
        $raw = 'https://raw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/master/'
            . $type . 's/' . $slug . '/releases/' . $zipName;

        return [
            'entry' => [
                'slug' => $slug, 'name' => ucfirst($slug), 'version' => $version, 'description' => '',
                'requires' => '0.4.0-beta', 'license' => 'GPL-2.0-or-later', 'type' => $type,
                'download_url' => $raw, 'signature_url' => $raw . '.minisig', 'sha256' => $sha,
                'size' => strlen($zipBytes), 'signature' => $lines[1],
                'signature_trusted_comment' => substr($lines[2], strlen('trusted comment: ')),
            ],
            'files' => [$raw => $zipBytes, $raw . '.minisig' => $sigText],
        ];
    }

    /**
     * Transport that serves in-memory bodies by URL and counts calls in $this->httpCalls.
     *
     * @param array<string, string> $map URL => body
     */
    private function serveBytes(array $map): callable
    {
        return function (string $url, array $opts) use ($map): array {
            $this->httpCalls++;

            return isset($map[$url])
                ? ['status' => 200, 'body' => $map[$url], 'error' => '']
                : ['status' => 404, 'body' => '', 'error' => ''];
        };
    }

    /**
     * Zip bytes made at run time.
     *
     * @param array<string, string> $files name => contents
     */
    private function makeZip(array $files, array $symlinks = []): string
    {
        $path = $this->work . '/mk-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        foreach ($files as $name => $body) {
            $zip->addFromString($name, $body);
        }
        foreach ($symlinks as $name => $target) {
            $zip->addFromString($name, $target);
            $zip->setExternalAttributesName($name, \ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}
