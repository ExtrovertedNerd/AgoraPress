<?php

/**
 * Stale cache limits (7 days), clock skew, and refresh backoff.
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

final class ExtCatalogStaleTest extends TestCase
{
    use ExtFixtures;

    private const T0 = 1800000000;

    private const DAY = 86400;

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

        return $this->serveBytes([AP_Ext_Http::CATALOG_URL => $cat['json'], AP_Ext_Http::CATALOG_SIG_URL => $cat['sig']]);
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

    public function testStaleLimitIsSevenDays(): void
    {
        $this->assertSame(604800, AP_Ext_Catalog_Store::MAX_STALE_SECONDS);
        $this->assertSame(600, AP_Ext_Catalog_Store::BACKOFF_SECONDS);
    }

    public function testStaleCacheWithinSevenDaysIsServedAndNotTooOld(): void
    {
        $this->load($this->up(), self::T0);
        $r = $this->load($this->down(), self::T0 + 3 * self::DAY);
        $this->assertTrue($r['ok']);
        $this->assertTrue($r['stale']);
        $this->assertFalse($r['too_old']);
        $this->assertSame('network', $r['error']);
        $this->assertCount(1, $r['plugins']);
    }

    public function testStaleLimitBoundaryIsExactlySevenDays(): void
    {
        $this->load($this->up(), self::T0);
        $edge = $this->load($this->down(), self::T0 + 7 * self::DAY);
        $this->assertTrue($edge['stale']);
        $this->assertFalse($edge['too_old'], 'seven days exactly is still allowed');

        $past = $this->load($this->down(), self::T0 + 7 * self::DAY + 1 + 700);
        $this->assertTrue($past['ok']);
        $this->assertTrue($past['too_old']);
        $this->assertCount(1, $past['plugins'], 'the list can still be shown');
    }

    public function testFreshFetchClearsTheTooOldFlag(): void
    {
        $this->load($this->up(), self::T0);
        $this->assertTrue($this->load($this->down(), self::T0 + 9 * self::DAY)['too_old']);
        $r = $this->load($this->up(), self::T0 + 9 * self::DAY + 700);
        $this->assertFalse($r['too_old']);
        $this->assertFalse($r['stale']);
    }

    public function testCacheFromTheFutureIsNotTrustedAsFresh(): void
    {
        $this->load($this->up(), self::T0);
        $this->httpCalls = 0;
        $r = $this->load($this->up(), self::T0 - 100);
        $this->assertGreaterThan(0, $this->httpCalls, 'a clock that went backwards forces a refetch');
        $this->assertFalse($r['from_cache']);
        $this->assertSame(self::T0 - 100, $r['fetched_at']);
    }

    public function testCacheFromTheFutureIsTooOldWhenTheRefetchFails(): void
    {
        $this->load($this->up(), self::T0);
        $r = $this->load($this->down(), self::T0 - 100);
        $this->assertTrue($r['ok']);
        $this->assertTrue($r['stale']);
        $this->assertTrue($r['too_old'], 'age cannot be proven, so installs stay off');
    }

    public function testFailedRefreshBacksOffForTenMinutes(): void
    {
        $this->load($this->up(), self::T0);
        $t = self::T0 + 2 * self::DAY;
        $first = $this->load($this->down(), $t);
        $this->assertSame('network', $first['error']);

        $this->httpCalls = 0;
        $again = $this->load($this->up(), $t + 599);
        $this->assertSame(0, $this->httpCalls, 'no network inside the backoff window');
        $this->assertTrue($again['stale']);
        $this->assertSame('network', $again['error'], 'the stored reason is repeated');

        $later = $this->load($this->up(), $t + 600);
        $this->assertGreaterThan(0, $this->httpCalls);
        $this->assertFalse($later['stale']);
        $this->assertFalse($later['too_old']);
    }

    public function testForceIgnoresTheBackoff(): void
    {
        $this->load($this->up(), self::T0);
        $t = self::T0 + 2 * self::DAY;
        $this->load($this->down(), $t);
        $this->httpCalls = 0;
        $r = $this->load($this->up(), $t + 5, true);
        $this->assertGreaterThan(0, $this->httpCalls);
        $this->assertFalse($r['stale']);
    }

    public function testBackoffWithNoCacheRepeatsTheError(): void
    {
        $first = $this->load($this->down(), self::T0);
        $this->assertFalse($first['ok']);
        $this->assertSame('network', $first['error']);

        $this->httpCalls = 0;
        $again = $this->load($this->up(), self::T0 + 60);
        $this->assertSame(0, $this->httpCalls);
        $this->assertFalse($again['ok']);
        $this->assertSame('network', $again['error']);

        $ok = $this->load($this->up(), self::T0 + 601);
        $this->assertTrue($ok['ok'], $ok['error']);
    }

    public function testSuccessClearsTheBackoffRecord(): void
    {
        $this->load($this->down(), self::T0);
        $this->load($this->up(), self::T0 + 601);
        AP_Options::flushCache();
        $this->assertFalse(AP_Options::get('ext_catalog_last_attempt', false, $this->db));
    }

    public function testBackoffClockGoingBackwardsDoesNotBlockForever(): void
    {
        $this->load($this->down(), self::T0);
        $this->httpCalls = 0;
        $this->load($this->up(), self::T0 - 5000);
        $this->assertGreaterThan(0, $this->httpCalls);
    }

    public function testRejectedCatalogsAlsoStartTheBackoff(): void
    {
        $this->load($this->up(), self::T0);
        $bad = $this->serveBytes([AP_Ext_Http::CATALOG_URL => '{"catalog_version":1}', AP_Ext_Http::CATALOG_SIG_URL => 'junk']);
        $r = $this->load($bad, self::T0 + 2 * self::DAY);
        $this->assertTrue($r['stale']);
        $this->assertSame('bad_format', $r['error']);
        $this->httpCalls = 0;
        $this->load($this->up(), self::T0 + 2 * self::DAY + 10);
        $this->assertSame(0, $this->httpCalls);
    }
}
