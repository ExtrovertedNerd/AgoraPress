<?php

/**
 * Report noise exclusion, date ranges, and marketing attribution breakdowns.
 *
 * SPEC D8: reports omit HTTP 404s, scanner probe paths, and bot rows unless
 * exclude_noise is false. countHits() still counts them by default.
 * SPEC D9: today, 7d, 14d, 30d, 90d, all, and from/to, with days still working.
 * SPEC D10: breakdowns, source × landing, the short-link leaderboard, and top
 * referrer hosts return hits and uniques (distinct non-empty visitor_hash).
 * SPEC D11: getReport() adds the new keys and keeps every existing key.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Database;

use AP_Admin_Analytics;
use AP_Analytics;
use AP_DB;
use AP_Migrator;
use AP_Options;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Analytics::class)]
#[CoversClass(AP_Admin_Analytics::class)]
final class AnalyticsBreakdownsTest extends TestCase
{
    private string $root;

    private AP_DB $db;

    private const NOW = '2026-08-05 15:00:00';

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
        require_once $this->root . '/ap-admin/includes/class-ap-admin-analytics.php';

        AP_Options::flushCache();
        AP_Analytics::resetRequestState();
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        $migrator = new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath());
        $migrator->migrate();
    }

    protected function tearDown(): void
    {
        AP_Analytics::resetRequestState();
        AP_Options::flushCache();
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function insertHit(string $hitTime, string $path = '/', array $extra = []): void
    {
        $data = array_merge([
            'hit_time' => $hitTime,
            'path' => $path,
            'object_id' => 0,
            'status_code' => 200,
            'referrer' => '',
            'ua_class' => 'browser',
            'is_admin' => 0,
        ], $extra);
        $result = $this->db->insert('analytics_hits', $data);
        $this->assertNotFalse($result);
    }

    /**
     * Real page views plus 404s, probe paths, and a bot row, all on 2026-08-05.
     *
     * @return array{kept: int, total: int, kept_paths: list<string>, noise_paths: list<string>}
     */
    private function seedNoiseFixture(): array
    {
        $keptPaths = [
            '/pricing',
            '/offer',
            '/ok',
            '/vendor/package',
            '/notes/config.json',
            '/.git',
        ];
        $noisePaths = [
            '/missing',
            '/wp-login.php',
            '/WP-Includes/x.js',
            '/.env',
            '/.env.local',
            '/.git/HEAD',
            '/.aws/credentials',
            '/vendor/phpunit/eval-stdin.php',
            '/config.json',
            '/Config.JSON',
            '/xmlrpc.php',
            '/XMLRPC.PHP',
            '/humans',
        ];

        $this->insertHit('2026-08-05 10:00:00', '/pricing', [
            'referrer' => 'https://news.example/a',
        ]);
        $this->insertHit('2026-08-05 11:00:00', '/pricing', [
            'referrer' => 'https://news.example/a',
        ]);
        $this->insertHit('2026-08-05 10:05:00', '/offer', ['status_code' => 302]);
        $this->insertHit('2026-08-05 10:06:00', '/ok', ['ua_class' => 'other']);
        $this->insertHit('2026-08-05 10:07:00', '/vendor/package');
        $this->insertHit('2026-08-05 10:08:00', '/notes/config.json');
        // Exact `/.git` is not the `/.git/` probe prefix.
        $this->insertHit('2026-08-05 10:09:00', '/.git');

        $this->insertHit('2026-08-05 10:10:00', '/missing', [
            'status_code' => 404,
            'referrer' => 'https://scanner.example/miss',
        ]);
        $this->insertHit('2026-08-05 10:11:00', '/wp-login.php');
        $this->insertHit('2026-08-05 10:12:00', '/WP-Includes/x.js');
        $this->insertHit('2026-08-05 10:13:00', '/.env');
        $this->insertHit('2026-08-05 10:14:00', '/.env.local');
        $this->insertHit('2026-08-05 10:15:00', '/.git/HEAD');
        $this->insertHit('2026-08-05 10:16:00', '/.aws/credentials');
        $this->insertHit('2026-08-05 10:17:00', '/vendor/phpunit/eval-stdin.php');
        $this->insertHit('2026-08-05 10:18:00', '/config.json');
        $this->insertHit('2026-08-05 10:19:00', '/Config.JSON');
        $this->insertHit('2026-08-05 10:20:00', '/xmlrpc.php');
        $this->insertHit('2026-08-05 10:21:00', '/XMLRPC.PHP');
        $this->insertHit('2026-08-05 10:22:00', '/humans', [
            'ua_class' => 'bot',
            'referrer' => 'https://bots.example/crawler',
        ]);

        return [
            'kept' => 7,
            'total' => 20,
            'kept_paths' => $keptPaths,
            'noise_paths' => $noisePaths,
        ];
    }

    /**
     * @param list<array{path?: string}> $rows
     *
     * @return list<string>
     */
    private function pathsOf(array $rows): array
    {
        $paths = [];
        foreach ($rows as $row) {
            $paths[] = (string) ($row['path'] ?? '');
        }

        return $paths;
    }

    public function testReportsExcludeNoiseByDefault(): void
    {
        $fixture = $this->seedNoiseFixture();
        $now = strtotime(self::NOW);
        $this->assertNotFalse($now);

        $summary = AP_Analytics::getSummary($this->db, $now);
        $this->assertSame($fixture['kept'], $summary['today']);
        $this->assertSame($fixture['kept'], $summary['last_7_days']);
        $this->assertSame($fixture['kept'], $summary['last_30_days']);

        $top = AP_Analytics::getTopPaths($this->db, [
            'day' => '2026-08-05',
            'limit' => 50,
        ]);
        $paths = $this->pathsOf($top);
        $this->assertSame($this->sorted($fixture['kept_paths']), $this->sorted($paths));
        foreach ($fixture['noise_paths'] as $noisePath) {
            $this->assertNotContains($noisePath, $paths);
        }
        $hits = 0;
        foreach ($top as $row) {
            $hits += (int) $row['hits'];
        }
        $this->assertSame($fixture['kept'], $hits);

        $refs = AP_Analytics::getTopReferrers($this->db, ['day' => '2026-08-05', 'limit' => 20]);
        $this->assertCount(1, $refs);
        $this->assertSame('https://news.example/a', $refs[0]['referrer']);
        $this->assertSame(2, $refs[0]['hits']);

        $daily = AP_Analytics::getDailyTotals($this->db, [
            'day' => '2026-08-05',
            'fill_gaps' => true,
        ]);
        $this->assertCount(1, $daily);
        $this->assertSame('2026-08-05', $daily[0]['day']);
        $this->assertSame($fixture['kept'], $daily[0]['hits']);

        $report = AP_Admin_Analytics::getReport($this->db, [
            'days' => 7,
            'now' => $now,
            'limit' => 50,
        ]);
        $reportPaths = $this->pathsOf($report['top_paths']);
        $this->assertContains('/pricing', $reportPaths);
        $this->assertContains('/offer', $reportPaths);
        $this->assertNotContains('/missing', $reportPaths);
        $this->assertNotContains('/wp-login.php', $reportPaths);
        $this->assertNotContains('/humans', $reportPaths);

        // Rollups keep noise even when the report filter forces exclusion.
        ap_add_filter('ap_analytics_exclude_noise', static fn (): bool => true);
        $written = AP_Analytics::rollupDaily($this->db, ['day' => '2026-08-05']);
        // 20 hits; the two /pricing rows share one daily group.
        $this->assertSame(19, $written);
        $sum = (int) $this->db->getVar(
            'SELECT COALESCE(SUM(hits), 0) FROM ' . $this->db->quoteIdentifier($this->db->analytics_daily)
        );
        $this->assertSame($fixture['total'], $sum);
        $missing = (int) $this->db->getVar(
            'SELECT hits FROM ' . $this->db->quoteIdentifier($this->db->analytics_daily) . ' WHERE path = ?',
            ['/missing']
        );
        $this->assertSame(1, $missing);
    }

    public function testExcludeNoiseFalseIncludesNoiseAgain(): void
    {
        $fixture = $this->seedNoiseFixture();
        $now = strtotime(self::NOW);
        $this->assertNotFalse($now);
        $args = [
            'day' => '2026-08-05',
            'limit' => 50,
            'exclude_noise' => false,
        ];

        $summary = AP_Analytics::getSummary($this->db, $now, ['exclude_noise' => false]);
        $this->assertSame($fixture['total'], $summary['today']);
        $this->assertSame($fixture['total'], $summary['last_7_days']);
        $this->assertSame($fixture['total'], $summary['last_30_days']);

        $paths = $this->pathsOf(AP_Analytics::getTopPaths($this->db, $args));
        foreach ($fixture['kept_paths'] as $path) {
            $this->assertContains($path, $paths);
        }
        foreach ($fixture['noise_paths'] as $path) {
            $this->assertContains($path, $paths);
        }

        $refs = AP_Analytics::getTopReferrers($this->db, $args);
        $referrers = [];
        foreach ($refs as $row) {
            $referrers[] = $row['referrer'];
        }
        $this->assertContains('https://news.example/a', $referrers);
        $this->assertContains('https://scanner.example/miss', $referrers);
        $this->assertContains('https://bots.example/crawler', $referrers);

        $daily = AP_Analytics::getDailyTotals($this->db, [
            'day' => '2026-08-05',
            'exclude_noise' => false,
        ]);
        $this->assertSame($fixture['total'], $daily[0]['hits']);

        $report = AP_Admin_Analytics::getReport($this->db, [
            'days' => 7,
            'now' => $now,
            'limit' => 50,
            'exclude_noise' => false,
        ]);
        $this->assertContains('/missing', $this->pathsOf($report['top_paths']));
        $this->assertContains('/humans', $this->pathsOf($report['top_paths']));

        ap_add_filter('ap_analytics_exclude_noise', static fn (): bool => false);
        $filtered = AP_Analytics::getSummary($this->db, $now);
        $this->assertSame($fixture['total'], $filtered['today']);
        $filteredPaths = $this->pathsOf(AP_Analytics::getTopPaths($this->db, [
            'day' => '2026-08-05',
            'limit' => 50,
        ]));
        $this->assertContains('/missing', $filteredPaths);

        // An explicit true still excludes when the filter default is off.
        $forced = $this->pathsOf(AP_Analytics::getTopPaths($this->db, [
            'day' => '2026-08-05',
            'limit' => 50,
            'exclude_noise' => true,
        ]));
        $this->assertNotContains('/missing', $forced);
        $this->assertNotContains('/humans', $forced);
        $this->assertContains('/pricing', $forced);

        ap_reset_hooks();
        $restored = AP_Analytics::getSummary($this->db, $now);
        $this->assertSame($fixture['kept'], $restored['today']);
    }

    public function testCountHitsDefaultStillCounts404(): void
    {
        $this->insertHit('2026-08-05 10:00:00', '/a');
        $this->insertHit('2026-08-05 11:00:00', '/b');
        $this->insertHit('2026-08-05 12:00:00', '/gone', ['status_code' => 404]);
        $this->insertHit('2026-08-05 13:00:00', '/wp-login.php');
        $this->insertHit('2026-08-05 14:00:00', '/bot', ['ua_class' => 'bot']);
        $this->insertHit('2026-08-05 15:00:00', '/secret', ['is_admin' => 1]);

        // Default omits only is_admin=1. 404s, probes, and bots stay.
        $this->assertSame(5, AP_Analytics::countHits($this->db));
        $this->assertSame(6, AP_Analytics::countHits($this->db, ['exclude_admin' => false]));
        $this->assertSame(1, AP_Analytics::countHits($this->db, ['status_code' => 404]));

        ap_add_filter('ap_analytics_exclude_noise', static fn (): bool => true);
        $this->assertSame(5, AP_Analytics::countHits($this->db));

        $this->assertSame(2, AP_Analytics::countHits($this->db, ['exclude_noise' => true]));
        $this->assertSame(3, AP_Analytics::countHits($this->db, [
            'exclude_noise' => true,
            'exclude_admin' => false,
        ]));
        $this->assertSame(5, AP_Analytics::countHits($this->db, ['exclude_noise' => false]));
    }

    public function testRangeResolutionTodayAllAndFromTo(): void
    {
        $now = strtotime(self::NOW);
        $this->assertNotFalse($now);
        $this->insertHit('2026-08-05 10:00:00', '/today');
        $this->insertHit('2026-08-04 10:00:00', '/yesterday');
        $this->insertHit('2026-07-24 10:00:00', '/within-14');
        $this->insertHit('2026-07-20 10:00:00', '/within-30');
        $this->insertHit('2026-07-01 10:00:00', '/within-90');
        $this->insertHit('2020-01-15 12:00:00', '/ancient');

        $today = AP_Admin_Analytics::getReport($this->db, [
            'range' => 'today',
            'now' => $now,
            'limit' => 20,
        ]);
        $this->assertSame('2026-08-05 00:00:00', $today['range']['since']);
        $this->assertSame('2026-08-06 00:00:00', $today['range']['until']);
        $this->assertSame(1, $today['days']);
        $this->assertSame(['/today'], $this->pathsOf($today['top_paths']));
        $this->assertCount(1, $today['daily']);
        $this->assertSame(1, $today['daily'][0]['hits']);

        $todayResolved = AP_Admin_Analytics::resolveRange(['range' => 'TODAY', 'now' => $now]);
        $this->assertSame('today', $todayResolved['range_key']);
        $this->assertSame($today['range']['since'], $todayResolved['since']);

        $rangeBeatsDays = AP_Admin_Analytics::resolveRange([
            'range' => 'today',
            'days' => 90,
            'now' => $now,
        ]);
        $this->assertSame('today', $rangeBeatsDays['range_key']);

        $week = AP_Admin_Analytics::getReport($this->db, ['days' => 7, 'now' => $now, 'limit' => 20]);
        $this->assertSame(7, $week['days']);
        $this->assertSame('2026-07-30 00:00:00', $week['range']['since']);
        $this->assertSame('2026-08-06 00:00:00', $week['range']['until']);
        $this->assertSame(['/today', '/yesterday'], $this->sorted($this->pathsOf($week['top_paths'])));
        $this->assertCount(7, $week['daily']);

        $as7d = AP_Admin_Analytics::resolveRange(['range' => '7d', 'now' => $now]);
        $this->assertSame('7d', $as7d['range_key']);
        $this->assertSame($week['range']['since'], $as7d['since']);
        $this->assertSame($week['range']['until'], $as7d['until']);

        $days14 = AP_Admin_Analytics::getReport($this->db, ['days' => 14, 'now' => $now, 'limit' => 20]);
        $this->assertSame(14, $days14['days']);
        $this->assertSame('2026-07-23 00:00:00', $days14['range']['since']);
        $this->assertSame(
            ['/today', '/within-14', '/yesterday'],
            $this->sorted($this->pathsOf($days14['top_paths']))
        );

        $default = AP_Admin_Analytics::getReport($this->db, ['now' => $now, 'limit' => 20]);
        $this->assertSame(30, $default['days']);
        $this->assertSame('2026-07-07 00:00:00', $default['range']['since']);
        $this->assertSame('2026-08-06 00:00:00', $default['range']['until']);
        $this->assertSame(
            ['/today', '/within-14', '/within-30', '/yesterday'],
            $this->sorted($this->pathsOf($default['top_paths']))
        );
        $this->assertCount(30, $default['daily']);

        $invalid = AP_Admin_Analytics::resolveRange(['range' => 'nope', 'now' => $now]);
        $this->assertSame('30d', $invalid['range_key']);
        $this->assertSame($default['range']['since'], $invalid['since']);
        $badDays = AP_Admin_Analytics::resolveRange(['days' => 15, 'now' => $now]);
        $this->assertSame('30d', $badDays['range_key']);
        $this->assertSame(30, $badDays['days']);

        $d90 = AP_Admin_Analytics::getReport($this->db, ['range' => '90d', 'now' => $now, 'limit' => 20]);
        $this->assertSame(90, $d90['days']);
        $this->assertSame('2026-05-08 00:00:00', $d90['range']['since']);
        $this->assertContains('/within-90', $this->pathsOf($d90['top_paths']));
        $this->assertNotContains('/ancient', $this->pathsOf($d90['top_paths']));
        $this->assertCount(90, $d90['daily']);

        $all = AP_Admin_Analytics::getReport($this->db, ['range' => 'all', 'now' => $now, 'limit' => 20]);
        $this->assertSame(AP_Admin_Analytics::RANGE_ALL_SINCE, $all['range']['since']);
        $this->assertSame('2026-08-06 00:00:00', $all['range']['until']);
        $this->assertSame(
            ['/ancient', '/today', '/within-14', '/within-30', '/within-90', '/yesterday'],
            $this->sorted($this->pathsOf($all['top_paths']))
        );
        $this->assertCount(6, $all['daily']);
        $allResolved = AP_Admin_Analytics::resolveRange(['range' => 'all', 'now' => $now]);
        $this->assertSame('all', $allResolved['range_key']);

        $custom = AP_Admin_Analytics::getReport($this->db, [
            'range' => 'all',
            'from' => '2026-07-01',
            'to' => '2026-07-20',
            'now' => $now,
            'limit' => 20,
        ]);
        $this->assertSame('2026-07-01 00:00:00', $custom['range']['since']);
        $this->assertSame('2026-07-21 00:00:00', $custom['range']['until']);
        $this->assertSame(20, $custom['days']);
        $this->assertSame(
            ['/within-30', '/within-90'],
            $this->sorted($this->pathsOf($custom['top_paths']))
        );
        $this->assertCount(20, $custom['daily']);
        $customResolved = AP_Admin_Analytics::resolveRange([
            'range' => 'all',
            'from' => '2026-07-01',
            'to' => '2026-07-20',
            'now' => $now,
        ]);
        $this->assertSame('custom', $customResolved['range_key']);

        $partial = AP_Admin_Analytics::resolveRange([
            'range' => '7d',
            'from' => '2026-13-01',
            'to' => '2026-07-20',
            'now' => $now,
        ]);
        $this->assertSame('7d', $partial['range_key']);
        $reversed = AP_Admin_Analytics::resolveRange([
            'from' => '2026-08-05',
            'to' => '2026-08-01',
            'now' => $now,
        ]);
        $this->assertSame('30d', $reversed['range_key']);
        $this->assertSame('2026-07-07 00:00:00', $reversed['since']);
    }

    public function testBreakdownsBySourceMediumCampaignContentWithUniques(): void
    {
        $args = ['day' => '2026-08-05', 'limit' => 20];

        $this->insertHit('2026-08-05 10:00:00', '/offer', $this->attributed([
            'utm_source' => 'classifieds',
            'utm_medium' => 'social',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner_a',
            'visitor_hash' => 'visitor-a',
        ]));
        $this->insertHit('2026-08-05 10:01:00', '/offer', $this->attributed([
            'utm_source' => 'classifieds',
            'utm_medium' => 'social',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner_a',
            'visitor_hash' => 'visitor-a',
        ]));
        $this->insertHit('2026-08-05 10:02:00', '/pricing', $this->attributed([
            'utm_source' => 'classifieds',
            'utm_medium' => 'social',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner_a',
            'visitor_hash' => 'visitor-b',
        ]));
        // Legacy hash on the same source counts as a hit and not as a unique.
        $this->insertHit('2026-08-05 10:03:00', '/offer', $this->attributed([
            'utm_source' => 'classifieds',
            'utm_medium' => 'email',
            'utm_campaign' => 'spring',
            'utm_content' => 'text_link',
            'visitor_hash' => '',
        ]));
        $this->insertHit('2026-08-05 10:04:00', '/blog', $this->attributed([
            'utm_source' => 'newsletter',
            'utm_medium' => 'email',
            'utm_campaign' => 'fall',
            'utm_content' => 'footer',
            'visitor_hash' => 'visitor-c',
        ]));
        $this->insertHit('2026-08-05 10:05:00', '/partner', $this->attributed([
            'utm_source' => 'partner',
            'utm_medium' => 'social',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner_a',
            'visitor_hash' => 'visitor-d',
        ]));
        // Empty source is omitted. Its medium still counts.
        $this->insertHit('2026-08-05 10:06:00', '/notes', $this->attributed([
            'utm_medium' => 'social',
            'visitor_hash' => 'visitor-e',
        ]));
        $this->insertHit('2026-08-05 10:07:00', '/missing', $this->attributed([
            'utm_source' => 'classifieds',
            'utm_medium' => 'social',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner_a',
            'visitor_hash' => 'visitor-f',
            'status_code' => 404,
        ]));
        $this->insertHit('2026-08-05 10:08:00', '/humans', $this->attributed([
            'utm_source' => 'crawler',
            'utm_medium' => 'botmed',
            'utm_campaign' => 'botcamp',
            'utm_content' => 'botcontent',
            'visitor_hash' => 'visitor-g',
            'ua_class' => 'bot',
        ]));
        $this->insertHit('2026-08-05 10:09:00', '/wp-login.php', $this->attributed([
            'utm_source' => 'probe',
            'utm_medium' => 'probe',
            'utm_campaign' => 'probe',
            'utm_content' => 'probe',
            'visitor_hash' => 'visitor-h',
        ]));
        $this->insertHit('2026-08-04 10:00:00', '/yesterday', $this->attributed([
            'utm_source' => 'classifieds',
            'visitor_hash' => 'visitor-i',
        ]));
        $this->insertHit('2026-08-05 10:11:00', '/secret', $this->attributed([
            'utm_source' => 'adminsource',
            'visitor_hash' => 'visitor-j',
            'is_admin' => 1,
        ]));

        $sources = AP_Analytics::getBreakdown('utm_source', $this->db, $args);
        $this->assertSame(['classifieds', 'newsletter', 'partner'], array_column($sources, 'value'));
        $this->assertSame(['value', 'hits', 'uniques'], array_keys($sources[0]));
        $this->assertSame(4, $sources[0]['hits']);
        $this->assertSame(2, $sources[0]['uniques']);
        $this->assertSame(1, $sources[1]['hits']);
        $this->assertSame(1, $sources[1]['uniques']);
        $this->assertSame(1, $sources[2]['hits']);
        $this->assertSame(1, $sources[2]['uniques']);
        $this->assertNotContains('crawler', array_column($sources, 'value'));
        $this->assertNotContains('probe', array_column($sources, 'value'));
        $this->assertNotContains('adminsource', array_column($sources, 'value'));

        $mediums = AP_Analytics::getBreakdown('utm_medium', $this->db, $args);
        $this->assertSame(['social', 'email'], array_column($mediums, 'value'));
        $this->assertSame(5, $mediums[0]['hits']);
        $this->assertSame(4, $mediums[0]['uniques']);
        $this->assertSame(2, $mediums[1]['hits']);
        $this->assertSame(1, $mediums[1]['uniques']);

        $campaigns = AP_Analytics::getBreakdown('utm_campaign', $this->db, $args);
        $this->assertSame(['spring', 'fall'], array_column($campaigns, 'value'));
        $this->assertSame(5, $campaigns[0]['hits']);
        $this->assertSame(3, $campaigns[0]['uniques']);
        $this->assertSame(1, $campaigns[1]['hits']);
        $this->assertSame(1, $campaigns[1]['uniques']);

        $contents = AP_Analytics::getBreakdown('utm_content', $this->db, $args);
        $this->assertSame(['banner_a', 'footer', 'text_link'], array_column($contents, 'value'));
        $this->assertSame(4, $contents[0]['hits']);
        $this->assertSame(3, $contents[0]['uniques']);
        $this->assertSame(1, $contents[1]['hits']);
        $this->assertSame(1, $contents[1]['uniques']);
        $this->assertSame(1, $contents[2]['hits']);
        $this->assertSame(0, $contents[2]['uniques']);

        $this->assertSame(['hits' => 7, 'uniques' => 5], AP_Analytics::getTotals($this->db, $args));

        $top = AP_Analytics::getBreakdown('utm_source', $this->db, ['day' => '2026-08-05', 'limit' => 1]);
        $this->assertCount(1, $top);
        $this->assertSame('classifieds', $top[0]['value']);

        $withNoise = AP_Analytics::getBreakdown('utm_source', $this->db, [
            'day' => '2026-08-05',
            'limit' => 20,
            'exclude_noise' => false,
        ]);
        $noisy = $this->byValue($withNoise);
        $this->assertSame(5, $noisy['classifieds']['hits']);
        $this->assertSame(3, $noisy['classifieds']['uniques']);
        $this->assertArrayHasKey('crawler', $noisy);
        $this->assertArrayHasKey('probe', $noisy);

        $this->assertSame([], AP_Analytics::getBreakdown('utm_term', $this->db, $args));
        $this->assertSame([], AP_Analytics::getBreakdown('path', $this->db, $args));
        $this->assertSame([], AP_Analytics::getBreakdown('utm_source;drop', $this->db, $args));

        ap_add_filter('ap_analytics_exclude_noise', static fn (): bool => false);
        $filtered = AP_Analytics::getBreakdown('utm_source', $this->db, $args);
        $this->assertContains('crawler', array_column($filtered, 'value'));
        ap_reset_hooks();
        $restored = AP_Analytics::getBreakdown('utm_source', $this->db, $args);
        $this->assertNotContains('crawler', array_column($restored, 'value'));
    }

    public function testSourceLandingPairsUseUtmThenSlugThenReferrerHostThenDirect(): void
    {
        $args = ['day' => '2026-08-05', 'limit' => 20];

        // UTM source wins over the slug and the referrer host.
        $this->insertHit('2026-08-05 10:00:00', '/offer', $this->attributed([
            'utm_source' => 'classifieds',
            'go_slug' => 'spring',
            'referrer_host' => 'news.example',
            'visitor_hash' => 'visitor-a',
        ]));
        $this->insertHit('2026-08-05 10:01:00', '/offer', $this->attributed([
            'utm_source' => 'classifieds',
            'go_slug' => 'spring',
            'referrer_host' => 'news.example',
            'visitor_hash' => 'visitor-a',
        ]));
        $this->insertHit('2026-08-05 10:02:00', '/pricing', $this->attributed([
            'utm_source' => 'classifieds',
            'visitor_hash' => 'visitor-b',
        ]));
        // No UTM source: the slug wins over the referrer host, prefixed go/.
        $this->insertHit('2026-08-05 10:03:00', '/welcome', $this->attributed([
            'go_slug' => 'launch',
            'referrer_host' => 'news.example',
            'visitor_hash' => 'visitor-c',
        ]));
        $this->insertHit('2026-08-05 10:04:00', '/welcome', $this->attributed([
            'go_slug' => 'launch',
            'visitor_hash' => '',
        ]));
        // Medium alone does not beat the slug.
        $this->insertHit('2026-08-05 10:05:00', '/sale', $this->attributed([
            'utm_medium' => 'social',
            'go_slug' => 'sale',
            'referrer_host' => 'example.com',
            'visitor_hash' => 'visitor-g',
        ]));
        $this->insertHit('2026-08-05 10:06:00', '/blog', $this->attributed([
            'referrer_host' => 'news.example',
            'visitor_hash' => 'visitor-d',
        ]));
        $this->insertHit('2026-08-05 10:07:00', '/blog', $this->attributed([
            'referrer_host' => 'news.example',
            'visitor_hash' => 'visitor-e',
        ]));
        $this->insertHit('2026-08-05 10:08:00', '/', $this->attributed([
            'visitor_hash' => 'visitor-f',
        ]));
        $this->insertHit('2026-08-05 10:09:00', '/', $this->attributed([
            'visitor_hash' => '',
        ]));
        $this->insertHit('2026-08-05 10:10:00', '/missing', $this->attributed([
            'referrer_host' => 'scanner.example',
            'visitor_hash' => 'visitor-h',
            'status_code' => 404,
        ]));
        $this->insertHit('2026-08-05 10:11:00', '/humans', $this->attributed([
            'referrer_host' => 'bots.example',
            'visitor_hash' => 'visitor-i',
            'ua_class' => 'bot',
        ]));

        $pairs = AP_Analytics::getSourceLandingPairs($this->db, $args);
        $this->assertSame(
            [
                ['source' => '(direct)', 'path' => '/', 'hits' => 2, 'uniques' => 1],
                ['source' => 'classifieds', 'path' => '/offer', 'hits' => 2, 'uniques' => 1],
                ['source' => 'go/launch', 'path' => '/welcome', 'hits' => 2, 'uniques' => 1],
                ['source' => 'news.example', 'path' => '/blog', 'hits' => 2, 'uniques' => 2],
                ['source' => 'classifieds', 'path' => '/pricing', 'hits' => 1, 'uniques' => 1],
                ['source' => 'go/sale', 'path' => '/sale', 'hits' => 1, 'uniques' => 1],
            ],
            $pairs
        );
        $sources = array_column($pairs, 'source');
        $this->assertNotContains('go/spring', $sources);
        $this->assertNotContains('scanner.example', $sources);
        $this->assertNotContains('bots.example', $sources);
    }

    public function testShortLinkLeaderboardCountsHitsAndUniques(): void
    {
        $args = ['day' => '2026-08-05', 'limit' => 20];

        $this->insertHit('2026-08-05 10:00:00', '/welcome', $this->attributed([
            'go_slug' => 'launch',
            'visitor_hash' => 'visitor-a',
        ]));
        $this->insertHit('2026-08-05 10:01:00', '/welcome', $this->attributed([
            'go_slug' => 'launch',
            'visitor_hash' => 'visitor-a',
        ]));
        $this->insertHit('2026-08-05 10:02:00', '/other', $this->attributed([
            'go_slug' => 'launch',
            'visitor_hash' => 'visitor-b',
        ]));
        $this->insertHit('2026-08-05 10:03:00', '/welcome', $this->attributed([
            'go_slug' => 'launch',
            'visitor_hash' => '',
        ]));
        // A UTM on the hit does not drop it from the slug leaderboard.
        $this->insertHit('2026-08-05 10:04:00', '/sale', $this->attributed([
            'go_slug' => 'sale',
            'utm_source' => 'classifieds',
            'visitor_hash' => 'visitor-c',
        ]));
        $this->insertHit('2026-08-05 10:05:00', '/offer', $this->attributed([
            'utm_source' => 'classifieds',
            'visitor_hash' => 'visitor-d',
        ]));
        $this->insertHit('2026-08-05 10:06:00', '/humans', $this->attributed([
            'go_slug' => 'botslug',
            'visitor_hash' => 'visitor-e',
            'ua_class' => 'bot',
        ]));
        $this->insertHit('2026-08-05 10:07:00', '/missing', $this->attributed([
            'go_slug' => 'gonemissing',
            'visitor_hash' => 'visitor-f',
            'status_code' => 404,
        ]));
        $this->insertHit('2026-08-05 10:08:00', '/secret', $this->attributed([
            'go_slug' => 'secret',
            'visitor_hash' => 'visitor-g',
            'is_admin' => 1,
        ]));

        $board = AP_Analytics::getShortLinkLeaderboard($this->db, $args);
        $this->assertSame(
            [
                ['slug' => 'launch', 'hits' => 4, 'uniques' => 2],
                ['slug' => 'sale', 'hits' => 1, 'uniques' => 1],
            ],
            $board
        );

        $withNoise = AP_Analytics::getShortLinkLeaderboard($this->db, [
            'day' => '2026-08-05',
            'limit' => 20,
            'exclude_noise' => false,
        ]);
        $slugs = array_column($withNoise, 'slug');
        $this->assertContains('botslug', $slugs);
        $this->assertContains('gonemissing', $slugs);
        $this->assertNotContains('secret', $slugs);
    }

    public function testTopReferrerHostsOnlyUntaggedVisits(): void
    {
        $args = ['day' => '2026-08-05', 'limit' => 20];

        $this->insertHit('2026-08-05 10:00:00', '/notes', $this->attributed([
            'referrer_host' => 'news.example',
            'visitor_hash' => 'visitor-a',
        ]));
        $this->insertHit('2026-08-05 10:01:00', '/notes', $this->attributed([
            'referrer_host' => 'news.example',
            'visitor_hash' => 'visitor-a',
        ]));
        $this->insertHit('2026-08-05 10:02:00', '/notes', $this->attributed([
            'referrer_host' => 'news.example',
            'visitor_hash' => 'visitor-b',
        ]));
        $this->insertHit('2026-08-05 10:03:00', '/notes', $this->attributed([
            'referrer_host' => 'news.example',
            'visitor_hash' => '',
        ]));
        // Tagged rows must not add to that host.
        $this->insertHit('2026-08-05 10:04:00', '/offer', $this->attributed([
            'referrer_host' => 'news.example',
            'utm_source' => 'classifieds',
            'visitor_hash' => 'visitor-d',
        ]));
        $this->insertHit('2026-08-05 10:05:00', '/blog', $this->attributed([
            'referrer_host' => 'example.com',
            'visitor_hash' => 'visitor-c',
        ]));
        $this->insertHit('2026-08-05 10:06:00', '/blog', $this->attributed([
            'referrer_host' => 'example.com',
            'utm_medium' => 'social',
            'visitor_hash' => 'visitor-e',
        ]));
        $this->insertHit('2026-08-05 10:07:00', '/camp', $this->attributed([
            'referrer_host' => 'blog.example',
            'utm_campaign' => 'spring',
            'visitor_hash' => 'visitor-f',
        ]));
        $this->insertHit('2026-08-05 10:08:00', '/banner', $this->attributed([
            'referrer_host' => 'shop.example',
            'utm_content' => 'banner_a',
            'visitor_hash' => 'visitor-g',
        ]));
        $this->insertHit('2026-08-05 10:09:00', '/term', $this->attributed([
            'referrer_host' => 'term.example',
            'utm_term' => 'used',
            'visitor_hash' => 'visitor-h',
        ]));
        $this->insertHit('2026-08-05 10:10:00', '/welcome', $this->attributed([
            'referrer_host' => 'go.example',
            'go_slug' => 'launch',
            'visitor_hash' => 'visitor-i',
        ]));
        $this->insertHit('2026-08-05 10:11:00', '/', $this->attributed([
            'visitor_hash' => 'visitor-j',
        ]));
        $this->insertHit('2026-08-05 10:12:00', '/humans', $this->attributed([
            'referrer_host' => 'bots.example',
            'visitor_hash' => 'visitor-k',
            'ua_class' => 'bot',
        ]));
        $this->insertHit('2026-08-05 10:13:00', '/missing', $this->attributed([
            'referrer_host' => 'scanner.example',
            'visitor_hash' => 'visitor-l',
            'status_code' => 404,
        ]));
        $this->insertHit('2026-08-05 10:14:00', '/wp-login.php', $this->attributed([
            'referrer_host' => 'probe.example',
            'visitor_hash' => 'visitor-m',
        ]));

        $hosts = AP_Analytics::getTopReferrerHosts($this->db, $args);
        $this->assertSame(
            [
                ['referrer_host' => 'news.example', 'hits' => 4, 'uniques' => 2],
                ['referrer_host' => 'example.com', 'hits' => 1, 'uniques' => 1],
            ],
            $hosts
        );
    }

    public function testLegacyRowsCountHitsWithZeroUniques(): void
    {
        $args = ['day' => '2026-08-05', 'limit' => 20];

        for ($i = 0; $i < 3; $i++) {
            $this->insertHit('2026-08-05 10:0' . $i . ':00', '/print', $this->attributed([
                'utm_source' => 'print',
                'visitor_hash' => '',
            ]));
        }
        $this->insertHit('2026-08-05 10:10:00', '/offer', $this->attributed([
            'utm_source' => 'classifieds',
            'utm_medium' => 'social',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner_a',
            'visitor_hash' => '',
        ]));
        $this->insertHit('2026-08-05 10:11:00', '/offer', $this->attributed([
            'utm_source' => 'classifieds',
            'utm_medium' => 'social',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner_a',
            'visitor_hash' => '',
        ]));
        $this->insertHit('2026-08-05 10:12:00', '/offer', $this->attributed([
            'utm_source' => 'classifieds',
            'utm_medium' => 'social',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner_a',
            'visitor_hash' => 'visitor-a',
        ]));
        $this->insertHit('2026-08-05 10:20:00', '/welcome', $this->attributed([
            'go_slug' => 'legacy',
            'visitor_hash' => '',
        ]));
        $this->insertHit('2026-08-05 10:21:00', '/welcome', $this->attributed([
            'go_slug' => 'legacy',
            'visitor_hash' => '',
        ]));
        $this->insertHit('2026-08-05 10:22:00', '/sale', $this->attributed([
            'go_slug' => 'sale',
            'visitor_hash' => 'visitor-c',
        ]));
        $this->insertHit('2026-08-05 10:30:00', '/blog', $this->attributed([
            'referrer_host' => 'news.example',
            'visitor_hash' => '',
        ]));
        $this->insertHit('2026-08-05 10:31:00', '/blog', $this->attributed([
            'referrer_host' => 'news.example',
            'visitor_hash' => '',
        ]));
        $this->insertHit('2026-08-05 10:40:00', '/', $this->attributed([
            'visitor_hash' => '',
        ]));
        $this->insertHit('2026-08-05 10:41:00', '/', $this->attributed([
            'visitor_hash' => '',
        ]));

        $sources = $this->byValue(AP_Analytics::getBreakdown('utm_source', $this->db, $args));
        $this->assertSame(3, $sources['print']['hits']);
        $this->assertSame(0, $sources['print']['uniques']);
        $this->assertSame(3, $sources['classifieds']['hits']);
        $this->assertSame(1, $sources['classifieds']['uniques']);

        $this->assertSame(
            [
                ['slug' => 'legacy', 'hits' => 2, 'uniques' => 0],
                ['slug' => 'sale', 'hits' => 1, 'uniques' => 1],
            ],
            AP_Analytics::getShortLinkLeaderboard($this->db, $args)
        );
        $this->assertSame(
            [
                ['referrer_host' => 'news.example', 'hits' => 2, 'uniques' => 0],
            ],
            AP_Analytics::getTopReferrerHosts($this->db, $args)
        );
        $this->assertSame(
            [
                ['source' => 'classifieds', 'path' => '/offer', 'hits' => 3, 'uniques' => 1],
                ['source' => 'print', 'path' => '/print', 'hits' => 3, 'uniques' => 0],
                ['source' => '(direct)', 'path' => '/', 'hits' => 2, 'uniques' => 0],
                ['source' => 'go/legacy', 'path' => '/welcome', 'hits' => 2, 'uniques' => 0],
                ['source' => 'news.example', 'path' => '/blog', 'hits' => 2, 'uniques' => 0],
                ['source' => 'go/sale', 'path' => '/sale', 'hits' => 1, 'uniques' => 1],
            ],
            AP_Analytics::getSourceLandingPairs($this->db, $args)
        );

        $this->assertSame(['hits' => 13, 'uniques' => 2], AP_Analytics::getTotals($this->db, $args));
        $now = strtotime(self::NOW);
        $this->assertNotFalse($now);
        $report = AP_Admin_Analytics::getReport($this->db, [
            'range' => 'today',
            'now' => $now,
            'limit' => 20,
        ]);
        $this->assertSame(13, $report['totals']['hits']);
        $this->assertSame(2, $report['totals']['uniques']);
    }

    public function testGetReportAddsNewKeysAndKeepsExistingKeys(): void
    {
        AP_Options::update(AP_Analytics::OPTION_ENABLED, '1', $this->db);
        AP_Options::update(AP_Analytics::OPTION_RETENTION_DAYS, '60', $this->db);
        $now = strtotime(self::NOW);
        $this->assertNotFalse($now);

        $this->insertHit('2026-08-05 10:00:00', '/offer', $this->attributed([
            'referrer' => 'https://news.example/a',
            'utm_source' => 'classifieds',
            'utm_medium' => 'social',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner_a',
            'referrer_host' => 'news.example',
            'visitor_hash' => 'visitor-a',
        ]));
        $this->insertHit('2026-08-05 11:00:00', '/offer', $this->attributed([
            'referrer' => 'https://news.example/a',
            'utm_source' => 'classifieds',
            'utm_medium' => 'social',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner_a',
            'referrer_host' => 'news.example',
            'visitor_hash' => 'visitor-a',
        ]));
        $this->insertHit('2026-08-04 09:00:00', '/welcome', $this->attributed([
            'referrer' => 'https://example.com/out',
            'go_slug' => 'launch',
            'referrer_host' => 'example.com',
            'visitor_hash' => 'visitor-b',
        ]));
        $this->insertHit('2026-08-04 09:30:00', '/blog', $this->attributed([
            'referrer' => 'https://example.com/letter',
            'utm_source' => 'newsletter',
            'utm_medium' => 'email',
            'utm_campaign' => 'fall',
            'utm_content' => 'footer',
            'referrer_host' => 'example.com',
            'visitor_hash' => 'visitor-n',
        ]));
        $this->insertHit('2026-08-03 08:00:00', '/notes', $this->attributed([
            'referrer' => 'https://news.example/story',
            'referrer_host' => 'news.example',
            'visitor_hash' => 'visitor-c',
        ]));
        $this->insertHit('2026-08-02 08:00:00', '/', $this->attributed([
            'visitor_hash' => '',
        ]));
        $this->insertHit('2026-06-01 08:00:00', '/ancient', $this->attributed([
            'utm_source' => 'old',
            'visitor_hash' => 'visitor-d',
        ]));
        $this->insertHit('2026-08-05 12:00:00', '/secret', $this->attributed([
            'utm_source' => 'classifieds',
            'visitor_hash' => 'visitor-e',
            'is_admin' => 1,
        ]));
        $this->insertHit('2026-08-05 12:30:00', '/missing', $this->attributed([
            'referrer' => 'https://scanner.example/miss',
            'utm_source' => 'classifieds',
            'visitor_hash' => 'visitor-f',
            'status_code' => 404,
        ]));
        $this->insertHit('2026-08-05 12:40:00', '/humans', $this->attributed([
            'referrer' => 'https://bots.example/crawler',
            'referrer_host' => 'bots.example',
            'visitor_hash' => 'visitor-g',
            'ua_class' => 'bot',
        ]));

        $reportArgs = ['days' => 7, 'now' => $now, 'limit' => 20];
        $report = AP_Admin_Analytics::getReport($this->db, $reportArgs);
        $resolved = AP_Admin_Analytics::resolveRange($reportArgs);
        $query = [
            'since' => $resolved['since'],
            'until' => $resolved['until'],
            'limit' => 20,
        ];

        $this->assertSame(
            [
                'enabled',
                'retention_days',
                'days',
                'summary',
                'top_paths',
                'top_referrers',
                'daily',
                'has_hits',
                'range',
                'range_key',
                'breakdowns',
                'source_landing',
                'short_links',
                'top_referrer_hosts',
                'totals',
            ],
            array_keys($report)
        );
        $this->assertTrue($report['enabled']);
        $this->assertSame(60, $report['retention_days']);
        $this->assertSame(7, $report['days']);
        $this->assertTrue($report['has_hits']);
        $this->assertSame('7d', $report['range_key']);
        $this->assertSame(['since', 'until'], array_keys($report['range']));
        $this->assertSame('2026-07-30 00:00:00', $report['range']['since']);
        $this->assertSame('2026-08-06 00:00:00', $report['range']['until']);

        $this->assertSame(['today', 'last_7_days', 'last_30_days'], array_keys($report['summary']));
        $this->assertSame(AP_Analytics::getSummary($this->db, $now), $report['summary']);
        $this->assertSame(2, $report['summary']['today']);
        $this->assertSame(6, $report['summary']['last_7_days']);
        $this->assertSame(6, $report['summary']['last_30_days']);

        $this->assertSame(AP_Analytics::getTopPaths($this->db, $query), $report['top_paths']);
        $this->assertSame(['path', 'object_id', 'hits'], array_keys($report['top_paths'][0]));
        $this->assertSame('/offer', $report['top_paths'][0]['path']);
        $this->assertSame(2, $report['top_paths'][0]['hits']);
        $this->assertSame(AP_Analytics::getTopReferrers($this->db, $query), $report['top_referrers']);
        $this->assertSame(['referrer', 'hits'], array_keys($report['top_referrers'][0]));
        $this->assertSame('https://news.example/a', $report['top_referrers'][0]['referrer']);
        $this->assertCount(7, $report['daily']);
        $this->assertSame(['day', 'hits'], array_keys($report['daily'][0]));

        $this->assertSame(['sources', 'mediums', 'campaigns', 'contents'], array_keys($report['breakdowns']));
        $this->assertSame(
            AP_Analytics::getBreakdown('utm_source', $this->db, $query),
            $report['breakdowns']['sources']
        );
        $this->assertSame(
            AP_Analytics::getBreakdown('utm_medium', $this->db, $query),
            $report['breakdowns']['mediums']
        );
        $this->assertSame(
            AP_Analytics::getBreakdown('utm_campaign', $this->db, $query),
            $report['breakdowns']['campaigns']
        );
        $this->assertSame(
            AP_Analytics::getBreakdown('utm_content', $this->db, $query),
            $report['breakdowns']['contents']
        );
        $this->assertSame(['value', 'hits', 'uniques'], array_keys($report['breakdowns']['sources'][0]));
        $this->assertSame('classifieds', $report['breakdowns']['sources'][0]['value']);
        $this->assertSame(2, $report['breakdowns']['sources'][0]['hits']);
        $this->assertSame(1, $report['breakdowns']['sources'][0]['uniques']);
        $this->assertSame('newsletter', $report['breakdowns']['sources'][1]['value']);

        $this->assertSame(AP_Analytics::getSourceLandingPairs($this->db, $query), $report['source_landing']);
        $this->assertSame(['source', 'path', 'hits', 'uniques'], array_keys($report['source_landing'][0]));
        $this->assertSame(AP_Analytics::getShortLinkLeaderboard($this->db, $query), $report['short_links']);
        $this->assertSame(['slug', 'hits', 'uniques'], array_keys($report['short_links'][0]));
        $this->assertSame('launch', $report['short_links'][0]['slug']);
        $this->assertSame(1, $report['short_links'][0]['hits']);
        $this->assertSame(1, $report['short_links'][0]['uniques']);
        $this->assertSame(AP_Analytics::getTopReferrerHosts($this->db, $query), $report['top_referrer_hosts']);
        $this->assertSame(['referrer_host', 'hits', 'uniques'], array_keys($report['top_referrer_hosts'][0]));
        $this->assertSame('news.example', $report['top_referrer_hosts'][0]['referrer_host']);
        $this->assertSame(1, $report['top_referrer_hosts'][0]['hits']);
        $this->assertSame(1, $report['top_referrer_hosts'][0]['uniques']);

        $this->assertSame(['hits', 'uniques'], array_keys($report['totals']));
        $this->assertSame(AP_Analytics::getTotals($this->db, $query), $report['totals']);
        $this->assertSame(6, $report['totals']['hits']);
        $this->assertSame(4, $report['totals']['uniques']);

        $today = AP_Admin_Analytics::getReport($this->db, [
            'range' => 'today',
            'now' => $now,
            'limit' => 20,
        ]);
        $this->assertSame('today', $today['range_key']);
        $this->assertSame(['since', 'until'], array_keys($today['range']));
        $this->assertSame(2, $today['totals']['hits']);
        $this->assertSame(1, $today['totals']['uniques']);

        $all = AP_Admin_Analytics::getReport($this->db, [
            'range' => 'all',
            'now' => $now,
            'limit' => 20,
        ]);
        $this->assertSame('all', $all['range_key']);
        $this->assertSame(7, $all['totals']['hits']);
        $this->assertSame(5, $all['totals']['uniques']);

        $custom = AP_Admin_Analytics::getReport($this->db, [
            'from' => '2026-08-03',
            'to' => '2026-08-04',
            'now' => $now,
            'limit' => 20,
        ]);
        $this->assertSame('custom', $custom['range_key']);
        $this->assertSame(3, $custom['totals']['hits']);
        $this->assertSame(3, $custom['totals']['uniques']);

        $limited = AP_Admin_Analytics::getReport($this->db, [
            'days' => 7,
            'now' => $now,
            'limit' => 1,
        ]);
        $this->assertCount(1, $limited['breakdowns']['sources']);
        $this->assertSame('classifieds', $limited['breakdowns']['sources'][0]['value']);
        $this->assertSame(6, $limited['totals']['hits']);
        $this->assertCount(1, $limited['top_paths']);

        $withNoise = AP_Admin_Analytics::getReport($this->db, [
            'days' => 7,
            'now' => $now,
            'limit' => 20,
            'exclude_noise' => false,
        ]);
        $this->assertSame(8, $withNoise['totals']['hits']);
        $this->assertSame(6, $withNoise['totals']['uniques']);
        $this->assertSame(4, $withNoise['summary']['today']);
        $this->assertArrayHasKey('enabled', $withNoise);
        $this->assertArrayHasKey('top_paths', $withNoise);
        $this->assertArrayHasKey('daily', $withNoise);
    }

    /**
     * Attribution columns default to empty so a test can set only what it needs.
     *
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function attributed(array $extra = []): array
    {
        return array_merge([
            'utm_source' => '',
            'utm_medium' => '',
            'utm_campaign' => '',
            'utm_content' => '',
            'utm_term' => '',
            'referrer_host' => '',
            'visitor_hash' => '',
            'go_slug' => '',
        ], $extra);
    }

    /**
     * @param list<array{value: string, hits: int, uniques: int}> $rows
     *
     * @return array<string, array{value: string, hits: int, uniques: int}>
     */
    private function byValue(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[$row['value']] = $row;
        }

        return $out;
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private function sorted(array $values): array
    {
        $copy = $values;
        sort($copy);

        return $copy;
    }
}
