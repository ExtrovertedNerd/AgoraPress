<?php

/**
 * Local privacy-respecting site analytics (config + server-side recorder).
 *
 * Server-side collection for admin reports only. Data stays in the site
 * database under the configured table prefix. No third-party scripts,
 * pixels, or external endpoints. Not related to Hall of Fame or the
 * public version check.
 *
 * Site options (Options API / `{prefix}options`):
 *
 * | Option                      | Default | Meaning                                      |
 * |-----------------------------|---------|----------------------------------------------|
 * | `analytics_enabled`         | off (`0`) | Master switch for hit collection             |
 * | `analytics_retention_days`  | `90`    | Days of hit history kept before prune/cron   |
 *
 * **Default is off** so fresh and upgraded sites never record page views
 * until an administrator explicitly enables collection in ACP. That matches
 * AgoraPress privacy posture (no telemetry / no unexpected data collection).
 * When enabled, hits remain local-only.
 *
 * ## Server-side recorder (v1)
 *
 * Pure server-side logging via a request shutdown hook (no front-end JS).
 * When enabled, public GET/HEAD page views are written to `{prefix}analytics_hits`.
 *
 * **Skipped by default**
 * - Collection disabled (`analytics_enabled` off)
 * - CLI / `AP_CLI`
 * - Admin area (`AP_ADMIN` or path under `/ap-admin/`)
 * - Feeds, REST (`/ap-json/`), sitemaps, robots.txt
 * - Obvious bots (coarse UA class)
 * - Logged-in users with `manage_options` (clean public pageview counts;
 *   override with filter `ap_analytics_exclude_admins`)
 * - HTTP `DNT: 1` (Do Not Track) when present
 * - Non-GET/HEAD methods
 * - Short-link paths (`/go/…`). {@see AP_Analytics_Links} logs those before the 302,
 *   so the shutdown recorder must not count them again.
 *
 * **404s:** recorded by default with `status_code=404` (useful for broken-link
 * reports). Disable via filter `ap_analytics_record_404` → false.
 *
 * **Admin browsing the public site:** excluded when they have `manage_options`.
 * If a hit is still recorded (filter override), `is_admin` is set to 1.
 *
 * **Attribution:** each recorded hit also stores the five standard UTM
 * parameters from the query string (lowercased, tag-stripped, and capped at
 * {@see MAX_UTM_LENGTH}), `referrer_host` (lowercase host with a leading
 * `www.` removed; empty when the referrer is missing, unparsable, or this
 * site), and `visitor_hash` (32 hex chars, a daily salted HMAC of the client
 * IP and user-agent). The client IP and the raw user-agent stay in memory
 * for that HMAC only.
 *
 * ## Retention prune (cron)
 *
 * Daily pseudo-cron hook `ap_analytics_prune` deletes rows older than
 * `analytics_retention_days` from both `analytics_hits` (`hit_time`) and
 * `analytics_daily` (`day`). Runs even when collection is disabled so storage
 * still shrinks after an admin turns analytics off. Registered via
 * {@see registerCron()} from bootstrap (before `AP_Cron::spawn()`).
 *
 * ## Aggregation helpers (ACP reports)
 *
 * Read-only queries over `analytics_hits` (and optional daily rollup writes):
 * {@see countHits()}, {@see getSummary()}, {@see getTopPaths()},
 * {@see getTopReferrers()}, {@see getDailyTotals()}, {@see rollupDaily()},
 * {@see getBreakdown()}, {@see getSourceLandingPairs()},
 * {@see getShortLinkLeaderboard()}, {@see getTopReferrerHosts()},
 * {@see getTotals()}.
 * ACP screen: Tools → Analytics (`ap-admin/analytics.php`, `manage_options`).
 *
 * Report reads omit HTTP 404s, scanner probe paths, and `ua_class` bot rows
 * by default (`exclude_noise`, filter `ap_analytics_exclude_noise`).
 * {@see countHits()} still counts them unless `exclude_noise` is true.
 * {@see rollupDaily()} keeps them.
 *
 * Breakdowns return hits plus uniques. Uniques are distinct non-empty
 * `visitor_hash` values. A legacy row whose hash is '' still counts as a hit.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

/**
 * Analytics configuration and server-side hit collection.
 */
class AP_Analytics
{
    /**
     * Option: master collection switch.
     * Stored as '1' / '0'. Default missing or '0' = disabled (no hits written).
     */
    public const OPTION_ENABLED = 'analytics_enabled';

    /**
     * Option: retention window in whole days for raw hits (and prune cutoff).
     * Stored as a decimal string. Default 90 when missing or invalid.
     */
    public const OPTION_RETENTION_DAYS = 'analytics_retention_days';

    /**
     * Option: per-install secret for {@see visitorHash()} when no site salt
     * is defined. Generated once.
     */
    public const OPTION_HASH_SECRET = 'analytics_hash_secret';

    /** Default for {@see OPTION_ENABLED}: collection off until admin opts in. */
    public const DEFAULT_ENABLED = false;

    /** Default retention in days when option missing or invalid. */
    public const DEFAULT_RETENTION_DAYS = 90;

    /** Minimum allowed retention (days). */
    public const MIN_RETENTION_DAYS = 1;

    /** Maximum allowed retention (days) — ~10 years; keeps prune bounded. */
    public const MAX_RETENTION_DAYS = 3650;

    /** Schema max length for path / referrer columns. */
    public const MAX_PATH_LENGTH = 512;

    public const MAX_REFERRER_LENGTH = 512;

    /** Maximum stored length of one UTM value, in characters. */
    public const MAX_UTM_LENGTH = 100;

    /**
     * UTM query keys copied onto each hit.
     *
     * @var list<string>
     */
    private const UTM_KEYS = [
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
        'utm_term',
    ];

    /**
     * Columns {@see getBreakdown()} will group. `utm_term` is stored on the
     * hit but is not a report dimension (SPEC D10).
     *
     * @var list<string>
     */
    private const BREAKDOWN_COLUMNS = [
        'utm_source',
        'utm_medium',
        'utm_campaign',
        'utm_content',
    ];

    /** Source label when a hit has no UTM source, short-link slug, or referrer host. */
    private const SOURCE_DIRECT = '(direct)';

    /** Prefix for a short-link slug used as a source label (`go/<slug>`). */
    private const SOURCE_GO_PREFIX = 'go/';

    /** Stored length of {@see visitorHash()}. */
    private const VISITOR_HASH_LENGTH = 32;

    /** Schema max length for referrer_host. */
    private const MAX_REFERRER_HOST_LENGTH = 191;

    /** Schema max length for go_slug. */
    private const MAX_GO_SLUG_LENGTH = 64;

    /** Coarse user-agent classes (not full UA storage). */
    public const UA_BROWSER = 'browser';

    public const UA_BOT = 'bot';

    public const UA_OTHER = 'other';

    /**
     * Cron hook name for retention prune (daily recurrence).
     * Fired by {@see AP_Cron::runDue()} / spawn.
     */
    public const CRON_HOOK = 'ap_analytics_prune';

    /** Recurrence schedule slug for the prune event. */
    public const CRON_RECURRENCE = 'daily';

    /** Whether the shutdown recorder was registered this process. */
    private static bool $shutdownRegistered = false;

    /** Whether the prune cron action was registered this process. */
    private static bool $cronHookRegistered = false;

    /** Whether a hit was already written this request (at most one). */
    private static bool $recordedThisRequest = false;

    /**
     * Visitor-hash secret for this process when the option row is not used.
     * Keeps same-day hashes stable if the options table is unreachable.
     */
    private static string $hashSecretMemo = '';

    // -------------------------------------------------------------------------
    // Config
    // -------------------------------------------------------------------------

    /**
     * Whether hit collection is enabled for this site.
     *
     * Default is **off** when the option is missing (privacy / opt-in).
     * Filter: `ap_analytics_enabled`.
     */
    public static function isEnabled(?AP_DB $db = null): bool
    {
        $enabled = self::DEFAULT_ENABLED;
        if (class_exists('AP_Options', false)) {
            $default = self::DEFAULT_ENABLED ? '1' : '0';
            $raw = strtolower(trim((string) AP_Options::get(self::OPTION_ENABLED, $default, $db)));
            $enabled = !in_array($raw, ['0', 'false', 'no', 'off', ''], true);
        }

        if (function_exists('ap_apply_filters')) {
            return (bool) ap_apply_filters('ap_analytics_enabled', $enabled, $db);
        }

        return $enabled;
    }

    /**
     * Retention window in whole days (clamped). Default 90.
     *
     * Filter: `ap_analytics_retention_days`.
     */
    public static function getRetentionDays(?AP_DB $db = null): int
    {
        $days = self::DEFAULT_RETENTION_DAYS;
        if (class_exists('AP_Options', false)) {
            $raw = AP_Options::get(self::OPTION_RETENTION_DAYS, (string) self::DEFAULT_RETENTION_DAYS, $db);
            $days = self::sanitizeRetentionDays($raw);
        }

        if (function_exists('ap_apply_filters')) {
            $filtered = ap_apply_filters('ap_analytics_retention_days', $days, $db);
            $days = self::sanitizeRetentionDays($filtered);
        }

        return $days;
    }

    /**
     * Normalize a retention value to an int in [MIN, MAX], defaulting to 90.
     */
    public static function sanitizeRetentionDays(mixed $value): int
    {
        if (is_bool($value)) {
            return self::DEFAULT_RETENTION_DAYS;
        }
        if (is_string($value)) {
            $value = trim($value);
            if ($value === '' || !is_numeric($value)) {
                return self::DEFAULT_RETENTION_DAYS;
            }
        }
        if (!is_numeric($value)) {
            return self::DEFAULT_RETENTION_DAYS;
        }

        $n = (int) $value;
        if ($n < self::MIN_RETENTION_DAYS) {
            return self::DEFAULT_RETENTION_DAYS;
        }

        return min(self::MAX_RETENTION_DAYS, $n);
    }

