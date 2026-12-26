<?php

/**
 * ACP Analytics screen: marketing range selector and attribution tables.
 *
 * SPEC D12: Today, 7d, 14d, 30d, 90d, All time, From / To, totals, the four
 * breakdowns (Value, Hits, Uniques), Source x Landing Page, the short-link
 * leaderboard, top referrer hosts, the muted noise note, and a short-links
 * link. Text from hit rows is escaped.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Admin;

use AP_Admin_Analytics;
use AP_Analytics;
use AP_DB;
use AP_Migrator;
use AP_Options;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Admin_Analytics::class)]
final class AdminAnalyticsAttributionScreenTest extends TestCase
{
    private string $root;

    private AP_DB $db;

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

    public function testScreenShowsRangeSelectorAndBreakdownTables(): void
    {
        $src = (string) file_get_contents($this->root . '/ap-admin/analytics.php');

        $this->assertStringContainsString("'today' => 'Today'", $src);
        $this->assertStringContainsString("'7d' => '7d'", $src);
        $this->assertStringContainsString("'14d' => '14d'", $src);
        $this->assertStringContainsString("'30d' => '30d'", $src);
        $this->assertStringContainsString("'90d' => '90d'", $src);
        $this->assertStringContainsString("'all' => 'All time'", $src);
        $this->assertStringContainsString('ap-analytics-days-tabs', $src);
        $this->assertStringContainsString('Report window', $src);
        $this->assertStringContainsString('name="from"', $src);
        $this->assertStringContainsString('name="to"', $src);
        $this->assertStringContainsString('type="date"', $src);
        $this->assertStringContainsString('>From<', $src);
        $this->assertStringContainsString('>To<', $src);
        $this->assertStringContainsString('ap_esc_attr($fromDisplay)', $src);
        $this->assertStringContainsString('ap_esc_attr($toDisplay)', $src);
        $this->assertStringContainsString('ap_esc_html($rangeLabel)', $src);
        $this->assertStringContainsString('ap-analytics-totals', $src);
        $this->assertStringContainsString("(int) (\$totals['hits'] ?? 0)", $src);
        $this->assertStringContainsString("(int) (\$totals['uniques'] ?? 0)", $src);
        $totalsAt = strpos($src, 'ap-analytics-totals');
        $this->assertNotFalse($totalsAt);
        $totalsSnippet = substr($src, $totalsAt, 280);
        $this->assertStringContainsString('hits', $totalsSnippet);
        $this->assertStringContainsString('uniques', $totalsSnippet);
        $this->assertStringContainsString('renderAttributionTables', $src);
        $this->assertStringContainsString("AP_Admin::url('analytics-links.php')", $src);
        $this->assertStringContainsString('ap_esc_url', $src);
        $this->assertStringContainsString("'range' =>", $src);
        $this->assertStringContainsString("'from' =>", $src);
        $this->assertStringContainsString("'to' =>", $src);

        $emptyHtml = AP_Admin_Analytics::renderAttributionTables([]);
        $this->assertSame(4, substr_count($emptyHtml, '<th scope="col">Value</th>'));
        $this->assertStringContainsString('<th scope="col" class="ap-num">Hits</th>', $emptyHtml);
        $this->assertStringContainsString('<th scope="col" class="ap-num">Uniques</th>', $emptyHtml);
        $this->assertStringContainsString('>Source</h2>', $emptyHtml);
        $this->assertStringContainsString('>Medium</h2>', $emptyHtml);
        $this->assertStringContainsString('>Campaign</h2>', $emptyHtml);
        $this->assertStringContainsString('>Content</h2>', $emptyHtml);
        $this->assertStringContainsString('Source x Landing Page', $emptyHtml);
        $this->assertStringContainsString('Short link leaderboard', $emptyHtml);
        $this->assertStringContainsString('Top referrer hosts', $emptyHtml);
        $this->assertStringContainsString('No data in this range.', $emptyHtml);

        $html = AP_Admin_Analytics::renderAttributionTables($this->hostileReport());
        $this->assertStringContainsString('classifieds&lt;script&gt;', $html);
        $this->assertStringContainsString('social&quot;&#039;&lt;img&gt;', $html);
        $this->assertStringContainsString('go/&lt;xss&gt;', $html);
        $this->assertStringContainsString('/offer&lt;script&gt;', $html);
        $this->assertStringContainsString('truck&lt;svg&gt;', $html);
        $this->assertStringContainsString('news.example&lt;script&gt;', $html);
        $this->assertStringContainsString('>4</td>', $html);
        $this->assertStringContainsString('>2</td>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<svg', $html);
        $this->assertStringNotContainsString('<xss', $html);

        $now = strtotime('2026-08-05 15:00:00');
        $this->assertNotFalse($now);
        $this->insertHit('2026-08-05 10:00:00', '/offer', [
            'utm_source' => 'classifieds',
            'utm_medium' => 'social',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner',
            'utm_term' => 'truck',
            'go_slug' => 'spring',
            'referrer_host' => '',
            'visitor_hash' => str_repeat('a', 32),
        ]);
        $this->insertHit('2026-08-05 11:00:00', '/news', [
            'utm_source' => '',
            'utm_medium' => '',
            'utm_campaign' => '',
            'utm_content' => '',
            'utm_term' => '',
            'go_slug' => '',
            'referrer_host' => 'news.example',
            'visitor_hash' => str_repeat('b', 32),
        ]);
        $report = AP_Admin_Analytics::getReport($this->db, [
            'range' => 'today',
            'now' => $now,
            'limit' => 20,
        ]);
        $live = AP_Admin_Analytics::renderAttributionTables($report);
        $this->assertStringContainsString('classifieds', $live);
        $this->assertStringContainsString('social', $live);
        $this->assertStringContainsString('spring', $live);
        $this->assertStringContainsString('banner', $live);
        $this->assertStringContainsString('/offer', $live);
        $this->assertStringContainsString('news.example', $live);
        $this->assertSame(2, $report['totals']['hits']);
        $this->assertSame(2, $report['totals']['uniques']);
        $this->assertStringNotContainsString('<script', $live);
    }

    public function testScreenNotesNoiseExclusion(): void
    {
        $src = (string) file_get_contents($this->root . '/ap-admin/analytics.php');
        $note = 'Not-found (404), scanner and bot requests are left out of these counts.';
        $at = strpos($src, 'ap-analytics-noise-note');
        $this->assertNotFalse($at);
        $open = strrpos(substr($src, 0, $at), '<p ');
        $this->assertNotFalse($open);
        $close = strpos($src, '</p>', $at);
        $this->assertNotFalse($close);
        $snippet = substr($src, $open, $close - $open);
        $this->assertStringContainsString('class="ap-muted ap-analytics-noise-note"', $snippet);
        $this->assertStringContainsString($note, $snippet);
        $this->assertStringNotContainsString('<?php', $snippet);
    }

    /**
     * Values that must be escaped before they reach the page.
     *
     * @return array<string, mixed>
     */
    private function hostileReport(): array
    {
        return [
            'breakdowns' => [
                'sources' => [
                    ['value' => 'classifieds<script>', 'hits' => 4, 'uniques' => 2],
                ],
                'mediums' => [
                    ['value' => 'social"\'<img>', 'hits' => 1, 'uniques' => 1],
                ],
                'campaigns' => [
                    ['value' => 'spring', 'hits' => 3, 'uniques' => 1],
                ],
                'contents' => [
                    ['value' => 'banner_a', 'hits' => 2, 'uniques' => 1],
                ],
            ],
            'source_landing' => [
                ['source' => 'go/<xss>', 'path' => '/offer<script>', 'hits' => 2, 'uniques' => 1],
            ],
            'short_links' => [
                ['slug' => 'truck<svg>', 'hits' => 5, 'uniques' => 3],
            ],
            'top_referrer_hosts' => [
                ['referrer_host' => 'news.example<script>', 'hits' => 2, 'uniques' => 1],
            ],
        ];
    }
}
