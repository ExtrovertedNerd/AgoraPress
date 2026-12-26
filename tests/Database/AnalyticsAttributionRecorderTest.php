<?php

/**
 * UTM, referrer host, and daily visitor-hash capture on analytics hits.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Database;

use AP_Analytics;
use AP_DB;
use AP_Migrator;
use AP_Options;
use AP_Rewrite;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Analytics::class)]
final class AnalyticsAttributionRecorderTest extends TestCase
{
    private string $root;

    private AP_DB $db;

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    /** Documentation address (TEST-NET-3). Used only to build a hash. */
    private const DOC_IP = '203.0.113.10';

    private const DOC_IP_OTHER = '203.0.113.11';

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/version.php';
        require_once $this->root . '/ap-includes/hooks.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';
        require_once $this->root . '/ap-includes/class-ap-options.php';
        require_once $this->root . '/ap-includes/class-ap-analytics.php';
        require_once $this->root . '/ap-includes/functions.php';

        AP_Options::flushCache();
        AP_Analytics::resetRequestState();
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }

        $this->serverBackup = $_SERVER;

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        $migrator = new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath());
        $migrator->migrate();

        ap_add_filter('ap_analytics_cli_context', static fn (): bool => false);
        ap_add_filter('ap_analytics_admin_context', static fn (): bool => false);
        ap_add_filter('ap_analytics_exclude_admins', static fn (): bool => false);

        $this->seedPublicGet('/');
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        AP_Analytics::resetRequestState();
        AP_Options::flushCache();
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        unset($GLOBALS['ap_query'], $GLOBALS['ap_rewrite_vars'], $GLOBALS['apdb']);
    }

    /**
     * @param array<string, string> $extra
     */
    private function seedPublicGet(string $uri, array $extra = []): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Test Browser)';
        unset($_SERVER['HTTP_DNT'], $_SERVER['HTTP_REFERER']);
        foreach ($extra as $key => $value) {
            $_SERVER[$key] = $value;
        }
    }

    private function enableAnalytics(): void
    {
        AP_Options::update(AP_Analytics::OPTION_ENABLED, '1', $this->db);
        AP_Options::flushCache();
    }

    private function hitsTable(): string
    {
        return $this->db->quoteIdentifier($this->db->analytics_hits);
    }

    public function testTaggedRequestStoresFiveLowercasedUtmsWithoutReferrer(): void
    {
        $this->enableAnalytics();
        $this->seedPublicGet(
            '/offer?utm_source=Classifieds&utm_medium=Social'
            . '&utm_campaign=Spring&utm_content=Banner_A&utm_term=Used+Truck'
        );

        $id = AP_Analytics::maybeRecordCurrentRequest($this->db);
        $this->assertGreaterThan(0, $id);

        $row = $this->db->getRow(
            'SELECT path, referrer, referrer_host, utm_source, utm_medium, utm_campaign,'
            . ' utm_content, utm_term FROM ' . $this->hitsTable() . ' WHERE hit_id = ?',
            [$id]
        );
        $this->assertNotNull($row);
        $this->assertSame('/offer', $row->path);
        $this->assertSame('', $row->referrer);
        $this->assertSame('', $row->referrer_host);
        $this->assertSame('classifieds', $row->utm_source);
        $this->assertSame('social', $row->utm_medium);
        $this->assertSame('spring', $row->utm_campaign);
        $this->assertSame('banner_a', $row->utm_content);
        $this->assertSame('used truck', $row->utm_term);
    }

    public function testSanitizeUtmValueStripsTagsControlsAndCapsLength(): void
    {
        $this->assertSame(100, AP_Analytics::MAX_UTM_LENGTH);
        $this->assertSame('', AP_Analytics::sanitizeUtmValue(null));
        $this->assertSame('', AP_Analytics::sanitizeUtmValue(12));
        $this->assertSame('', AP_Analytics::sanitizeUtmValue(['classifieds']));
        $this->assertSame('classifieds', AP_Analytics::sanitizeUtmValue('  <b>Classifieds</b>  '));
        $this->assertSame('foobar', AP_Analytics::sanitizeUtmValue("Foo\0<script>Bar</script>\n"));
        $this->assertSame('ab', AP_Analytics::sanitizeUtmValue("A\x07B"));
        $this->assertSame('élan', AP_Analytics::sanitizeUtmValue('  ÉLAN  '));
        $this->assertSame(str_repeat('a', 100), AP_Analytics::sanitizeUtmValue(str_repeat('A', 150)));

        $wide = AP_Analytics::sanitizeUtmValue(str_repeat('É', 130));
        $this->assertSame(100, mb_strlen($wide, 'UTF-8'));
        $this->assertSame(str_repeat('é', 100), $wide);

        $from = AP_Analytics::utmFromQuery(
            'utm_source[]=A&utm_source[]=B&utm_medium=%20Email%20&utm_campaign=<i>Spring</i>'
        );
        $this->assertSame('', $from['utm_source']);
        $this->assertSame('email', $from['utm_medium']);
        $this->assertSame('spring', $from['utm_campaign']);
        $this->assertSame('', $from['utm_content']);
        $this->assertSame('', $from['utm_term']);

        $this->enableAnalytics();
        $id = AP_Analytics::recordHit([
            'path' => '/tagged',
            'utm_source' => '  <b>Classifieds</b>  ',
            'utm_medium' => "So\0cial",
            'utm_term' => str_repeat('Z', 140),
            'hit_time' => '2026-08-05 12:00:00',
        ], $this->db);
        $this->assertGreaterThan(0, $id);

        $row = $this->db->getRow(
            'SELECT utm_source, utm_medium, utm_campaign, utm_term FROM '
            . $this->hitsTable() . ' WHERE hit_id = ?',
            [$id]
        );
        $this->assertSame('classifieds', $row->utm_source);
        $this->assertSame('social', $row->utm_medium);
        $this->assertSame('', $row->utm_campaign);
        $this->assertSame(str_repeat('z', 100), $row->utm_term);
    }

    public function testReferrerHostIsNormalizedAndInternalReferrerIsEmpty(): void
    {
        $this->assertSame('news.example', AP_Analytics::referrerHost('https://www.news.example/story'));
        $this->assertSame(
            'news.example',
            AP_Analytics::referrerHost('https://WWW.News.Example:8443/path?x=1')
        );
        $this->assertSame('', AP_Analytics::referrerHost(''));
        $this->assertSame('', AP_Analytics::referrerHost('not a url'));
        $this->assertSame('', AP_Analytics::referrerHost('https://www.example.com/page', 'example.com'));
        $this->assertSame('', AP_Analytics::referrerHost('https://example.com/a', 'www.example.com'));
        $this->assertSame(
            'news.example',
            AP_Analytics::referrerHost('https://news.example/x', 'https://www.example.com')
        );

        AP_Options::update('home', 'https://www.example.com', $this->db);
        AP_Options::flushCache();
        // Earlier cases in this process may have cached `home` on AP_Rewrite.
        if (class_exists('AP_Rewrite', false)) {
            AP_Rewrite::resetCache();
        }
        $this->enableAnalytics();

        $this->seedPublicGet('/offer', [
            'HTTP_REFERER' => 'https://www.news.example/story',
        ]);
        $externalId = AP_Analytics::maybeRecordCurrentRequest($this->db);
        $this->assertGreaterThan(0, $externalId);
        $external = $this->db->getRow(
            'SELECT referrer, referrer_host FROM ' . $this->hitsTable() . ' WHERE hit_id = ?',
            [$externalId]
        );
        $this->assertSame('https://www.news.example/story', $external->referrer);
        $this->assertSame('news.example', $external->referrer_host);

        AP_Analytics::resetRequestState();
        $this->seedPublicGet('/about', [
            'HTTP_REFERER' => 'https://example.com/inside',
        ]);
        $internalId = AP_Analytics::maybeRecordCurrentRequest($this->db);
        $this->assertGreaterThan(0, $internalId);
        $internalHost = $this->db->getVar(
            'SELECT referrer_host FROM ' . $this->hitsTable() . ' WHERE hit_id = ?',
            [$internalId]
        );
        $this->assertSame('', (string) $internalHost);
    }

    public function testVisitorHashIsStablePerDayChangesNextDayAndStoresNoIp(): void
    {
        $ua = 'Mozilla/5.0 (Attribution Test Browser)';
        $day = '2026-12-26';
        $next = '2026-12-27';

        $same = AP_Analytics::visitorHash(self::DOC_IP, $ua, $day);
        $this->assertSame($same, AP_Analytics::visitorHash(self::DOC_IP, $ua, $day));
        $this->assertNotSame($same, AP_Analytics::visitorHash(self::DOC_IP, $ua, $next));
        $this->assertNotSame($same, AP_Analytics::visitorHash(self::DOC_IP_OTHER, $ua, $day));
        $this->assertNotSame($same, AP_Analytics::visitorHash(self::DOC_IP, $ua . ' extra', $day));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $same);
        $this->assertStringNotContainsString(self::DOC_IP, $same);

        $this->enableAnalytics();
        $this->seedPublicGet('/offer', [
            'HTTP_USER_AGENT' => $ua,
            'REMOTE_ADDR' => self::DOC_IP,
        ]);
        $id = AP_Analytics::maybeRecordCurrentRequest($this->db);
        $this->assertGreaterThan(0, $id);

        $row = $this->db->getRow(
            'SELECT * FROM ' . $this->hitsTable() . ' WHERE hit_id = ?',
            [$id]
        );
        $this->assertNotNull($row);
        $storedDay = substr((string) $row->hit_time, 0, 10);
        $this->assertSame(AP_Analytics::visitorHash(self::DOC_IP, $ua, $storedDay), (string) $row->visitor_hash);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $row->visitor_hash);

        foreach (get_object_vars($row) as $column => $value) {
            $this->assertStringNotContainsString(self::DOC_IP, (string) $value, $column);
            $this->assertStringNotContainsString($ua, (string) $value, $column);
        }

        AP_Analytics::resetRequestState();
        $rejected = AP_Analytics::recordHit([
            'path' => '/no-ip',
            'visitor_hash' => self::DOC_IP,
            'hit_time' => '2026-08-05 12:00:00',
        ], $this->db);
        $this->assertGreaterThan(0, $rejected);
        $stored = (string) $this->db->getVar(
            'SELECT visitor_hash FROM ' . $this->hitsTable() . ' WHERE hit_id = ?',
            [$rejected]
        );
        $this->assertSame('', $stored);
    }

    public function testRecordHitWithoutNewKeysStoresEmpty(): void
    {
        $this->enableAnalytics();
        $id = AP_Analytics::recordHit([
            'path' => '/plain',
            'status_code' => 200,
            'hit_time' => '2026-08-05 12:00:00',
        ], $this->db);
        $this->assertGreaterThan(0, $id);

        $row = $this->db->getRow(
            'SELECT utm_source, utm_medium, utm_campaign, utm_content, utm_term,'
            . ' referrer_host, visitor_hash, go_slug FROM ' . $this->hitsTable()
            . ' WHERE hit_id = ?',
            [$id]
        );
        $this->assertNotNull($row);
        $this->assertSame('', $row->utm_source);
        $this->assertSame('', $row->utm_medium);
        $this->assertSame('', $row->utm_campaign);
        $this->assertSame('', $row->utm_content);
        $this->assertSame('', $row->utm_term);
        $this->assertSame('', $row->referrer_host);
        $this->assertSame('', $row->visitor_hash);
        $this->assertSame('', $row->go_slug);
    }
}
