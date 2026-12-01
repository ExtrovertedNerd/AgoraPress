<?php

/**
 * Catalog fetch plus cache: TTL, stale fallback, signature re-check on every read.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_DB;
use AP_Ext_Catalog_Store;
use AP_Ext_Http;
use AP_Migrator;
use AP_Options;
use PDO;
use PHPUnit\Framework\TestCase;

final class ExtCatalogStoreTest extends TestCase
{
    private string $fx;

    private AP_DB $db;

    private int $calls = 0;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $this->fx = $root . '/tests/ExtCatalog/fixtures';
        foreach (
            ['version', 'class-ap-db', 'class-ap-migrator', 'class-ap-options', 'class-ap-minisign',
            'class-ap-ext-http', 'class-ap-ext-catalog'] as $f
        ) {
            require_once $root . '/ap-includes/' . $f . '.php';
        }
        $path = $root . '/ap-includes/class-ap-ext-catalog-store.php';
        $this->assertFileExists($path, 'ap-includes/class-ap-ext-catalog-store.php must exist');
        require_once $path;

        AP_Options::flushCache();
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        (new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath()))->migrate();
        $this->calls = 0;
    }

    protected function tearDown(): void
    {
        AP_Options::flushCache();
    }

    private function text(string $name): string
    {
        return (string) file_get_contents($this->fx . '/' . $name);
    }

    /**
     * @return callable(string, array): array{status: int, body: string, error: string}
     */
    private function serving(string $catalogFile = 'catalog.json', string $sigFile = 'catalog.json.minisig'): callable
    {
        return function (string $url, array $opts) use ($catalogFile, $sigFile): array {
            $this->calls++;
            if ($url === AP_Ext_Http::CATALOG_URL) {
                return ['status' => 200, 'body' => $this->text($catalogFile), 'error' => ''];
            }
            if ($url === AP_Ext_Http::CATALOG_SIG_URL) {
                return ['status' => 200, 'body' => $this->text($sigFile), 'error' => ''];
            }

            return ['status' => 404, 'body' => '', 'error' => ''];
        };
    }

    private function down(): callable
    {
        return function (string $url, array $opts): array {
            $this->calls++;

            return ['status' => 0, 'body' => '', 'error' => 'timed out'];
        };
    }

    private function cached(): mixed
    {
        AP_Options::flushCache();

        return AP_Options::get('ext_catalog_cache', false, $this->db);
    }

    public function testColdLoadFetchesVerifiesAndCaches(): void
    {
        $r = AP_Ext_Catalog_Store::load($this->db, false, $this->serving(), 1000);
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertFalse($r['from_cache']);
        $this->assertFalse($r['stale']);
        $this->assertSame(1000, $r['fetched_at']);
        $this->assertCount(6, $r['plugins']);
        $this->assertSame([], $r['themes']);
        $this->assertSame(2, $this->calls, 'catalog and signature');
        $this->assertArrayHasKey('too_old', $r);
        $this->assertFalse($r['too_old']);
        $this->assertSame('', $r['error']);

        $stored = $this->cached();
        $this->assertIsArray($stored, 'AP_Options stores the array as JSON and decodes it on read');
        $this->assertSame(1000, $stored['fetched_at']);
        $this->assertSame($this->text('catalog.json'), $stored['body']);
        $this->assertSame($this->text('catalog.json.minisig'), $stored['minisig']);
    }

    public function testFreshCacheIsUsedWithoutNetwork(): void
    {
        AP_Ext_Catalog_Store::load($this->db, false, $this->serving(), 1000);
        $this->calls = 0;
        $r = AP_Ext_Catalog_Store::load($this->db, false, $this->serving(), 1000 + AP_Ext_Catalog_Store::TTL_SECONDS - 1);
        $this->assertTrue($r['ok']);
        $this->assertTrue($r['from_cache']);
        $this->assertFalse($r['stale']);
        $this->assertSame(1000, $r['fetched_at']);
        $this->assertSame(0, $this->calls);
        $this->assertSame(43200, AP_Ext_Catalog_Store::TTL_SECONDS);
    }

    public function testExpiredCacheIsRefetchedAndForceBypassesTheTtl(): void
    {
        AP_Ext_Catalog_Store::load($this->db, false, $this->serving(), 1000);
        $this->calls = 0;
        $r = AP_Ext_Catalog_Store::load($this->db, false, $this->serving(), 1000 + AP_Ext_Catalog_Store::TTL_SECONDS);
        $this->assertFalse($r['from_cache']);
        $this->assertSame(2, $this->calls);
        $this->assertSame(1000 + AP_Ext_Catalog_Store::TTL_SECONDS, $r['fetched_at']);

        $this->calls = 0;
        $forced = AP_Ext_Catalog_Store::load($this->db, true, $this->serving(), 1000 + AP_Ext_Catalog_Store::TTL_SECONDS + 5);
        $this->assertFalse($forced['from_cache']);
        $this->assertSame(2, $this->calls);
    }

    public function testNetworkFailureServesTheStaleCache(): void
    {
        AP_Ext_Catalog_Store::load($this->db, false, $this->serving(), 1000);
        $r = AP_Ext_Catalog_Store::load($this->db, false, $this->down(), 1000 + 100000);
        $this->assertTrue($r['ok']);
        $this->assertTrue($r['stale']);
        $this->assertTrue($r['from_cache']);
        $this->assertSame(1000, $r['fetched_at']);
        $this->assertCount(6, $r['plugins']);
        $this->assertSame('network', $r['error'], 'a stale result keeps the real reason');
        $this->assertFalse($r['too_old']);
    }

    public function testNetworkFailureWithNoCacheIsAnError(): void
    {
        $r = AP_Ext_Catalog_Store::load($this->db, false, $this->down(), 1000);
        $this->assertFalse($r['ok']);
        $this->assertSame('network', $r['error']);
        $this->assertSame([], $r['plugins']);
        $this->assertSame([], $r['themes']);
        $this->assertFalse($this->cached());
    }

    public function testBadSignatureIsNeverCachedAndKeepsTheOldCache(): void
    {
        $cold = AP_Ext_Catalog_Store::load($this->db, false, $this->serving('catalog-tampered.json'), 1000);
        $this->assertFalse($cold['ok']);
        $this->assertSame('bad_signature', $cold['error']);
        $this->assertFalse($this->cached(), 'a rejected catalog must not be stored');

        AP_Ext_Catalog_Store::load($this->db, false, $this->serving(), 2000);
        $before = $this->cached();
        $warm = AP_Ext_Catalog_Store::load($this->db, false, $this->serving('catalog-tampered.json'), 2000 + 100000);
        $this->assertTrue($warm['ok']);
        $this->assertTrue($warm['stale']);
        $this->assertSame(2000, $warm['fetched_at']);
        $this->assertSame('bad_signature', $warm['error'], 'the stale result says why the new catalog was refused');
        $this->assertSame($before, $this->cached(), 'old cache untouched');
    }

    public function testTamperedCacheRowIsRejectedAndReplaced(): void
    {
        $bad = [
            'fetched_at' => 5000,
            'body' => $this->text('catalog-tampered.json'),
            'minisig' => $this->text('catalog.json.minisig'),
        ];
        AP_Options::update('ext_catalog_cache', $bad, $this->db);

        $offline = AP_Ext_Catalog_Store::load($this->db, false, $this->down(), 5001);
        $this->assertFalse($offline['ok'], 'a tampered cache row is never served');
        $this->assertSame('network', $offline['error']);

        $online = AP_Ext_Catalog_Store::load($this->db, false, $this->serving(), 5001 + 1000);
        $this->assertTrue($online['ok'], $online['error']);
        $this->assertFalse($online['from_cache']);
        $stored = $this->cached();
        $this->assertIsArray($stored);
        $this->assertSame($this->text('catalog.json'), $stored['body']);
    }

    public function testGarbageCacheRowIsIgnored(): void
    {
        AP_Options::update('ext_catalog_cache', 'not json', $this->db);
        $r = AP_Ext_Catalog_Store::load($this->db, false, $this->serving(), 7000);
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertFalse($r['from_cache']);
    }

    public function testSignatureFileHttpErrorIsReported(): void
    {
        $transport = function (string $url, array $opts): array {
            return $url === AP_Ext_Http::CATALOG_URL
                ? ['status' => 200, 'body' => $this->text('catalog.json'), 'error' => '']
                : ['status' => 404, 'body' => '', 'error' => ''];
        };
        $r = AP_Ext_Catalog_Store::load($this->db, false, $transport, 1000);
        $this->assertFalse($r['ok']);
        $this->assertSame('http_404', $r['error']);
    }
}
