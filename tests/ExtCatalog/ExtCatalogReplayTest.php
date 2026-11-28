<?php

/**
 * Rollback and replay protection: a separate high-water mark that clearing the cache does not reset.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Ext_Catalog_Store;
use AP_Ext_Http;
use AP_Options;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ExtCatalogReplayTest extends TestCase
{
    use ExtFixtures;

    private const TTL = 43200;

    /** @var array{pub: string, sign: callable(string, string): string} */
    private array $signer;

    /** @var array{json: string, sig: string} */
    private array $current;

    protected function setUp(): void
    {
        $this->bootAdmin();
        require_once $this->root . '/ap-includes/class-ap-ext-catalog-store.php';
        $this->signer = $this->newSigner();
        $this->current = $this->cat('2026-12-01T10:00:00Z', ['ap-buttons']);
    }

    protected function tearDown(): void
    {
        $this->shutdownAdmin();
    }

    /**
     * @param list<string> $slugs
     *
     * @return array{json: string, sig: string}
     */
    private function cat(string $generatedAt, array $slugs): array
    {
        $plugins = [];
        foreach ($slugs as $slug) {
            $plugins[] = $this->throwawayEntry('plugin', $slug, '0.1.0', $slug . '-0.1.0.zip');
        }

        return $this->signedCatalog($this->signer, $generatedAt, $plugins);
    }

    private function transport(): callable
    {
        return function (string $url, array $opts): array {
            $this->httpCalls++;
            if ($url === AP_Ext_Http::CATALOG_URL) {
                return ['status' => 200, 'body' => $this->current['json'], 'error' => ''];
            }

            return $url === AP_Ext_Http::CATALOG_SIG_URL
                ? ['status' => 200, 'body' => $this->current['sig'], 'error' => '']
                : ['status' => 404, 'body' => '', 'error' => ''];
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function load(int $now, bool $force = false): array
    {
        return AP_Ext_Catalog_Store::load($this->db, $force, $this->transport(), $now, $this->signer['pub']);
    }

    private function option(string $name): mixed
    {
        AP_Options::flushCache();

        return AP_Options::get($name, false, $this->db);
    }

    public function testNewerCatalogRaisesTheHighWaterMark(): void
    {
        $this->assertTrue($this->load(1000)['ok']);
        $hw = $this->option('ext_catalog_high_water');
        $this->assertIsArray($hw);
        $this->assertSame('2026-12-01T10:00:00Z', $hw['generated_at']);
        $this->assertSame(hash('sha256', $this->current['json']), $hw['sha256']);

        $this->current = $this->cat('2026-12-02T10:00:00Z', ['ap-buttons', 'ap-callouts']);
        $r = $this->load(1000 + self::TTL);
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertFalse($r['stale']);
        $this->assertCount(2, $r['plugins']);
        $this->assertSame('2026-12-02T10:00:00Z', $this->option('ext_catalog_high_water')['generated_at']);
    }

    public function testOlderCatalogIsRefusedAndTheCacheKeepsServing(): void
    {
        $this->current = $this->cat('2026-12-02T10:00:00Z', ['ap-buttons', 'ap-callouts']);
        $this->load(1000);
        $cacheBefore = $this->option('ext_catalog_cache');
        $hwBefore = $this->option('ext_catalog_high_water');

        $this->current = $this->cat('2026-12-01T10:00:00Z', ['ap-buttons']);
        $r = $this->load(1000 + self::TTL);
        $this->assertTrue($r['ok']);
        $this->assertTrue($r['stale']);
        $this->assertSame('catalog_rollback', $r['error']);
        $this->assertCount(2, $r['plugins'], 'still the newer saved catalog');
        $this->assertSame($cacheBefore, $this->option('ext_catalog_cache'));
        $this->assertSame($hwBefore, $this->option('ext_catalog_high_water'));
    }

    public function testSameTimestampWithDifferentBytesIsARollback(): void
    {
        $this->load(1000);
        $this->current = $this->cat('2026-12-01T10:00:00Z', ['ap-buttons', 'ap-callouts']);
        $r = $this->load(1000 + self::TTL);
        $this->assertTrue($r['stale']);
        $this->assertSame('catalog_rollback', $r['error']);
        $this->assertCount(1, $r['plugins']);
    }

    public function testSameTimestampWithSameBytesIsFine(): void
    {
        $this->load(1000);
        $r = $this->load(1000 + self::TTL);
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertFalse($r['stale']);
        $this->assertSame('', $r['error']);
        $this->assertSame(1000 + self::TTL, $r['fetched_at']);
    }

    public function testClearingTheCacheDoesNotResetTheHighWaterMark(): void
    {
        $this->current = $this->cat('2026-12-02T10:00:00Z', ['ap-buttons']);
        $this->load(1000);
        AP_Options::delete('ext_catalog_cache', $this->db);

        $this->current = $this->cat('2026-12-01T10:00:00Z', ['ap-buttons']);
        $r = $this->load(1000 + 10);
        $this->assertFalse($r['ok']);
        $this->assertSame('catalog_rollback', $r['error']);
        $this->assertSame([], $r['plugins']);
        $this->assertFalse($this->option('ext_catalog_cache'), 'the refused catalog is not stored');
    }

    public function testClearingTheCacheAllowsTheSameBytesAgain(): void
    {
        $this->load(1000);
        AP_Options::delete('ext_catalog_cache', $this->db);
        $r = $this->load(1000 + 10);
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertFalse($r['from_cache']);
    }

    public function testForceRefreshStillCannotGoBackwards(): void
    {
        $this->current = $this->cat('2026-12-02T10:00:00Z', ['ap-buttons']);
        $this->load(1000);
        $this->current = $this->cat('2026-12-01T10:00:00Z', ['ap-buttons']);
        $r = $this->load(1100, true);
        $this->assertSame('catalog_rollback', $r['error']);
        $this->assertTrue($r['stale']);
    }

    public function testBuiltInFloorAppliesWithNoHighWaterMark(): void
    {
        $this->current = $this->cat('2026-11-28T23:19:26Z', ['ap-buttons']);
        $r = $this->load(1000);
        $this->assertFalse($r['ok']);
        $this->assertSame('catalog_rollback', $r['error']);
        $this->assertFalse($this->option('ext_catalog_high_water'));
    }
}
