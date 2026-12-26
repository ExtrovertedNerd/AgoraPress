<?php

/**
 * Migration 0015 — analytics marketing attribution and short links.
 *
 * Alters:
 * - {prefix}analytics_hits — utm_source, utm_medium, utm_campaign, utm_content,
 *   utm_term, referrer_host, visitor_hash, go_slug (NOT NULL DEFAULT '')
 *
 * Creates:
 * - {prefix}analytics_links — vanity /go/<slug> destinations and their tags
 *
 * Multi-driver DDL (MySQL/MariaDB, SQLite, PostgreSQL). Idempotent: each hit
 * column is added only when missing, and the links table uses CREATE TABLE
 * IF NOT EXISTS (unique slug index inline on MySQL; CREATE UNIQUE INDEX
 * IF NOT EXISTS on PostgreSQL and SQLite). 0010 is left unchanged. Existing
 * hit rows read '' for every new column.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

// Guard: migrator may require this file more than once per process.
if (!class_exists('AP_Migration_0015_Analytics_Attribution', false)) {
    /**
     * Attribution columns on analytics_hits plus analytics_links.
     */
    final class AP_Migration_0015_Analytics_Attribution implements AP_Migration
    {
        public function version(): int
        {
            return 15;
        }

        public function description(): string
        {
            return 'Analytics attribution columns and analytics_links short links';
        }

        public function up(AP_DB $db): void
        {
            $driver = $db->getDriver();
            $hits = $db->table('analytics_hits');
            $quotedHits = $db->quoteIdentifier($hits);

            foreach ($this->hitColumnTypes($driver) as $column => $type) {
                if ($this->columnExists($db, $hits, $column)) {
                    continue;
                }
                $nameSql = $driver === 'mysql' ? '`' . $column . '`' : $column;
                $this->exec(
                    $db,
                    'ALTER TABLE ' . $quotedHits . ' ADD COLUMN ' . $nameSql . ' ' . $type
                );
            }

            foreach ($this->linkStatements($db, $driver) as $sql) {
                $this->exec($db, $sql);
            }
        }

        /**
         * Column type SQL for the eight attribution columns (name not included).
         *
         * visitor_hash is VARCHAR(32), not CHAR(32): CHAR pads '' with spaces,
         * so legacy rows would not read as an empty string.
         *
         * @return array<string, string>
         */
        private function hitColumnTypes(string $driver): array
        {
            if ($driver === 'sqlite') {
                $text = "TEXT NOT NULL DEFAULT ''";

                return [
                    'utm_source' => $text,
                    'utm_medium' => $text,
                    'utm_campaign' => $text,
                    'utm_content' => $text,
                    'utm_term' => $text,
                    'referrer_host' => $text,
                    'visitor_hash' => $text,
                    'go_slug' => $text,
                ];
            }

            return [
                'utm_source' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'utm_medium' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'utm_campaign' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'utm_content' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'utm_term' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'referrer_host' => "VARCHAR(191) NOT NULL DEFAULT ''",
                'visitor_hash' => "VARCHAR(32) NOT NULL DEFAULT ''",
                'go_slug' => "VARCHAR(64) NOT NULL DEFAULT ''",
            ];
        }

        /**
         * Whether analytics_hits already has $column.
         *
         * sqlite: PRAGMA table_info. mysql / pgsql: information_schema.
         */
        private function columnExists(AP_DB $db, string $table, string $column): bool
        {
            $driver = $db->getDriver();
            if ($driver === 'sqlite') {
                $rows = $db->getResults(
                    'PRAGMA table_info(' . $db->quoteIdentifier($table) . ')'
                );
                foreach ($rows as $row) {
                    if (!is_object($row)) {
                        continue;
                    }
                    $name = isset($row->name) ? (string) $row->name : '';
                    if (strcasecmp($name, $column) === 0) {
                        return true;
                    }
                }

                return false;
            }

            if ($driver === 'mysql') {
                $count = $db->getVar(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS'
                    . ' WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
                    [$table, $column]
                );

                return (int) $count > 0;
            }

            $count = $db->getVar(
                'SELECT COUNT(*) FROM information_schema.columns'
                . ' WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
                [$table, $column]
            );

            return (int) $count > 0;
        }

        /**
         * @return list<string>
         */
        private function linkStatements(AP_DB $db, string $driver): array
        {
            $table = $db->quoteIdentifier($db->table('analytics_links'));
            $idx = preg_replace('/[^A-Za-z0-9_]/', '', $db->getPrefix()) ?: 'ap_';

            return match ($driver) {
                'mysql' => $this->mysqlLinkStatements($table),
                'pgsql' => $this->pgsqlLinkStatements($table, $idx),
                default => $this->sqliteLinkStatements($table, $idx),
            };
        }

        /**
         * @return list<string>
         */
        private function mysqlLinkStatements(string $table): array
        {
            return [
                "CREATE TABLE IF NOT EXISTS {$table} ("
                    . ' `link_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,'
                    . ' `slug` VARCHAR(64) NOT NULL,'
                    . ' `destination` VARCHAR(2048) NOT NULL,'
                    . " `utm_source` VARCHAR(100) NOT NULL DEFAULT '',"
                    . " `utm_medium` VARCHAR(100) NOT NULL DEFAULT '',"
                    . " `utm_campaign` VARCHAR(100) NOT NULL DEFAULT '',"
                    . " `utm_content` VARCHAR(100) NOT NULL DEFAULT '',"
                    . ' `is_active` TINYINT(1) NOT NULL DEFAULT 1,'
                    . ' `created_at` DATETIME NOT NULL,'
                    . ' `updated_at` DATETIME NOT NULL,'
                    . ' PRIMARY KEY (`link_id`),'
                    . ' UNIQUE KEY `slug` (`slug`)'
                    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ];
        }

        /**
         * @return list<string>
         */
        private function pgsqlLinkStatements(string $table, string $idx): array
        {
            return [
                "CREATE TABLE IF NOT EXISTS {$table} ("
                    . ' link_id BIGSERIAL PRIMARY KEY,'
                    . ' slug VARCHAR(64) NOT NULL,'
                    . ' destination VARCHAR(2048) NOT NULL,'
                    . " utm_source VARCHAR(100) NOT NULL DEFAULT '',"
                    . " utm_medium VARCHAR(100) NOT NULL DEFAULT '',"
                    . " utm_campaign VARCHAR(100) NOT NULL DEFAULT '',"
                    . " utm_content VARCHAR(100) NOT NULL DEFAULT '',"
                    . ' is_active SMALLINT NOT NULL DEFAULT 1,'
                    . ' created_at TIMESTAMP NOT NULL,'
                    . ' updated_at TIMESTAMP NOT NULL'
                    . ')',
                "CREATE UNIQUE INDEX IF NOT EXISTS {$idx}analytics_links_slug ON {$table} (slug)",
            ];
        }

        /**
         * @return list<string>
         */
        private function sqliteLinkStatements(string $table, string $idx): array
        {
            return [
                "CREATE TABLE IF NOT EXISTS {$table} ("
                    . ' link_id INTEGER PRIMARY KEY AUTOINCREMENT,'
                    . ' slug TEXT NOT NULL,'
                    . ' destination TEXT NOT NULL,'
                    . " utm_source TEXT NOT NULL DEFAULT '',"
                    . " utm_medium TEXT NOT NULL DEFAULT '',"
                    . " utm_campaign TEXT NOT NULL DEFAULT '',"
                    . " utm_content TEXT NOT NULL DEFAULT '',"
                    . ' is_active INTEGER NOT NULL DEFAULT 1,'
                    . " created_at TEXT NOT NULL DEFAULT '',"
                    . " updated_at TEXT NOT NULL DEFAULT ''"
                    . ')',
                "CREATE UNIQUE INDEX IF NOT EXISTS {$idx}analytics_links_slug ON {$table} (slug)",
            ];
        }

        private function exec(AP_DB $db, string $sql): void
        {
            $stmt = $db->query($sql);
            if ($stmt === false) {
                throw new RuntimeException(
                    'Failed to apply analytics attribution schema: '
                    . ($db->lastError() ?? 'unknown error')
                );
            }
        }
    }
}

return new AP_Migration_0015_Analytics_Attribution();