    /**
     * Normalize an enable flag to '1' or '0' for storage.
     */
    public static function sanitizeEnabled(mixed $value): string
    {
        if ($value === true || $value === 1 || $value === '1') {
            return '1';
        }
        if (is_string($value)) {
            $v = strtolower(trim($value));
            if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
                return '1';
            }
        }

        return '0';
    }

    /**
     * Persist analytics settings (enable + retention). Omitted keys are left unchanged.
     *
     * @param array{analytics_enabled?: mixed, analytics_retention_days?: mixed, enabled?: mixed, retention_days?: mixed} $settings
     */
    public static function updateSettings(array $settings, ?AP_DB $db = null): bool
    {
        if (!class_exists('AP_Options', false)) {
            return false;
        }

        $ok = true;
        $enabledKey = array_key_exists(self::OPTION_ENABLED, $settings)
            ? self::OPTION_ENABLED
            : (array_key_exists('enabled', $settings) ? 'enabled' : null);
        if ($enabledKey !== null) {
            $ok = AP_Options::update(
                self::OPTION_ENABLED,
                self::sanitizeEnabled($settings[$enabledKey]),
                $db
            ) && $ok;
        }

        $retentionKey = array_key_exists(self::OPTION_RETENTION_DAYS, $settings)
            ? self::OPTION_RETENTION_DAYS
            : (array_key_exists('retention_days', $settings) ? 'retention_days' : null);
        if ($retentionKey !== null) {
            $days = self::sanitizeRetentionDays($settings[$retentionKey]);
            $ok = AP_Options::update(
                self::OPTION_RETENTION_DAYS,
                (string) $days,
                $db
            ) && $ok;
        }

        return $ok;
    }

    /**
     * Default option map for installers / docs (name => stored string value).
     *
     * @return array<string, string>
     */
    public static function defaultOptionMap(): array
    {
        return [
            self::OPTION_ENABLED => self::DEFAULT_ENABLED ? '1' : '0',
            self::OPTION_RETENTION_DAYS => (string) self::DEFAULT_RETENTION_DAYS,
        ];
    }

    // -------------------------------------------------------------------------
    // Request recorder
    // -------------------------------------------------------------------------

    /**
     * Register the shutdown hook that records a public page view.
     *
     * Safe to call multiple times (idempotent). No-op on CLI. Always registers
     * the hook even when collection is currently disabled so enabling mid-life
     * without redeploy works; {@see maybeRecordCurrentRequest()} re-checks
     * the option at record time (cheap option read from autoload cache).
     */
    public static function register(): void
    {
        if (self::$shutdownRegistered) {
            return;
        }
        self::$shutdownRegistered = true;

        if (self::isCliContext()) {
            return;
        }

        register_shutdown_function(static function (): void {
            try {
                self::maybeRecordCurrentRequest();
            } catch (Throwable) {
                // Analytics must never break the request or leak fatals on shutdown.
            }
        });
    }

    /**
     * Whether the shutdown recorder has been registered this process.
     */
    public static function isRegistered(): bool
    {
        return self::$shutdownRegistered;
    }

    /**
     * Reset per-request / process flags (tests only).
     *
     * @internal
     */
    public static function resetRequestState(): void
    {
        self::$recordedThisRequest = false;
        self::$shutdownRegistered = false;
        self::$cronHookRegistered = false;
    }

    // -------------------------------------------------------------------------
    // Retention prune + cron
    // -------------------------------------------------------------------------

    /**
     * Register the prune cron action and ensure a daily event is scheduled.
     *
     * Idempotent. Safe to call on every request. Does not require analytics
     * collection to be enabled (stale rows should still age out).
     *
     * Call before {@see AP_Cron::spawn()} so a due prune can fire same request.
     */
    public static function registerCron(?AP_DB $db = null): void
    {
        if (!self::$cronHookRegistered) {
            self::$cronHookRegistered = true;
            if (function_exists('ap_add_action')) {
                ap_add_action(self::CRON_HOOK, static function (): void {
                    try {
                        self::prune();
                    } catch (Throwable) {
                        // Prune must never break the request or cron loop.
                    }
                });
            }
        }

        self::ensurePruneScheduled($db);
    }

    /**
     * Whether the prune cron action has been registered this process.
     */
    public static function isCronRegistered(): bool
    {
        return self::$cronHookRegistered;
    }

    /**
     * Schedule the daily prune event if not already present.
     *
     * @return bool True when a new event was scheduled; false if already present or unavailable.
     */
    public static function ensurePruneScheduled(?AP_DB $db = null): bool
    {
        if (!class_exists('AP_Cron', false) || !class_exists('AP_Options', false)) {
            return false;
        }

        try {
            if (AP_Cron::nextScheduled(self::CRON_HOOK, [], $db) !== false) {
                return false;
            }

            // First run shortly after first request so installs do not wait a full day.
            $timestamp = time() + 60;

            return AP_Cron::scheduleEvent(
                $timestamp,
                self::CRON_RECURRENCE,
                self::CRON_HOOK,
                [],
                $db
            );
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Delete analytics rows older than the retention window.
     *
     * Removes raw hits (`hit_time` &lt; cutoff) and daily rollups (`day` &lt; cutoff date).
     * Runs regardless of {@see isEnabled()} so turning collection off still frees storage.
     *
     * Filter: `ap_analytics_prune_args` on the effective args map before delete.
     * Action: `ap_analytics_pruned` after a successful run (deleted count, days, db).
     *
     * @param array<string, mixed> $args {
     *     @type int  $retention_days Override retention (clamped). Default: site option.
     *     @type int  $now            Unix timestamp for cutoff math (tests). Default: time().
     *     @type bool $prune_hits     Delete from analytics_hits (default true).
     *     @type bool $prune_daily    Delete from analytics_daily (default true).
     * }
     *
     * @return int Total rows deleted (hits + daily). 0 when nothing removed / no DB.
     */
    public static function prune(?AP_DB $db = null, array $args = []): int
    {
        $db = self::resolveDb($db);
        if ($db === null) {
            return 0;
        }

        if (function_exists('ap_apply_filters')) {
            $filtered = ap_apply_filters('ap_analytics_prune_args', $args, $db);
            if (is_array($filtered)) {
                $args = $filtered;
            }
        }

        $days = array_key_exists('retention_days', $args)
            ? self::sanitizeRetentionDays($args['retention_days'])
            : self::getRetentionDays($db);

        $pruneHits = !array_key_exists('prune_hits', $args) || !empty($args['prune_hits']);
        $pruneDaily = !array_key_exists('prune_daily', $args) || !empty($args['prune_daily']);

        $now = isset($args['now']) ? (int) $args['now'] : time();
        if ($now <= 0) {
            $now = time();
        }

        $cutoffTs = $now - ($days * 86400);
        $cutoffDateTime = date('Y-m-d H:i:s', $cutoffTs);
        $cutoffDay = date('Y-m-d', $cutoffTs);

        $deleted = 0;

        if ($pruneHits) {
            $deleted += self::deleteOlderThan($db, 'analytics_hits', 'hit_time', $cutoffDateTime);
        }
        if ($pruneDaily) {
            $deleted += self::deleteOlderThan($db, 'analytics_daily', 'day', $cutoffDay);
        }

        if (function_exists('ap_do_action')) {
            try {
                ap_do_action('ap_analytics_pruned', $deleted, $days, [
                    'cutoff_datetime' => $cutoffDateTime,
                    'cutoff_day' => $cutoffDay,
                ], $db);
            } catch (Throwable) {
                // Hooks must not undo prune.
            }
        }

        return $deleted;
    }

    /**
     * Compute the prune cutoffs for a retention window (for tests / ACP messaging).
     *
     * @return array{retention_days: int, cutoff_datetime: string, cutoff_day: string, now: int}
     */
    public static function pruneCutoff(int $retentionDays = 0, ?int $now = null): array
    {
        $days = $retentionDays > 0
            ? self::sanitizeRetentionDays($retentionDays)
            : self::DEFAULT_RETENTION_DAYS;
        $now = $now ?? time();
        if ($now <= 0) {
            $now = time();
        }
        $cutoffTs = $now - ($days * 86400);

        return [
            'retention_days' => $days,
            'cutoff_datetime' => date('Y-m-d H:i:s', $cutoffTs),
            'cutoff_day' => date('Y-m-d', $cutoffTs),
            'now' => $now,
        ];
    }

    /**
     * DELETE FROM {table} WHERE {column} < ? (prepared). Returns rows affected.
     */
    private static function deleteOlderThan(AP_DB $db, string $table, string $column, string $cutoff): int
    {
        try {
            $tableSql = $db->quoteIdentifier($db->table($table));
            $colSql = $db->quoteIdentifier($column);
            $stmt = $db->query(
                'DELETE FROM ' . $tableSql . ' WHERE ' . $colSql . ' < ?',
                [$cutoff]
            );
            if ($stmt === false) {
                return 0;
            }

            return max(0, $db->rowsAffected());
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Record the current request when collection is enabled and the request
     * is a public page view. Returns the new hit_id, or 0 when skipped / failed.
     */
    public static function maybeRecordCurrentRequest(?AP_DB $db = null): int
    {
        if (self::$recordedThisRequest) {
            return 0;
        }

        if (!self::shouldRecordRequest($db)) {
            return 0;
        }

        $data = self::buildHitFromCurrentRequest($db);
        if ($data === null) {
            return 0;
        }

        return self::recordHit($data, $db, ['check_enabled' => false, 'check_should' => false]);
    }

    /**
     * Whether the current request should be recorded as a page view.
     *
     * Filter: `ap_analytics_should_record` (bool, $db).
     */
    public static function shouldRecordRequest(?AP_DB $db = null): bool
    {
        $should = true;

        if (!self::isEnabled($db)) {
            $should = false;
        }

        if (self::isCliContext()) {
            $should = false;
        }

        if (self::isAdminContext()) {
            $should = false;
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== '' && $method !== 'GET' && $method !== 'HEAD') {
            $should = false;
        }

        if (self::isDoNotTrack()) {
            $should = false;
        }

        $path = self::currentRequestPath();
        // /go/<slug> is logged by AP_Analytics_Links, then redirected. Never here.
        if (str_starts_with($path, '/go/')) {
            $should = false;
        }
        if (self::isAdminPath($path)) {
            $should = false;
        }
        if (self::isNonContentPath($path)) {
            $should = false;
        }

        // Feeds / REST / sitemaps from rewrite globals when available.
        if (self::isNonContentRequestFromGlobals()) {
            $should = false;
        }

        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $uaClass = self::classifyUserAgent($ua);
        if ($uaClass === self::UA_BOT) {
            $should = false;
        }

        // Logged-in site admins browsing the public front: exclude by default.
        $excludeAdmins = true;
        if (function_exists('ap_apply_filters')) {
            $excludeAdmins = (bool) ap_apply_filters('ap_analytics_exclude_admins', $excludeAdmins, $db);
        }
        if ($excludeAdmins && self::currentUserIsAdmin($db)) {
            $should = false;
        }

        // 404 policy (default: record).
        $status = self::currentStatusCode();
        if ($status === 404) {
            $record404 = true;
            if (function_exists('ap_apply_filters')) {
                $record404 = (bool) ap_apply_filters('ap_analytics_record_404', $record404, $db);
            }
            if (!$record404) {
                $should = false;
            }
        }

        if (function_exists('ap_apply_filters')) {
            $should = (bool) ap_apply_filters('ap_analytics_should_record', $should, $db);
        }

        return $should;
    }

    /**
     * Insert a hit row. Returns hit_id on success, 0 on failure / disabled.
     *
     * @param array<string, mixed> $data Keys: path, object_id, status_code, referrer,
     *                                   ua_class, is_admin, hit_time (optional),
     *                                   utm_source, utm_medium, utm_campaign, utm_content,
     *                                   utm_term, referrer_host, visitor_hash, go_slug.
     *                                   Missing attribution keys are stored as ''.
     * @param array<string, mixed> $args check_enabled (default true), check_should (default false)
     */
    public static function recordHit(array $data, ?AP_DB $db = null, array $args = []): int
    {
        $checkEnabled = !array_key_exists('check_enabled', $args) || !empty($args['check_enabled']);
        $checkShould = !empty($args['check_should']);

        if ($checkEnabled && !self::isEnabled($db)) {
            return 0;
        }
        if ($checkShould && !self::shouldRecordRequest($db)) {
            return 0;
        }

        $db = self::resolveDb($db);
        if ($db === null) {
            return 0;
        }

        $path = self::normalizePath((string) ($data['path'] ?? '/'));
        $objectId = max(0, (int) ($data['object_id'] ?? 0));
        $status = (int) ($data['status_code'] ?? 200);
        if ($status < 100 || $status > 599) {
            $status = 200;
        }
        $referrer = self::truncateReferrer((string) ($data['referrer'] ?? ''));
        $uaClass = self::sanitizeUaClass((string) ($data['ua_class'] ?? self::UA_OTHER));
        $isAdmin = !empty($data['is_admin']) ? 1 : 0;
        $hitTime = (string) ($data['hit_time'] ?? '');
        if ($hitTime === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $hitTime)) {
            $hitTime = self::nowLocal();
        }

        $utmSource = self::sanitizeUtmValue($data['utm_source'] ?? '');
        $utmMedium = self::sanitizeUtmValue($data['utm_medium'] ?? '');
        $utmCampaign = self::sanitizeUtmValue($data['utm_campaign'] ?? '');
        $utmContent = self::sanitizeUtmValue($data['utm_content'] ?? '');
        $utmTerm = self::sanitizeUtmValue($data['utm_term'] ?? '');
        $referrerHost = self::sanitizeStoredReferrerHost($data['referrer_host'] ?? '');
        $visitorHash = self::sanitizeVisitorHash($data['visitor_hash'] ?? '');
        $goSlug = self::sanitizeGoSlug($data['go_slug'] ?? '');

        try {
            $result = $db->insert('analytics_hits', [
                'hit_time' => $hitTime,
                'path' => $path,
                'object_id' => $objectId,
                'status_code' => $status,
                'referrer' => $referrer,
                'ua_class' => $uaClass,
                'is_admin' => $isAdmin,
                'utm_source' => $utmSource,
                'utm_medium' => $utmMedium,
                'utm_campaign' => $utmCampaign,
                'utm_content' => $utmContent,
                'utm_term' => $utmTerm,
                'referrer_host' => $referrerHost,
                'visitor_hash' => $visitorHash,
                'go_slug' => $goSlug,
            ]);
        } catch (Throwable) {
            return 0;
        }

        if ($result === false) {
            return 0;
        }

        self::$recordedThisRequest = true;
        $id = (int) $db->lastInsertId();

        if (function_exists('ap_do_action') && $id > 0) {
            try {
                ap_do_action('ap_analytics_hit_recorded', $id, [
                    'path' => $path,
                    'object_id' => $objectId,
                    'status_code' => $status,
                    'ua_class' => $uaClass,
                    'is_admin' => $isAdmin,
                ], $db);
            } catch (Throwable) {
                // Hooks must not undo a successful write.
            }
        }

        return $id > 0 ? $id : 0;
    }

    /**
     * Build hit fields from the current HTTP request + main query (if any).
     *
     * @return array<string, mixed>|null Null when path cannot be resolved.
     */
    public static function buildHitFromCurrentRequest(?AP_DB $db = null): ?array
    {
        $path = self::currentRequestPath();
        if ($path === '') {
            $path = '/';
        }

        $objectId = 0;
        if (function_exists('ap_get_queried_post')) {
            try {
                $post = ap_get_queried_post();
                if (is_object($post) && isset($post->ID)) {
                    $objectId = max(0, (int) $post->ID);
                }
            } catch (Throwable) {
                $objectId = 0;
            }
        }

        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $referrer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $hitTime = self::nowLocal();
        $utms = self::utmFromQuery(self::currentRequestQuery());

        return [
            'path' => self::normalizePath($path),
            'object_id' => $objectId,
            'status_code' => self::currentStatusCode(),
            'referrer' => self::truncateReferrer($referrer),
            'ua_class' => self::classifyUserAgent($ua),
            'is_admin' => self::currentUserIsAdmin($db) ? 1 : 0,
            'hit_time' => $hitTime,
            'utm_source' => $utms['utm_source'],
            'utm_medium' => $utms['utm_medium'],
            'utm_campaign' => $utms['utm_campaign'],
            'utm_content' => $utms['utm_content'],
            'utm_term' => $utms['utm_term'],
            'referrer_host' => self::referrerHost($referrer, self::requestSiteHost($db)),
            'visitor_hash' => self::visitorHash(
                self::currentClientIp(),
                $ua,
                self::dayFromHitTime($hitTime)
            ),
        ];
    }

    /**
     * Coarse UA classification: browser | bot | other.
     *
     * Does not store the full user-agent string. Filter: `ap_analytics_ua_class`.
     */
    public static function classifyUserAgent(string $ua): string
    {
        $ua = trim($ua);
        if ($ua === '') {
            $class = self::UA_OTHER;
        } else {
            $lower = strtolower($ua);
            // Obvious bots / scanners / library clients.
            $botNeedles = [
                'bot',
                'spider',
                'crawl',
                'slurp',
                'mediapartners-google',
                'facebookexternalhit',
                'facebot',
                'ia_archiver',
                'wget',
                'curl/',
                'python-requests',
                'python-urllib',
                'libwww-perl',
                'httpclient',
                'java/',
                'php/',
                'scrapy',
                'headlesschrome',
                'pingdom',
                'uptimerobot',
                'monitor',
                'preview',
            ];
            $isBot = false;
            foreach ($botNeedles as $needle) {
                if (str_contains($lower, $needle)) {
                    $isBot = true;
                    break;
                }
            }
            if ($isBot) {
                $class = self::UA_BOT;
            } elseif (
                str_contains($lower, 'mozilla')
                || str_contains($lower, 'chrome')
                || str_contains($lower, 'safari')
                || str_contains($lower, 'firefox')
                || str_contains($lower, 'edg/')
                || str_contains($lower, 'opera')
                || str_contains($lower, 'msie')
                || str_contains($lower, 'trident/')
            ) {
                $class = self::UA_BROWSER;
            } else {
                $class = self::UA_OTHER;
            }
        }

        if (function_exists('ap_apply_filters')) {
            $filtered = (string) ap_apply_filters('ap_analytics_ua_class', $class, $ua);
            $class = self::sanitizeUaClass($filtered);
        }

        return $class;
    }

    /**
     * Normalize a request path for storage (leading slash, no query string, max length).
     */
    public static function normalizePath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '/';
        }

        // Strip scheme/host if a full URL was passed.
        if (str_contains($path, '://')) {
            $parsed = parse_url($path, PHP_URL_PATH);
            $path = is_string($parsed) ? $parsed : '/';
        }

        // Drop query/fragment if still present.
        $q = strpos($path, '?');
        if ($q !== false) {
            $path = substr($path, 0, $q);
        }
        $h = strpos($path, '#');
        if ($h !== false) {
            $path = substr($path, 0, $h);
        }

        $path = str_replace("\0", '', $path);
        $path = rawurldecode($path);
        // Collapse duplicate slashes (keep leading).
        $path = (string) preg_replace('#/{2,}#', '/', $path);
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . ltrim($path, '/');
        }

        // Strip trailing slash except for root.
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
        }

        return self::truncateUtf8($path, self::MAX_PATH_LENGTH);
    }

    /**
     * Truncate referrer for storage (empty when missing).
     */
    public static function truncateReferrer(string $referrer): string
    {
        $referrer = trim(str_replace("\0", '', $referrer));
        if ($referrer === '') {
            return '';
        }

        return self::truncateUtf8($referrer, self::MAX_REFERRER_LENGTH);
    }

    /**
     * @internal Sanitize ua_class to allowed values.
     */
    public static function sanitizeUaClass(string $class): string
    {
        $class = strtolower(trim($class));
        if (in_array($class, [self::UA_BROWSER, self::UA_BOT, self::UA_OTHER], true)) {
            return $class;
        }

        return self::UA_OTHER;
    }

    /**
     * Normalize one UTM value for storage.
     *
     * Non-strings become ''. Tags and control characters (including NUL) are
     * removed, then the value is trimmed, lowercased, and capped at
     * {@see MAX_UTM_LENGTH}.
     */
    public static function sanitizeUtmValue(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        $value = self::stripControlChars($value);
        $value = strip_tags($value);
        $value = self::stripControlChars($value);
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        return self::truncateUtf8(self::lowerUtf8($value), self::MAX_UTM_LENGTH);
    }

    /**
     * Read the five standard UTM parameters from a raw query string.
     *
     * Array values (for example `utm_source[]=`) become ''.
     *
     * @return array{
     *     utm_source: string,
     *     utm_medium: string,
     *     utm_campaign: string,
     *     utm_content: string,
     *     utm_term: string
     * }
     */
    public static function utmFromQuery(string $query): array
    {
        $out = [
            'utm_source' => '',
            'utm_medium' => '',
            'utm_campaign' => '',
            'utm_content' => '',
            'utm_term' => '',
        ];

        $query = ltrim($query, "? \t");
        if ($query === '') {
            return $out;
        }

        $parsed = [];
        parse_str($query, $parsed);
        foreach (self::UTM_KEYS as $key) {
            if (!isset($parsed[$key]) || !is_string($parsed[$key])) {
                continue;
            }
            $out[$key] = self::sanitizeUtmValue($parsed[$key]);
        }

        return $out;
    }

    /**
     * Lowercase referrer host with the port and one leading `www.` removed.
     *
     * Returns '' when $referrer is empty or has no host, or when that host is
     * this site (internal navigation). An empty $siteHost uses the host of
     * {@see ap_home_url()}.
     */
    public static function referrerHost(string $referrer, string $siteHost = ''): string
    {
        $referrer = trim($referrer);
        if ($referrer === '') {
            return '';
        }

        $parsed = parse_url($referrer, PHP_URL_HOST);
        if (!is_string($parsed) || $parsed === '') {
            return '';
        }

        $host = self::normalizedHost($parsed);
        if ($host === '') {
            return '';
        }

        if (trim($siteHost) === '') {
            $siteHost = self::requestSiteHost(null);
        }
        $site = self::normalizedHost($siteHost);
        if ($site !== '' && $host === $site) {
            return '';
        }

        return self::truncateUtf8($host, self::MAX_REFERRER_HOST_LENGTH);
    }

    /**
     * Daily privacy-safe visitor id: first 32 hex chars of an HMAC.
     *
     * The daily key is HMAC-SHA256 of `ap_analytics|{day}` keyed by the site
     * secret. $ip and $ua are hashed only; this method does not store them.
     */
    public static function visitorHash(string $ip, string $ua, string $day): string
    {
        $dailySalt = hash_hmac('sha256', 'ap_analytics|' . $day, self::siteSecret());
        $full = hash_hmac('sha256', $ip . '|' . $ua, $dailySalt);

        return substr($full, 0, self::VISITOR_HASH_LENGTH);
    }

    /**
     * Drop Unicode control characters, including NUL.
     */
    private static function stripControlChars(string $value): string
    {
        $clean = preg_replace('/\p{Cc}+/u', '', $value);
        if (is_string($clean)) {
            return $clean;
        }

        $clean = preg_replace('/[\x00-\x1F\x7F]/', '', $value);

        return is_string($clean) ? $clean : str_replace("\0", '', $value);
    }

    /**
     * UTF-8 lowercase when mbstring is present.
     */
    private static function lowerUtf8(string $value): string
    {
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($value, 'UTF-8');
        }

        return strtolower($value);
    }

    /**
     * Lowercase a host, drop a trailing dot, a leftover :port, and one leading www.
     */
    private static function normalizedHost(string $host): string
    {
        $host = trim($host);
        if ($host === '') {
            return '';
        }
        if (str_contains($host, '://')) {
            $parsed = parse_url($host, PHP_URL_HOST);
            $host = is_string($parsed) ? $parsed : '';
        }

        $host = rtrim(self::lowerUtf8(trim($host)), '.');
        if ($host === '') {
            return '';
        }

        // Bracketed IPv6 stays intact. A trailing :port on a name is removed.
        if (!str_starts_with($host, '[') && str_contains($host, ':')) {
            $host = explode(':', $host, 2)[0];
        }
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }

        return $host;
    }

    /**
     * Host string safe for the referrer_host column. '' when unusable.
     */
    private static function sanitizeStoredReferrerHost(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        $value = trim(strip_tags(self::stripControlChars($value)));
        if ($value === '') {
            return '';
        }
        if (str_contains($value, '://') || str_starts_with($value, '//')) {
            $parsed = parse_url($value, PHP_URL_HOST);
            $value = is_string($parsed) ? $parsed : '';
        }

        $host = self::normalizedHost($value);
        if ($host === '' || str_contains($host, '/') || str_contains($host, ' ')) {
            return '';
        }

        return self::truncateUtf8($host, self::MAX_REFERRER_HOST_LENGTH);
    }

    /**
     * Keep a 32-char hex visitor hash. Anything else, including a raw IP, is ''.
     */
    private static function sanitizeVisitorHash(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        $value = strtolower(trim($value));
        if (preg_match('/^[0-9a-f]{32}$/', $value) !== 1) {
            return '';
        }

        return $value;
    }

    /**
     * Short-link slug: lowercase [a-z0-9_-], 1 to 64 characters, else ''.
     */
    private static function sanitizeGoSlug(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        $value = self::lowerUtf8(trim(strip_tags(self::stripControlChars($value))));
        $limit = self::MAX_GO_SLUG_LENGTH;
        if (preg_match('/^[a-z0-9_-]{1,' . $limit . '}$/', $value) !== 1) {
            return '';
        }

        return $value;
    }

    /**
     * HMAC key: AP_LOGGED_IN_SALT, else AUTH_KEY, else a secret stored once.
     */
    private static function siteSecret(): string
    {
        if (defined('AP_LOGGED_IN_SALT')) {
            $salt = (string) AP_LOGGED_IN_SALT;
            if ($salt !== '') {
                return $salt;
            }
        }
        if (defined('AUTH_KEY')) {
            $key = (string) AUTH_KEY;
            if ($key !== '') {
                return $key;
            }
        }
        if (self::$hashSecretMemo !== '') {
            return self::$hashSecretMemo;
        }

        $db = self::resolveDb(null);
        if ($db !== null && class_exists('AP_Options', false)) {
            $existing = AP_Options::get(self::OPTION_HASH_SECRET, '', $db);
            if (is_string($existing) && $existing !== '') {
                self::$hashSecretMemo = $existing;

                return self::$hashSecretMemo;
            }
        }

        try {
            $generated = bin2hex(random_bytes(32));
        } catch (Throwable) {
            $generated = hash('sha256', 'ap_analytics|' . uniqid('', true));
        }

        if ($db !== null && class_exists('AP_Options', false)) {
            AP_Options::update(self::OPTION_HASH_SECRET, $generated, $db, 'no');
        }
        self::$hashSecretMemo = $generated;

        return $generated;
    }

    /**
     * Host of the site home URL, or '' when it cannot be resolved.
     */
    private static function requestSiteHost(?AP_DB $db): string
    {
        if (!function_exists('ap_home_url')) {
            return '';
        }

        try {
            $home = (string) ap_home_url('', $db);
        } catch (Throwable) {
            return '';
        }

        if ($home !== '' && !is_string(parse_url($home, PHP_URL_HOST)) && !str_contains($home, '://')) {
            $home = 'http://' . ltrim($home, '/');
        }
        $host = parse_url($home, PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    /**
     * Query string of the current request, without the leading '?'.
     */
    private static function currentRequestQuery(): string
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if (!is_string($uri) || $uri === '') {
            return '';
        }

        $query = parse_url($uri, PHP_URL_QUERY);
        if (is_string($query)) {
            return $query;
        }

        $pos = strpos($uri, '?');
        if ($pos === false) {
            return '';
        }
        $query = substr($uri, $pos + 1);
        $hash = strpos($query, '#');
        if ($hash !== false) {
            $query = substr($query, 0, $hash);
        }

        return $query;
    }

    /**
     * Client IP for the in-memory visitor hash. Never written to the hit row.
     */
    private static function currentClientIp(): string
    {
        if (function_exists('ap_client_ip')) {
            try {
                return (string) ap_client_ip();
            } catch (Throwable) {
                return '';
            }
        }

        $ip = $_SERVER['REMOTE_ADDR'] ?? '';

        return is_string($ip) ? trim($ip) : '';
    }

    /**
     * Local calendar day (Y-m-d) of a hit timestamp.
     */
    private static function dayFromHitTime(string $hitTime): string
    {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $hitTime, $match) === 1) {
            return $match[1];
        }

        return substr(self::nowLocal(), 0, 10);
    }

    // -------------------------------------------------------------------------
    // Aggregation helpers (ACP reports)
    // -------------------------------------------------------------------------

    /**
     * Count raw hits matching optional filters.
     *
     * Args (all optional):
     * - `since` / `until` — inclusive lower / exclusive upper `Y-m-d H:i:s` on hit_time
     * - `day` — calendar day `Y-m-d` (sets since/until for that day)
     * - `path` — exact path match after normalize
     * - `object_id` — content ID
     * - `status_code` — HTTP status
     * - `ua_class` — browser|bot|other
     * - `exclude_admin` — when true (default), omit is_admin=1 rows
     * - `exclude_noise` — when true, omit HTTP 404s, scanner probe paths, and
     *   `ua_class` bot rows. Omitted (the default) still counts those rows.
     * - `now` — unix timestamp used only when computing relative ranges elsewhere
     *
     * @param array<string, mixed> $args
     */
    public static function countHits(?AP_DB $db = null, array $args = []): int
    {
        $db = self::resolveDb($db);
        if ($db === null) {
            return 0;
        }

        $args = self::normalizeReportArgs($args);
        [$sql, $params] = self::buildHitsWhere($db, $args, 'COUNT(*)');

        try {
            $n = $db->getVar($sql, $params);
        } catch (Throwable) {
            return 0;
        }

        return max(0, (int) $n);
    }

    /**
     * Pageview summary buckets for ACP widgets.
     *
     * Counts non-admin hits for today, last 7 calendar days (including today),
     * and last 30 calendar days (including today). Bounds are local server time.
     * Noise (HTTP 404, scanner probes, bots) is omitted unless `exclude_noise`
     * is false or filter `ap_analytics_exclude_noise` returns false.
     *
     * @param array<string, mixed> $args `exclude_noise` (default: the filter, true).
     *
     * @return array{today: int, last_7_days: int, last_30_days: int}
     */
    public static function getSummary(?AP_DB $db = null, ?int $now = null, array $args = []): array
    {
        $db = self::resolveDb($db);
        $empty = ['today' => 0, 'last_7_days' => 0, 'last_30_days' => 0];
        if ($db === null) {
            return $empty;
        }

        $now = ($now !== null && $now > 0) ? $now : time();
        $todayStart = date('Y-m-d 00:00:00', $now);
        $tomorrowStart = date('Y-m-d 00:00:00', $now + 86400);
        $day7Start = date('Y-m-d 00:00:00', $now - (6 * 86400));
        $day30Start = date('Y-m-d 00:00:00', $now - (29 * 86400));
        $excludeNoise = self::prepareReportNoiseArg($args)['exclude_noise'];

        return [
            'today' => self::countHits($db, [
                'since' => $todayStart,
                'until' => $tomorrowStart,
                'exclude_admin' => true,
                'exclude_noise' => $excludeNoise,
            ]),
            'last_7_days' => self::countHits($db, [
                'since' => $day7Start,
                'until' => $tomorrowStart,
                'exclude_admin' => true,
                'exclude_noise' => $excludeNoise,
            ]),
            'last_30_days' => self::countHits($db, [
                'since' => $day30Start,
                'until' => $tomorrowStart,
                'exclude_admin' => true,
                'exclude_noise' => $excludeNoise,
            ]),
        ];
    }

    /**
     * Top paths by hit count (for ACP "top pages" table).
     *
     * Args: since, until, day, limit (default 10, max 100), exclude_admin (default true),
     * exclude_noise (default true via filter `ap_analytics_exclude_noise`).
     *
     * @param array<string, mixed> $args
     *
     * @return list<array{path: string, object_id: int, hits: int}>
     */
    public static function getTopPaths(?AP_DB $db = null, array $args = []): array
    {
        $db = self::resolveDb($db);
        if ($db === null) {
            return [];
        }

        $args = self::prepareReportNoiseArg(self::normalizeReportArgs($args));
        $limit = self::clampLimit($args['limit'] ?? 10, 10, 100);

        $table = $db->quoteIdentifier($db->table('analytics_hits'));
        $pathCol = $db->quoteIdentifier('path');
        $objCol = $db->quoteIdentifier('object_id');
        [$whereSql, $params] = self::buildHitsWhereClause($db, $args);

        $sql = 'SELECT ' . $pathCol . ' AS path, ' . $objCol . ' AS object_id, COUNT(*) AS hits'
            . ' FROM ' . $table
            . $whereSql
            . ' GROUP BY ' . $pathCol . ', ' . $objCol
            . ' ORDER BY hits DESC, ' . $pathCol . ' ASC'
            . ' LIMIT ' . $limit;

        try {
            $rows = $db->getResults($sql, $params);
        } catch (Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'path' => (string) ($row->path ?? ''),
                'object_id' => max(0, (int) ($row->object_id ?? 0)),
                'hits' => max(0, (int) ($row->hits ?? 0)),
            ];
        }

        return $out;
    }

    /**
     * Top non-empty referrers by hit count.
     *
     * Args: since, until, day, limit (default 10, max 100), exclude_admin (default true),
     * exclude_noise (default true via filter `ap_analytics_exclude_noise`).
     *
     * @param array<string, mixed> $args
     *
     * @return list<array{referrer: string, hits: int}>
     */
    public static function getTopReferrers(?AP_DB $db = null, array $args = []): array
    {
        $db = self::resolveDb($db);
        if ($db === null) {
            return [];
        }

        $args = self::prepareReportNoiseArg(self::normalizeReportArgs($args));
        $limit = self::clampLimit($args['limit'] ?? 10, 10, 100);

        $table = $db->quoteIdentifier($db->table('analytics_hits'));
        $refCol = $db->quoteIdentifier('referrer');
        [$whereSql, $params] = self::buildHitsWhereClause($db, $args);

        // Only non-empty referrers.
        if ($whereSql === '') {
            $whereSql = ' WHERE ' . $refCol . " <> ''";
        } else {
            $whereSql .= ' AND ' . $refCol . " <> ''";
        }

        $sql = 'SELECT ' . $refCol . ' AS referrer, COUNT(*) AS hits'
            . ' FROM ' . $table
            . $whereSql
            . ' GROUP BY ' . $refCol
            . ' ORDER BY hits DESC, ' . $refCol . ' ASC'
            . ' LIMIT ' . $limit;

        try {
            $rows = $db->getResults($sql, $params);
        } catch (Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'referrer' => (string) ($row->referrer ?? ''),
                'hits' => max(0, (int) ($row->hits ?? 0)),
            ];
        }

        return $out;
    }

    /**
     * Hits and uniques grouped by one UTM column.
     *
     * `$column` must be `utm_source`, `utm_medium`, `utm_campaign`, or
     * `utm_content`. Any other name returns an empty list and is never
     * interpolated into SQL. Empty values are omitted.
     *
     * Args: since, until, day, limit (default 10, max 100), exclude_admin
     * (default true), exclude_noise (default true via filter
     * `ap_analytics_exclude_noise`).
     *
     * @param array<string, mixed> $args
     *
     * @return list<array{value: string, hits: int, uniques: int}>
     */
    public static function getBreakdown(string $column, ?AP_DB $db = null, array $args = []): array
    {
        $column = strtolower(trim($column));
        if (!in_array($column, self::BREAKDOWN_COLUMNS, true)) {
            return [];
        }

        $db = self::resolveDb($db);
        if ($db === null) {
            return [];
        }

        $quoted = $db->quoteIdentifier($column);
        $rows = self::fetchGroupedHits(
            $db,
            $args,
            $quoted . ' AS value, ' . self::sqlHitsAndUniques($db),
            $quoted,
            'hits DESC, ' . $quoted . ' ASC',
            $quoted . " <> ''"
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'value' => (string) ($row->value ?? ''),
                'hits' => max(0, (int) ($row->hits ?? 0)),
                'uniques' => max(0, (int) ($row->uniques ?? 0)),
            ];
        }

        return $out;
    }

    /**
     * Source × landing-path pairs.
     *
     * Source is `utm_source` when set, otherwise `go/<go_slug>`, otherwise
     * `referrer_host`, otherwise `(direct)`.
     *
     * Args match {@see getBreakdown()}.
     *
     * @param array<string, mixed> $args
     *
     * @return list<array{source: string, path: string, hits: int, uniques: int}>
     */
    public static function getSourceLandingPairs(?AP_DB $db = null, array $args = []): array
    {
        $db = self::resolveDb($db);
        if ($db === null) {
            return [];
        }

        $label = self::sqlSourceLabel($db);
        $path = $db->quoteIdentifier('path');
        $rows = self::fetchGroupedHits(
            $db,
            $args,
            $label . ' AS source, ' . $path . ' AS path, ' . self::sqlHitsAndUniques($db),
            $label . ', ' . $path,
            'hits DESC, source ASC, ' . $path . ' ASC'
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'source' => (string) ($row->source ?? ''),
                'path' => (string) ($row->path ?? ''),
                'hits' => max(0, (int) ($row->hits ?? 0)),
                'uniques' => max(0, (int) ($row->uniques ?? 0)),
            ];
        }

        return $out;
    }

    /**
     * Short-link leaderboard: rows with a non-empty `go_slug`, grouped by slug.
     *
     * Args match {@see getBreakdown()}.
     *
     * @param array<string, mixed> $args
     *
     * @return list<array{slug: string, hits: int, uniques: int}>
     */
    public static function getShortLinkLeaderboard(?AP_DB $db = null, array $args = []): array
    {
        $db = self::resolveDb($db);
        if ($db === null) {
            return [];
        }

        $slug = $db->quoteIdentifier('go_slug');
        $rows = self::fetchGroupedHits(
            $db,
            $args,
            $slug . ' AS slug, ' . self::sqlHitsAndUniques($db),
            $slug,
            'hits DESC, ' . $slug . ' ASC',
            $slug . " <> ''"
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'slug' => (string) ($row->slug ?? ''),
                'hits' => max(0, (int) ($row->hits ?? 0)),
                'uniques' => max(0, (int) ($row->uniques ?? 0)),
            ];
        }

        return $out;
    }

    /**
     * Referrer hosts for untagged visits.
     *
     * A visit is untagged when all five UTM columns and `go_slug` are empty
     * and `referrer_host` is not. Tagged hits and direct hits are omitted.
     *
     * Args match {@see getBreakdown()}.
     *
     * @param array<string, mixed> $args
     *
     * @return list<array{referrer_host: string, hits: int, uniques: int}>
     */
    public static function getTopReferrerHosts(?AP_DB $db = null, array $args = []): array
    {
        $db = self::resolveDb($db);
        if ($db === null) {
            return [];
        }

        $host = $db->quoteIdentifier('referrer_host');
        $rows = self::fetchGroupedHits(
            $db,
            $args,
            $host . ' AS referrer_host, ' . self::sqlHitsAndUniques($db),
            $host,
            'hits DESC, ' . $host . ' ASC',
            self::sqlUntaggedReferrer($db)
        );

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'referrer_host' => (string) ($row->referrer_host ?? ''),
                'hits' => max(0, (int) ($row->hits ?? 0)),
                'uniques' => max(0, (int) ($row->uniques ?? 0)),
            ];
        }

        return $out;
    }

    /**
     * Hits and uniques for a report window.
     *
     * Uniques are distinct non-empty `visitor_hash` values. Legacy rows
     * count toward hits only. `limit` is ignored.
     *
     * Args: since, until, day, exclude_admin (default true), exclude_noise
     * (default true via filter `ap_analytics_exclude_noise`).
     *
     * @param array<string, mixed> $args
     *
     * @return array{hits: int, uniques: int}
     */
    public static function getTotals(?AP_DB $db = null, array $args = []): array
    {
        $empty = ['hits' => 0, 'uniques' => 0];
        $db = self::resolveDb($db);
        if ($db === null) {
            return $empty;
        }

        $args = self::prepareReportNoiseArg(self::normalizeReportArgs($args));
        $table = $db->quoteIdentifier($db->table('analytics_hits'));
        [$whereSql, $params] = self::buildHitsWhereClause($db, $args);
        $sql = 'SELECT ' . self::sqlHitsAndUniques($db) . ' FROM ' . $table . $whereSql;

        try {
            $row = $db->getRow($sql, $params);
        } catch (Throwable) {
            return $empty;
        }
        if (is_array($row)) {
            return [
                'hits' => max(0, (int) ($row['hits'] ?? 0)),
                'uniques' => max(0, (int) ($row['uniques'] ?? 0)),
            ];
        }
        if (!is_object($row)) {
            return $empty;
        }

        return [
            'hits' => max(0, (int) ($row->hits ?? 0)),
            'uniques' => max(0, (int) ($row->uniques ?? 0)),
        ];
    }

    /**
     * Per-day pageview totals for a crude chart / last-N-days table.
     *
     * Args:
     * - `days` — number of calendar days including today (default 30, max 366)
     * - `since` / `until` — override range (takes precedence over days when both set)
     * - `exclude_admin` — default true
     * - `exclude_noise` — default true via filter `ap_analytics_exclude_noise`
     * - `now` — unix timestamp for relative "days" window
     * - `fill_gaps` — when true (default), include zero-hit days in range
     *
     * @param array<string, mixed> $args
     *
     * @return list<array{day: string, hits: int}>
     */
    public static function getDailyTotals(?AP_DB $db = null, array $args = []): array
    {
        $db = self::resolveDb($db);
        if ($db === null) {
            return [];
        }

        $args = self::prepareReportNoiseArg(self::normalizeReportArgs($args));
        $now = isset($args['now']) ? (int) $args['now'] : time();
        if ($now <= 0) {
            $now = time();
        }

        $fillGaps = !array_key_exists('fill_gaps', $args) || !empty($args['fill_gaps']);

        if (!isset($args['since']) || $args['since'] === '') {
            $nDays = self::clampLimit($args['days'] ?? 30, 30, 366);
            $args['since'] = date('Y-m-d 00:00:00', $now - (($nDays - 1) * 86400));
            $args['until'] = date('Y-m-d 00:00:00', $now + 86400);
        } elseif (!isset($args['until']) || $args['until'] === '') {
            $args['until'] = date('Y-m-d 00:00:00', $now + 86400);
        }

        $table = $db->quoteIdentifier($db->table('analytics_hits'));
        $dayExpr = self::sqlDayExpression($db, 'hit_time');
        [$whereSql, $params] = self::buildHitsWhereClause($db, $args);

        $sql = 'SELECT ' . $dayExpr . ' AS day, COUNT(*) AS hits'
            . ' FROM ' . $table
            . $whereSql
            . ' GROUP BY ' . $dayExpr
            . ' ORDER BY day ASC';

        try {
            $rows = $db->getResults($sql, $params);
        } catch (Throwable) {
            return [];
        }

        $byDay = [];
        foreach ($rows as $row) {
            $day = (string) ($row->day ?? '');
            if ($day === '') {
                continue;
            }
            // Normalize DATE objects / trailing time if any driver returns them.
            if (strlen($day) > 10) {
                $day = substr($day, 0, 10);
            }
            $byDay[$day] = max(0, (int) ($row->hits ?? 0));
        }

        if (!$fillGaps) {
            $out = [];
            foreach ($byDay as $day => $hits) {
                $out[] = ['day' => $day, 'hits' => $hits];
            }

            return $out;
        }

        $startDay = substr((string) $args['since'], 0, 10);
        $endExclusive = substr((string) $args['until'], 0, 10);
        $out = [];
        $ts = strtotime($startDay . ' 00:00:00');
        $endTs = strtotime($endExclusive . ' 00:00:00');
        if ($ts === false || $endTs === false) {
            foreach ($byDay as $day => $hits) {
                $out[] = ['day' => $day, 'hits' => $hits];
            }

            return $out;
        }

        // Safety: cap iteration.
        $maxSteps = 400;
        $steps = 0;
        while ($ts < $endTs && $steps < $maxSteps) {
            $day = date('Y-m-d', $ts);
            $out[] = [
                'day' => $day,
                'hits' => $byDay[$day] ?? 0,
            ];
            $ts += 86400;
            $steps++;
        }

        return $out;
    }

    /**
     * Aggregate raw hits into `analytics_daily` for a day range.
     *
     * Replaces daily rows for each calendar day in range (delete + insert by path/object).
     * Useful for cron or ACP "rebuild rollups". Does not require collection to be enabled.
     *
     * Args: since, until, day, days, now, exclude_admin (default false — rollups keep all hits).
     * `exclude_noise` is forced false so 404s, probe paths, and bots stay in the rollup.
     *
     * @param array<string, mixed> $args
     *
     * @return int Number of daily rows written.
     */
    public static function rollupDaily(?AP_DB $db = null, array $args = []): int
    {
        $db = self::resolveDb($db);
        if ($db === null) {
            return 0;
        }

        // Default: include admin hits in rollups (set before normalizeReportArgs).
        if (!array_key_exists('exclude_admin', $args)) {
            $args['exclude_admin'] = false;
        }
        // Rollups keep noise rows. Do not consult ap_analytics_exclude_noise.
        $args['exclude_noise'] = false;

        $args = self::normalizeReportArgs($args);
        $now = isset($args['now']) ? (int) $args['now'] : time();
        if ($now <= 0) {
            $now = time();
        }

        // Default range: last 30 days including today (normalize may have set day bounds).
        if (!isset($args['since']) || $args['since'] === '') {
            $nDays = self::clampLimit($args['days'] ?? 30, 30, 366);
            $args['since'] = date('Y-m-d 00:00:00', $now - (($nDays - 1) * 86400));
            $args['until'] = date('Y-m-d 00:00:00', $now + 86400);
        } elseif (!isset($args['until']) || $args['until'] === '') {
            $args['until'] = date('Y-m-d 00:00:00', $now + 86400);
        }

        $table = $db->quoteIdentifier($db->table('analytics_hits'));
        $dayExpr = self::sqlDayExpression($db, 'hit_time');
        $pathCol = $db->quoteIdentifier('path');
        $objCol = $db->quoteIdentifier('object_id');
        [$whereSql, $params] = self::buildHitsWhereClause($db, $args);

        $sql = 'SELECT ' . $dayExpr . ' AS day, ' . $pathCol . ' AS path, '
            . $objCol . ' AS object_id, COUNT(*) AS hits'
            . ' FROM ' . $table
            . $whereSql
            . ' GROUP BY ' . $dayExpr . ', ' . $pathCol . ', ' . $objCol
            . ' ORDER BY day ASC, path ASC';

        try {
            $rows = $db->getResults($sql, $params);
        } catch (Throwable) {
            return 0;
        }

        $startDay = substr((string) $args['since'], 0, 10);
        $endExclusive = substr((string) $args['until'], 0, 10);

        // Clear existing daily rows in range so rebuild is idempotent.
        try {
            $dailyTable = $db->quoteIdentifier($db->table('analytics_daily'));
            $dayCol = $db->quoteIdentifier('day');
            $db->query(
                'DELETE FROM ' . $dailyTable . ' WHERE ' . $dayCol . ' >= ? AND ' . $dayCol . ' < ?',
                [$startDay, $endExclusive]
            );
        } catch (Throwable) {
            return 0;
        }

        $written = 0;
        foreach ($rows as $row) {
            $day = (string) ($row->day ?? '');
            if (strlen($day) > 10) {
                $day = substr($day, 0, 10);
            }
            if ($day === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                continue;
            }
            $path = self::normalizePath((string) ($row->path ?? '/'));
            $objectId = max(0, (int) ($row->object_id ?? 0));
            $hits = max(0, (int) ($row->hits ?? 0));
            if ($hits < 1) {
                continue;
            }

            try {
                $result = $db->insert('analytics_daily', [
                    'day' => $day,
                    'path' => $path,
                    'object_id' => $objectId,
                    'hits' => $hits,
                ]);
            } catch (Throwable) {
                continue;
            }
            if ($result !== false) {
                $written++;
            }
        }

        if (function_exists('ap_do_action') && $written > 0) {
            try {
                ap_do_action('ap_analytics_rolled_up', $written, [
                    'since' => $args['since'],
                    'until' => $args['until'],
                ], $db);
            } catch (Throwable) {
                // Hooks must not undo rollup.
            }
        }

        return $written;
    }

    /**
     * Inclusive/exclusive datetime bounds for a calendar day (local time).
     *
     * @return array{since: string, until: string}
     */
    public static function dayBounds(string $day): array
    {
        $day = trim($day);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            $day = date('Y-m-d');
        }
        $ts = strtotime($day . ' 00:00:00');
        if ($ts === false) {
            $ts = strtotime(date('Y-m-d') . ' 00:00:00') ?: time();
            $day = date('Y-m-d', $ts);
        }

        return [
            'since' => $day . ' 00:00:00',
            'until' => date('Y-m-d 00:00:00', $ts + 86400),
        ];
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    private static function resolveDb(?AP_DB $db): ?AP_DB
    {
        if ($db instanceof AP_DB) {
            return $db;
        }
        if (function_exists('ap_db')) {
            try {
                $resolved = ap_db();
                if ($resolved instanceof AP_DB) {
                    return $resolved;
                }
            } catch (Throwable) {
                return null;
            }
        }
        if (isset($GLOBALS['apdb']) && $GLOBALS['apdb'] instanceof AP_DB) {
            return $GLOBALS['apdb'];
        }

        return null;
    }

    private static function isCliContext(): bool
    {
        $cli = false;
        if (defined('AP_CLI') && AP_CLI) {
            $cli = true;
        } else {
            $sapi = PHP_SAPI;
            $cli = $sapi === 'cli' || $sapi === 'phpdbg';
        }

        // Tests may force a web context: filter `ap_analytics_cli_context`.
        if (function_exists('ap_apply_filters')) {
            return (bool) ap_apply_filters('ap_analytics_cli_context', $cli);
        }

        return $cli;
    }

    /**
     * Whether this request is an ACP hit (AP_ADMIN).
     *
     * Filter `ap_analytics_admin_context` lets tests undo a process-wide
     * AP_ADMIN constant set by an earlier PHPUnit case.
     */
    private static function isAdminContext(): bool
    {
        $admin = defined('AP_ADMIN') && AP_ADMIN;
        if (function_exists('ap_apply_filters')) {
            return (bool) ap_apply_filters('ap_analytics_admin_context', $admin);
        }

        return $admin;
    }

    private static function isDoNotTrack(): bool
    {
        $dnt = $_SERVER['HTTP_DNT'] ?? null;
        if ($dnt === null || $dnt === '') {
            return false;
        }

        return (string) $dnt === '1';
    }

    private static function currentRequestPath(): string
    {
        $uri = '';
        if (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])) {
            $uri = $_SERVER['REQUEST_URI'];
        } elseif (isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME'])) {
            $uri = $_SERVER['SCRIPT_NAME'];
        }

        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '');
        if ($path === '' && $uri !== '' && !str_contains($uri, '://')) {
            $path = explode('?', $uri, 2)[0];
        }

        // Strip site home path prefix when available so stored paths are site-relative.
        if ($path !== '' && function_exists('ap_resolve_home_base')) {
            try {
                $home = (string) ap_resolve_home_base();
                $homePath = (string) (parse_url($home, PHP_URL_PATH) ?: '');
                $homePath = rtrim($homePath, '/');
                if ($homePath !== '' && $homePath !== '/' && str_starts_with($path, $homePath)) {
                    $path = substr($path, strlen($homePath)) ?: '/';
                }
            } catch (Throwable) {
                // Keep raw path.
            }
        }

        return self::normalizePath($path !== '' ? $path : '/');
    }

    private static function isAdminPath(string $path): bool
    {
        $path = strtolower($path);
        if (str_starts_with($path, '/ap-admin') || str_contains($path, '/ap-admin/')) {
            return true;
        }
        // Plain query-style install/admin entry points.
        if (str_contains($path, 'ap-admin')) {
            return true;
        }

        return false;
    }

    /**
     * Paths that are not human page views (feeds, API, sitemaps, install).
     */
    private static function isNonContentPath(string $path): bool
    {
        $path = strtolower($path);

        if ($path === '/robots.txt' || str_ends_with($path, '/robots.txt')) {
            return true;
        }
        // /sitemap.xml, /sitemap_index.xml, /wp-sitemap.xml, etc.
        if (str_contains($path, 'sitemap')) {
            return true;
        }
        if ($path === '/ap-json' || str_starts_with($path, '/ap-json/')) {
            return true;
        }
        // Exact /feed or /feed/… — not /feedback.
        if ($path === '/feed' || str_starts_with($path, '/feed/') || str_ends_with($path, '/feed')) {
            return true;
        }
        if ($path === '/install' || str_starts_with($path, '/install/')) {
            return true;
        }

        // Query-string style detected from REQUEST_URI query.
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $query = (string) (parse_url($uri, PHP_URL_QUERY) ?: '');
        if ($query !== '') {
            parse_str($query, $q);
            if (isset($q['feed']) || isset($q['rest_route']) || isset($q['sitemap']) || isset($q['robots'])) {
                return true;
            }
        }

        return false;
    }

    private static function isNonContentRequestFromGlobals(): bool
    {
        $vars = null;
        if (isset($GLOBALS['ap_rewrite_vars']) && is_array($GLOBALS['ap_rewrite_vars'])) {
            $vars = $GLOBALS['ap_rewrite_vars'];
        }

        // index.php keeps $apRewriteVars locally; also peek main query flags.
        if (isset($GLOBALS['ap_query']) && is_object($GLOBALS['ap_query'])) {
            $q = $GLOBALS['ap_query'];
            if (isset($q->is_feed) && $q->is_feed) {
                return true;
            }
        }

        if (!is_array($vars)) {
            return false;
        }

        if (class_exists('AP_Feed', false) && method_exists('AP_Feed', 'isFeedRequest') && AP_Feed::isFeedRequest($vars)) {
            return true;
        }
        if (class_exists('AP_Rest', false) && method_exists('AP_Rest', 'isRestRequest') && AP_Rest::isRestRequest($vars)) {
            return true;
        }
        if (class_exists('AP_Sitemap', false)) {
            if (method_exists('AP_Sitemap', 'isSitemapRequest') && AP_Sitemap::isSitemapRequest($vars)) {
                return true;
            }
            if (method_exists('AP_Sitemap', 'isRobotsRequest') && AP_Sitemap::isRobotsRequest($vars)) {
                return true;
            }
        }

        return false;
    }

    private static function currentStatusCode(): int
    {
        if (isset($GLOBALS['ap_query']) && is_object($GLOBALS['ap_query'])) {
            $q = $GLOBALS['ap_query'];
            if (isset($q->is_404) && $q->is_404) {
                return 404;
            }
        }

        $code = http_response_code();
        if (is_int($code) && $code >= 100 && $code <= 599) {
            return $code;
        }

        return 200;
    }

    private static function currentUserIsAdmin(?AP_DB $db): bool
    {
        if (function_exists('ap_current_user_can')) {
            try {
                return ap_current_user_can('manage_options', $db);
            } catch (Throwable) {
                return false;
            }
        }
        if (class_exists('AP_Roles', false) && method_exists('AP_Roles', 'currentUserCan')) {
            try {
                return AP_Roles::currentUserCan('manage_options', $db);
            } catch (Throwable) {
                return false;
            }
        }

        return false;
    }

    private static function nowLocal(): string
    {
        return date('Y-m-d H:i:s');
    }

    private static function truncateUtf8(string $value, int $max): string
    {
        if ($max < 1) {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($value, 'UTF-8') <= $max) {
                return $value;
            }

            return mb_substr($value, 0, $max, 'UTF-8');
        }
        if (strlen($value) <= $max) {
            return $value;
        }

        return substr($value, 0, $max);
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private static function normalizeReportArgs(array $args): array
    {
        if (
            isset($args['day']) && is_string($args['day']) && $args['day'] !== ''
            && (!isset($args['since']) || $args['since'] === '')
        ) {
            $bounds = self::dayBounds($args['day']);
            $args['since'] = $bounds['since'];
            $args['until'] = $bounds['until'];
        }

        if (isset($args['path']) && is_string($args['path'])) {
            $args['path'] = self::normalizePath($args['path']);
        }

        if (isset($args['ua_class']) && is_string($args['ua_class'])) {
            $args['ua_class'] = self::sanitizeUaClass($args['ua_class']);
        }

        // Default for report reads: exclude admin-flagged hits.
        if (!array_key_exists('exclude_admin', $args)) {
            $args['exclude_admin'] = true;
        }

        return $args;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array{0: string, 1: list<mixed>} Full SELECT SQL + params.
     */
    private static function buildHitsWhere(AP_DB $db, array $args, string $selectExpr): array
    {
        $table = $db->quoteIdentifier($db->table('analytics_hits'));
        [$whereSql, $params] = self::buildHitsWhereClause($db, $args);

        return ['SELECT ' . $selectExpr . ' FROM ' . $table . $whereSql, $params];
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array{0: string, 1: list<mixed>} WHERE clause (leading space + WHERE …) and params.
     */
    private static function buildHitsWhereClause(AP_DB $db, array $args): array
    {
        $parts = [];
        $params = [];

        if (isset($args['since']) && is_string($args['since']) && $args['since'] !== '') {
            $parts[] = $db->quoteIdentifier('hit_time') . ' >= ?';
            $params[] = $args['since'];
        }
        if (isset($args['until']) && is_string($args['until']) && $args['until'] !== '') {
            $parts[] = $db->quoteIdentifier('hit_time') . ' < ?';
            $params[] = $args['until'];
        }
        if (isset($args['path']) && is_string($args['path']) && $args['path'] !== '') {
            $parts[] = $db->quoteIdentifier('path') . ' = ?';
            $params[] = $args['path'];
        }
        if (array_key_exists('object_id', $args) && $args['object_id'] !== null && $args['object_id'] !== '') {
            $parts[] = $db->quoteIdentifier('object_id') . ' = ?';
            $params[] = max(0, (int) $args['object_id']);
        }
        if (isset($args['status_code']) && $args['status_code'] !== '' && $args['status_code'] !== null) {
            $parts[] = $db->quoteIdentifier('status_code') . ' = ?';
            $params[] = (int) $args['status_code'];
        }
        if (isset($args['ua_class']) && is_string($args['ua_class']) && $args['ua_class'] !== '') {
            $parts[] = $db->quoteIdentifier('ua_class') . ' = ?';
            $params[] = $args['ua_class'];
        }
        if (!empty($args['exclude_admin'])) {
            $parts[] = $db->quoteIdentifier('is_admin') . ' = 0';
        }
        if (self::shouldExcludeNoise($args, $db)) {
            foreach (self::noiseExclusionSql($db) as $fragment) {
                $parts[] = $fragment;
            }
        }

        if ($parts === []) {
            return ['', []];
        }

        return [' WHERE ' . implode(' AND ', $parts), $params];
    }

    /**
     * Driver-specific expression that yields YYYY-MM-DD from a datetime column.
     */
    private static function sqlDayExpression(AP_DB $db, string $column): string
    {
        $col = $db->quoteIdentifier($column);

        return match ($db->getDriver()) {
            'mysql' => 'DATE(' . $col . ')',
            'pgsql' => '(' . $col . ')::date',
            default => 'substr(' . $col . ', 1, 10)',
        };
    }

    private static function clampLimit(mixed $value, int $default, int $max): int
    {
        if (!is_numeric($value)) {
            return $default;
        }
        $n = (int) $value;
        if ($n < 1) {
            return $default;
        }

        return min($max, $n);
    }

    /**
     * Mark a report query so {@see buildHitsWhereClause()} drops noise rows.
     *
     * An explicit `exclude_noise` value is kept. When the key is omitted, null
     * tells the clause to use filter `ap_analytics_exclude_noise` (default true).
     * {@see countHits()} does not call this, so its default still counts 404s.
     *
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private static function prepareReportNoiseArg(array $args): array
    {
        if (!array_key_exists('exclude_noise', $args)) {
            $args['exclude_noise'] = null;
        }

        return $args;
    }

    /**
     * Whether this query should omit 404s, scanner probes, and bot rows.
     *
     * The key is absent for {@see countHits()} unless the caller passed it,
     * and that default stays false. Null means "use the filter" (default true).
     * An explicit flag wins over `ap_analytics_exclude_noise`.
     *
     * @param array<string, mixed> $args
     */
    private static function shouldExcludeNoise(array $args, ?AP_DB $db): bool
    {
        if (!array_key_exists('exclude_noise', $args)) {
            return false;
        }
        if ($args['exclude_noise'] === null) {
            $exclude = true;
            if (function_exists('ap_apply_filters')) {
                $exclude = (bool) ap_apply_filters('ap_analytics_exclude_noise', true, $db);
            }

            return $exclude;
        }

        return self::isEnabledFlag($args['exclude_noise']);
    }

    /**
     * Interpret a report flag. Strings "0" / "false" / "no" / "off" are false.
     */
    private static function isEnabledFlag(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value !== 0;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return false;
    }

    /**
     * Case-insensitive path prefixes left out of reports (SPEC D8).
     *
     * `/.env` also covers paths that start with `/.env.`.
     *
     * @return list<string>
     */
    private static function noisePathPrefixes(): array
    {
        return [
            '/wp-',
            '/.env',
            '/.git/',
            '/.aws/',
            '/vendor/phpunit',
        ];
    }

    /**
     * Case-insensitive exact probe paths left out of reports (SPEC D8).
     *
     * @return list<string>
     */
    private static function noisePathExact(): array
    {
        return [
            '/config.json',
            '/xmlrpc.php',
        ];
    }

    /**
     * SQL predicates that drop HTTP 404s, scanner probes, and bot rows.
     *
     * @return list<string>
     */
    private static function noiseExclusionSql(AP_DB $db): array
    {
        $statusCol = $db->quoteIdentifier('status_code');
        $pathExpr = 'LOWER(' . $db->quoteIdentifier('path') . ')';
        $uaExpr = 'LOWER(' . $db->quoteIdentifier('ua_class') . ')';

        $parts = [$statusCol . ' <> 404'];
        foreach (self::noisePathPrefixes() as $prefix) {
            $parts[] = $pathExpr . " NOT LIKE '" . str_replace("'", "''", $prefix) . "%'";
        }
        $exact = [];
        foreach (self::noisePathExact() as $path) {
            $exact[] = "'" . str_replace("'", "''", $path) . "'";
        }
        $parts[] = $pathExpr . ' NOT IN (' . implode(', ', $exact) . ')';
        $parts[] = $uaExpr . " <> 'bot'";

        return $parts;
    }

    /**
     * SELECT fragment: every hit, plus distinct non-empty visitor hashes.
     *
     * `NULLIF` turns '' into NULL so COUNT(DISTINCT) ignores legacy rows.
     * Those rows still increment COUNT(*).
     */
    private static function sqlHitsAndUniques(AP_DB $db): string
    {
        $hash = $db->quoteIdentifier('visitor_hash');

        return 'COUNT(*) AS hits, COUNT(DISTINCT NULLIF(' . $hash . ", '')) AS uniques";
    }

    /**
     * Source label: utm_source, else `go/<slug>`, else referrer_host, else (direct).
     */
    private static function sqlSourceLabel(AP_DB $db): string
    {
        $source = $db->quoteIdentifier('utm_source');
        $slug = $db->quoteIdentifier('go_slug');
        $host = $db->quoteIdentifier('referrer_host');
        $goLabel = self::sqlConcatPrefix($db, self::SOURCE_GO_PREFIX, $slug);

        return 'CASE'
            . ' WHEN ' . $source . " <> '' THEN " . $source
            . ' WHEN ' . $slug . " <> '' THEN " . $goLabel
            . ' WHEN ' . $host . " <> '' THEN " . $host
            . " ELSE '" . self::SOURCE_DIRECT . "' END";
    }

    /**
     * Prefix a quoted column with a fixed literal (`go/` + slug).
     *
     * MySQL treats `||` as OR unless PIPES_AS_CONCAT is on, so it uses CONCAT.
     */
    private static function sqlConcatPrefix(AP_DB $db, string $prefix, string $quotedColumn): string
    {
        $literal = "'" . str_replace("'", "''", $prefix) . "'";
        if ($db->getDriver() === 'mysql') {
            return 'CONCAT(' . $literal . ', ' . $quotedColumn . ')';
        }

        return $literal . ' || ' . $quotedColumn;
    }

    /**
     * Untagged visit that still has an external referrer host (SPEC D10).
     *
     * All five UTM columns and go_slug are empty, and referrer_host is not.
     */
    private static function sqlUntaggedReferrer(AP_DB $db): string
    {
        $parts = [];
        foreach (self::UTM_KEYS as $key) {
            $parts[] = $db->quoteIdentifier($key) . " = ''";
        }
        $parts[] = $db->quoteIdentifier('go_slug') . " = ''";
        $parts[] = $db->quoteIdentifier('referrer_host') . " <> ''";

        return implode(' AND ', $parts);
    }

    /**
     * Grouped report query. Fragments are internal SQL, never request input.
     *
     * `limit` is clamped and inlined as an integer.
     *
     * @param array<string, mixed> $args
     *
     * @return list<object>
     */
    private static function fetchGroupedHits(
        AP_DB $db,
        array $args,
        string $selectList,
        string $groupBy,
        string $orderBy,
        string $extraWhere = ''
    ): array {
        $args = self::prepareReportNoiseArg(self::normalizeReportArgs($args));
        $limit = self::clampLimit($args['limit'] ?? 10, 10, 100);
        $table = $db->quoteIdentifier($db->table('analytics_hits'));
        [$whereSql, $params] = self::buildHitsWhereClause($db, $args);
        if ($extraWhere !== '') {
            if ($whereSql === '') {
                $whereSql = ' WHERE ' . $extraWhere;
            } else {
                $whereSql .= ' AND ' . $extraWhere;
            }
        }

        $sql = 'SELECT ' . $selectList
            . ' FROM ' . $table
            . $whereSql
            . ' GROUP BY ' . $groupBy
            . ' ORDER BY ' . $orderBy
            . ' LIMIT ' . $limit;

        try {
            $rows = $db->getResults($sql, $params);
        } catch (Throwable) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (is_object($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }
}
