<?php

/**
 * Manual catalog refresh: bypass the 12-hour TTL and honor the 10-minute backoff.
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

final class ExtCatalogRefreshTest extends TestCase
{
    use ExtFixtures;

    private const T0 = 1800000000;

    /** @var array{pub: string, sign: callable(string, string): string} */
    private array $signer;

    protected function setUp(): void
    {
        $this->bootAdmin();
        require_once $this->root . '/ap-includes/class-ap-ext-catalog-store.php';
        $this->signer = $this->newSigner();
    }

    protected function tearDown(): void
    {
        $this->shutdownAdmin();
    }

    private function up(): callable
    {
        $cat = $this->signedCatalog($this->signer, '2026-12-01T10:00:00Z', [
            $this->throwawayEntry('plugin', 'ap-buttons', '0.1.0', 'ap-buttons-0.1.0.zip'),
        ]);

        return $this->serveBytes([
            AP_Ext_Http::CATALOG_URL => $cat['json'],
            AP_Ext_Http::CATALOG_SIG_URL => $cat['sig'],
        ]);
    }

    private function down(): callable
    {
        return function (string $url, array $opts): array {
            $this->httpCalls++;

            return ['status' => 0, 'body' => '', 'error' => 'timed out'];
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function load(callable $transport, int $now, bool $force = false): array
    {
        return AP_Ext_Catalog_Store::load($this->db, $force, $transport, $now, $this->signer['pub']);
    }

    /**
     * @return array<string, mixed>
     */
    private function refresh(callable $transport, int $now): array
    {
        return AP_Ext_Catalog_Store::refresh($this->db, $transport, $now, $this->signer['pub']);
    }

    public function testRefreshDuringBackoffMakesNoHttpCall(): void
    {
        $this->load($this->up(), self::T0);
        $failedAt = self::T0 + 10;
        $failed = $this->load($this->down(), $failedAt, true);
        $this->assertTrue($failed['ok']);
        $this->assertTrue($failed['stale']);
        $this->assertSame('network', $failed['error']);
        $this->assertSame(self::T0, $failed['fetched_at']);

        AP_Options::flushCache();
        $cacheBefore = AP_Options::get(AP_Ext_Catalog_Store::OPTION, false, $this->db);
        $attemptBefore = AP_Options::get(AP_Ext_Catalog_Store::ATTEMPT_OPTION, false, $this->db);
        $this->assertIsArray($cacheBefore);
        $this->assertIsArray($attemptBefore);
        $this->assertSame($failedAt, $attemptBefore['at']);
        $this->assertSame('network', $attemptBefore['error']);

        $inside = $failedAt + AP_Ext_Catalog_Store::BACKOFF_SECONDS - 1;
        $this->httpCalls = 0;
        $again = $this->refresh($this->up(), $inside);
        $this->assertSame(0, $this->httpCalls, 'no network inside the backoff window');
        $this->assertSame('backoff', $again['error']);
        $this->assertTrue($again['ok']);
        $this->assertTrue($again['from_cache']);
        $this->assertTrue($again['stale'], 'the last error is still in effect');
        $this->assertFalse($again['too_old']);
        $this->assertSame(self::T0, $again['fetched_at']);
        $this->assertCount(1, $again['plugins']);

        AP_Options::flushCache();
        $this->assertSame($cacheBefore, AP_Options::get(AP_Ext_Catalog_Store::OPTION, false, $this->db));
        $this->assertSame(
            $attemptBefore,
            AP_Options::get(AP_Ext_Catalog_Store::ATTEMPT_OPTION, false, $this->db)
        );

        $this->httpCalls = 0;
        $viaLoad = $this->load($this->up(), $inside);
        $this->assertSame(0, $this->httpCalls);
        $this->assertTrue($viaLoad['from_cache']);
        $this->assertFalse($viaLoad['stale']);
        $this->assertSame('', $viaLoad['error']);
    }

    public function testRefreshDuringBackoffWithNoCacheReturnsBackoff(): void
    {
        AP_Options::update(
            AP_Ext_Catalog_Store::ATTEMPT_OPTION,
            ['at' => self::T0, 'error' => 'network'],
            $this->db,
            'no'
        );
        AP_Options::flushCache();
        $attemptBefore = AP_Options::get(AP_Ext_Catalog_Store::ATTEMPT_OPTION, false, $this->db);

        $this->httpCalls = 0;
        $r = $this->refresh($this->up(), self::T0 + 30);
        $this->assertSame(0, $this->httpCalls);
        $this->assertFalse($r['ok']);
        $this->assertSame('backoff', $r['error']);
        $this->assertFalse($r['from_cache']);
        $this->assertFalse($r['stale']);
        $this->assertSame([], $r['plugins']);
        $this->assertSame([], $r['themes']);
        $this->assertSame(0, $r['fetched_at']);

        AP_Options::flushCache();
        $this->assertFalse(AP_Options::get(AP_Ext_Catalog_Store::OPTION, false, $this->db));
        $this->assertSame(
            $attemptBefore,
            AP_Options::get(AP_Ext_Catalog_Store::ATTEMPT_OPTION, false, $this->db)
        );
    }

    public function testRefreshBypassesTheTwelveHourTtl(): void
    {
        $this->load($this->up(), self::T0);
        $this->httpCalls = 0;
        $loaded = $this->load($this->up(), self::T0 + 15);
        $this->assertSame(0, $this->httpCalls);
        $this->assertTrue($loaded['from_cache']);

        $this->httpCalls = 0;
        $r = $this->refresh($this->up(), self::T0 + 15);
        $this->assertSame(2, $this->httpCalls, 'catalog and signature');
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertFalse($r['from_cache']);
        $this->assertFalse($r['stale']);
        $this->assertSame('', $r['error']);
        $this->assertSame(self::T0 + 15, $r['fetched_at']);
        $this->assertCount(1, $r['plugins']);

        AP_Options::flushCache();
        $this->assertFalse(AP_Options::get(AP_Ext_Catalog_Store::ATTEMPT_OPTION, false, $this->db));
    }

    public function testRefreshAfterBackoffFetchesAndClearsTheAttempt(): void
    {
        $this->load($this->down(), self::T0);
        $at = self::T0 + AP_Ext_Catalog_Store::BACKOFF_SECONDS;
        $this->httpCalls = 0;
        $r = $this->refresh($this->up(), $at);
        $this->assertSame(2, $this->httpCalls);
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertFalse($r['stale']);
        $this->assertSame('', $r['error']);
        $this->assertSame($at, $r['fetched_at']);

        AP_Options::flushCache();
        $this->assertFalse(AP_Options::get(AP_Ext_Catalog_Store::ATTEMPT_OPTION, false, $this->db));
    }

    public function testRefreshFailureStampsTheAttemptAndKeepsTheCache(): void
    {
        $this->load($this->up(), self::T0);
        AP_Options::flushCache();
        $cacheBefore = AP_Options::get(AP_Ext_Catalog_Store::OPTION, false, $this->db);

        $t = self::T0 + 20;
        $this->httpCalls = 0;
        $r = $this->refresh($this->down(), $t);
        $this->assertGreaterThan(0, $this->httpCalls);
        $this->assertTrue($r['ok']);
        $this->assertTrue($r['stale']);
        $this->assertSame('network', $r['error']);
        $this->assertSame(self::T0, $r['fetched_at']);

        AP_Options::flushCache();
        $this->assertSame($cacheBefore, AP_Options::get(AP_Ext_Catalog_Store::OPTION, false, $this->db));
        $attempt = AP_Options::get(AP_Ext_Catalog_Store::ATTEMPT_OPTION, false, $this->db);
        $this->assertIsArray($attempt);
        $this->assertSame($t, $attempt['at']);
        $this->assertSame('network', $attempt['error']);
    }

    public function testRefreshClockGoingBackwardsDoesNotBlockForever(): void
    {
        $this->load($this->down(), self::T0);
        $this->httpCalls = 0;
        $r = $this->refresh($this->up(), self::T0 - 5000);
        $this->assertGreaterThan(0, $this->httpCalls);
        $this->assertTrue($r['ok'], $r['error']);
    }
}
