<?php

/**
 * Tests for shipped migration 0015 — analytics attribution and short links.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Database;

use AP_DB;
use AP_Migrator;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Migrator::class)]
final class AnalyticsAttributionMigrationTest extends TestCase
{
    private const HIT_COLUMNS = [
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
        'utm_term',
        'referrer_host',
        'visitor_hash',
        'go_slug',
    ];

    private const LINK_COLUMNS = [
        'link_id',
        'slug',
        'destination',
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
        'is_active',
        'created_at',
        'updated_at',
    ];

    private string $root;

    private AP_DB $db;

    private AP_Migrator $migrator;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/version.php';
        require_once $this->root . '/ap-includes/load-config.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        $this->migrator = new AP_Migrator(
            $this->db,
            AP_Migrator::defaultMigrationsPath()
        );
    }

    public function testMigrationAddsAttributionColumnsAndLinksTable(): void
    {
        $path = AP_Migrator::defaultMigrationsPath() . '/0015_analytics_attribution.php';
        $this->assertFileIsReadable($path);
        $src = (string) file_get_contents($path);
        $this->assertStringContainsString('AP_Migration_0015_Analytics_Attribution', $src);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS', $src);
        $this->assertStringContainsString('PRAGMA table_info', $src);
        $this->assertStringContainsString(
            'information_schema.COLUMNS',
            $src
        );
        $this->assertStringContainsString('TABLE_SCHEMA = DATABASE()', $src);
        $this->assertStringContainsString('information_schema.columns', $src);
        $this->assertStringContainsString('current_schema()', $src);
        $this->assertStringContainsString('CREATE UNIQUE INDEX IF NOT EXISTS', $src);
        foreach (array_merge(self::HIT_COLUMNS, ['analytics_links', 'slug']) as $needle) {
            $this->assertStringContainsString($needle, $src);
        }

        $legacy = (string) file_get_contents(
            AP_Migrator::defaultMigrationsPath() . '/0010_analytics_tables.php'
        );
        $this->assertStringNotContainsString('utm_source', $legacy);
        $this->assertStringNotContainsString('analytics_links', $legacy);

        $this->assertSame(15, (int) AP_DB_VERSION);
        $this->assertContains('analytics_links', ap_core_base_tables());
        $this->assertContains('analytics_links', ap_all_base_tables());

        $applied = $this->migrator->migrate();
        $this->assertGreaterThanOrEqual(15, count($applied));
        $this->assertSame(15, $applied[14]['version']);
        $this->assertStringContainsString('attribution', strtolower($applied[14]['description']));
        $this->assertSame(15, $this->migrator->getCurrentVersion());
        $this->assertFalse($this->migrator->needsMigration());

        $this->assertSame('ap_analytics_links', $this->db->analytics_links);
        $this->assertSame('ap_analytics_links', $this->sqliteTableName('ap_analytics_links'));
        $this->assertHitColumnsPresent('ap_analytics_hits');
        $this->assertLinkColumnsPresent('ap_analytics_links');
        $this->assertNotNull($this->sqliteIndexName('ap_analytics_links_slug'));

        $migration = require $path;
        $this->assertInstanceOf(\AP_Migration::class, $migration);
        $this->assertSame(15, $migration->version());
    }

    public function testLegacyRowsReadEmptyAttributionColumns(): void
    {
        $this->migrator->migrate(14);
        $this->assertSame(14, $this->migrator->getCurrentVersion());
        foreach (self::HIT_COLUMNS as $column) {
            $this->assertNotContains($column, $this->sqliteColumns('ap_analytics_hits'));
        }

        $this->assertSame(1, $this->db->insert('analytics_hits', [
            'hit_time' => '2026-08-05 10:00:00',
            'path' => '/offer',
            'object_id' => 7,
            'status_code' => 200,
            'referrer' => 'https://www.news.example/story',
            'ua_class' => 'browser',
            'is_admin' => 0,
        ]));
        $hitId = (int) $this->db->lastInsertId();
        $this->assertGreaterThan(0, $hitId);

        $migration = require AP_Migrator::defaultMigrationsPath() . '/0015_analytics_attribution.php';
        $migration->up($this->db);

        $row = $this->db->getRow(
            'SELECT path, utm_source, utm_medium, utm_campaign, utm_content, utm_term,'
            . ' referrer_host, visitor_hash, go_slug FROM '
            . $this->db->quoteIdentifier($this->db->analytics_hits)
            . ' WHERE hit_id = ?',
            [$hitId]
        );
        $this->assertNotNull($row);
        $this->assertSame('/offer', (string) $row->path);
        foreach (self::HIT_COLUMNS as $column) {
            $this->assertSame('', (string) $row->{$column}, $column);
        }
    }

    public function testMigrationUpIsSafeToRerun(): void
    {
        $this->migrator->migrate(14);
        $migration = require AP_Migrator::defaultMigrationsPath() . '/0015_analytics_attribution.php';
        $this->assertInstanceOf(\AP_Migration::class, $migration);

        $migration->up($this->db);
        $this->assertSame(1, $this->db->insert('analytics_hits', [
            'hit_time' => '2026-08-05 11:00:00',
            'path' => '/offer',
            'object_id' => 0,
            'status_code' => 200,
            'referrer' => '',
            'ua_class' => 'browser',
            'is_admin' => 0,
            'utm_source' => 'classifieds',
            'go_slug' => 'spring',
        ]));
        $hitId = (int) $this->db->lastInsertId();
        $this->assertSame(1, $this->db->insert('analytics_links', [
            'slug' => 'spring',
            'destination' => 'https://example.com/offer',
            'utm_source' => 'classifieds',
            'utm_medium' => 'social',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner',
            'is_active' => 1,
            'created_at' => '2026-08-05 11:00:00',
            'updated_at' => '2026-08-05 11:00:00',
        ]));

        $migration->up($this->db);

        $this->assertHitColumnsPresent('ap_analytics_hits');
        $this->assertLinkColumnsPresent('ap_analytics_links');
        foreach (self::HIT_COLUMNS as $column) {
            $this->assertSame(
                1,
                count(array_keys($this->sqliteColumns('ap_analytics_hits'), $column, true)),
                $column
            );
        }

        $hit = $this->db->getRow(
            'SELECT utm_source, go_slug FROM '
            . $this->db->quoteIdentifier($this->db->analytics_hits)
            . ' WHERE hit_id = ?',
            [$hitId]
        );
        $this->assertNotNull($hit);
        $this->assertSame('classifieds', (string) $hit->utm_source);
        $this->assertSame('spring', (string) $hit->go_slug);

        $link = $this->db->getRow(
            'SELECT slug, destination, utm_medium, is_active FROM '
            . $this->db->quoteIdentifier($this->db->analytics_links)
            . ' WHERE slug = ?',
            ['spring']
        );
        $this->assertNotNull($link);
        $this->assertSame('spring', (string) $link->slug);
        $this->assertSame('https://example.com/offer', (string) $link->destination);
        $this->assertSame('social', (string) $link->utm_medium);
        $this->assertSame(1, (int) $link->is_active);

        $applied = $this->migrator->migrate();
        $this->assertCount(1, $applied);
        $this->assertSame(15, $applied[0]['version']);
        $this->assertSame(15, $this->migrator->getCurrentVersion());
        $this->assertSame([], $this->migrator->migrate());
    }

    private function assertHitColumnsPresent(string $table): void
    {
        $columns = $this->sqliteColumns($table);
        foreach (self::HIT_COLUMNS as $column) {
            $this->assertContains($column, $columns, $table);
        }
    }

    private function assertLinkColumnsPresent(string $table): void
    {
        $columns = $this->sqliteColumns($table);
        foreach (self::LINK_COLUMNS as $column) {
            $this->assertContains($column, $columns, $table);
        }
    }

    /**
     * @return list<string>
     */
    private function sqliteColumns(string $table): array
    {
        $rows = $this->db->getResults(
            'PRAGMA table_info(' . $this->db->quoteIdentifier($table) . ')'
        );
        $names = [];
        foreach ($rows as $row) {
            $names[] = (string) $row->name;
        }

        return $names;
    }

    private function sqliteTableName(string $name): ?string
    {
        $found = $this->db->getVar(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$name]
        );

        return $found === null || $found === '' ? null : (string) $found;
    }

    private function sqliteIndexName(string $name): ?string
    {
        $found = $this->db->getVar(
            "SELECT name FROM sqlite_master WHERE type = 'index' AND name = ?",
            [$name]
        );

        return $found === null || $found === '' ? null : (string) $found;
    }
}
