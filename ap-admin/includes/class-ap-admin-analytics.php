<?php

/**
 * ACP Analytics screen helpers — report data + settings for local privacy-respecting analytics.
 *
 * Uses {@see AP_Analytics} for config and aggregation. Access is gated by
 * {@see CAPABILITY} on the entry script (Tools → Analytics).
 *
 * @package AgoraPress
 */

declare(strict_types=1);

/**
 * Admin analytics report builder and settings save.
 */
class AP_Admin_Analytics
{
    /** Capability required to view/save the Analytics ACP screen. */
    public const CAPABILITY = 'manage_options';

    /** Nonce action for the Analytics settings form. */
    public const NONCE_ACTION = 'ap_analytics_settings';

    /** POST field name for the settings submit button. */
    public const SETTINGS_SUBMIT = 'ap_save_analytics';

    /** Default window for top paths / referrers / daily table (calendar days including today). */
    public const DEFAULT_DAYS = 30;

    /** Allowed day-window choices for the daily table / top lists. */
    public const ALLOWED_DAYS = [7, 14, 30, 90];

    /** Report range presets. `all` starts at {@see RANGE_ALL_SINCE}. */
    public const ALLOWED_RANGES = ['today', '7d', '14d', '30d', '90d', 'all'];

    /** Inclusive start of the `all` range (SPEC D9). */
    public const RANGE_ALL_SINCE = '1970-01-01 00:00:00';

    /** Default row limit for top paths and top referrers. */
    public const DEFAULT_TOP_LIMIT = 10;

    /**
     * Brief screen intro: local-only collection, no third parties, not HoF / version check.
     *
     * Shown under the Analytics page title so admins understand privacy posture at a glance.
     */
    public const PRIVACY_INTRO =
        'Local pageview reports for this site only. Data is stored in your database '
        . 'and is never sent to third parties or the AgoraPress project site. '
        . 'Collection is separate from Hall of Fame and the version check.';

    /**
     * Short help under the “Enable pageview collection” checkbox.
     */
    public const PRIVACY_COLLECTION_HELP =
        'When on, public GET/HEAD page views are recorded server-side into this site’s '
        . 'database only. No third-party scripts, pixels, or external analytics endpoints. '
        . 'This is not Hall of Fame registration and not the public version check. '
        . 'Admin screens, feeds, and logged-in administrators are excluded by default. '
        . 'Off by default so nothing is collected until you opt in.';

    /**
     * Whether the current user may view the Analytics screen.
     */
    public static function currentUserCanView(?AP_DB $db = null): bool
    {
        if (class_exists('AP_Admin', false)) {
            return AP_Admin::currentUserCan(self::CAPABILITY, $db);
        }
        if (function_exists('ap_current_user_can')) {
            return ap_current_user_can(self::CAPABILITY, null, $db);
        }

        return false;
    }

    /**
     * Whether the request is a settings form POST for this screen.
     *
     * @param array<string, mixed> $post Typically $_POST.
     * @param array<string, mixed> $server Typically $_SERVER.
     */
    public static function isSettingsPost(array $post = [], array $server = []): bool
    {
        if ($post === [] && isset($_POST) && is_array($_POST)) {
            $post = $_POST;
        }
        if ($server === [] && isset($_SERVER) && is_array($_SERVER)) {
            $server = $_SERVER;
        }
        $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'POST') {
            return false;
        }

        return isset($post[self::SETTINGS_SUBMIT])
            || isset($post['ap_settings_submit']);
    }

    /**
     * Persist analytics settings from a form POST payload.
     *
     * Checkbox: absent or empty → collection off. Retention days sanitized via
     * {@see AP_Analytics::sanitizeRetentionDays()}.
     *
     * @param array<string, mixed> $post Form fields (typically $_POST).
     * @param int|null             $userId Acting user for nonce verification (null = current).
     *
     * @return array{
     *     ok: bool,
     *     message_key: string,
     *     error: string,
     *     enabled?: bool,
     *     retention_days?: int
     * }
     */
    public static function saveSettingsFromPost(array $post, ?int $userId = null, ?AP_DB $db = null): array
    {
        if ($userId === null && function_exists('ap_get_current_user_id')) {
            $userId = (int) ap_get_current_user_id();
        }
        $userId = (int) ($userId ?? 0);

        $nonce = (string) ($post['_ap_nonce'] ?? '');
        $nonceOk = false;
        if (function_exists('ap_check_nonce')) {
            $nonceOk = ap_check_nonce($nonce, self::NONCE_ACTION, $userId > 0 ? $userId : null);
        }
        if (!$nonceOk) {
            return [
                'ok' => false,
                'message_key' => 'nonce',
                'error' => 'Security check failed. Please try again.',
            ];
        }

        $can = false;
        if (class_exists('AP_Admin', false) && $userId > 0) {
            $can = AP_Admin::userCan($userId, self::CAPABILITY, null, $db);
        } elseif (class_exists('AP_Roles', false) && $userId > 0) {
            $can = AP_Roles::userCan($userId, self::CAPABILITY, null, $db);
        } elseif (function_exists('ap_user_can') && $userId > 0) {
            $can = ap_user_can($userId, self::CAPABILITY, null, $db);
        }
        if (!$can) {
            return [
                'ok' => false,
                'message_key' => 'error',
                'error' => 'You do not have permission to change analytics settings.',
            ];
        }

        if (!class_exists('AP_Analytics', false)) {
            return [
                'ok' => false,
                'message_key' => 'error',
                'error' => 'Analytics is not available.',
            ];
        }

        // Unchecked checkbox is absent from POST.
        $enabledRaw = $post['analytics_enabled'] ?? $post['ap_analytics_enabled'] ?? '0';
        $retentionRaw = $post['analytics_retention_days']
            ?? $post['ap_analytics_retention_days']
            ?? AP_Analytics::DEFAULT_RETENTION_DAYS;

        $ok = AP_Analytics::updateSettings([
            'analytics_enabled' => $enabledRaw,
            'analytics_retention_days' => $retentionRaw,
        ], $db);

        if (!$ok) {
            return [
                'ok' => false,
                'message_key' => 'error',
                'error' => 'Could not save analytics settings.',
            ];
        }

        return [
            'ok' => true,
            'message_key' => 'analytics_saved',
            'error' => '',
            'enabled' => AP_Analytics::isEnabled($db),
            'retention_days' => AP_Analytics::getRetentionDays($db),
        ];
    }

    /**
     * Normalize a requested day window to an allowed value.
     */
    public static function sanitizeDays(mixed $value): int
    {
        if (!is_numeric($value)) {
            return self::DEFAULT_DAYS;
        }
        $n = (int) $value;
        if (in_array($n, self::ALLOWED_DAYS, true)) {
            return $n;
        }

        return self::DEFAULT_DAYS;
    }

    /**
     * Resolve the report window from `from`/`to`, `range`, or `days`.
     *
     * Valid `from` and `to` (YYYY-MM-DD, inclusive) override `range`.
     * `range` is today, 7d, 14d, 30d, 90d, or all (`all` starts 1970-01-01).
     * `days` (7|14|30|90) still maps to 7d, 14d, 30d, 90d.
     * Invalid values fall back to the 30-day default. `until` is the start
     * of the day after the inclusive end, matching the hit queries.
     *
     * @param array<string, mixed> $args
     *
     * @return array{since: string, until: string, days: int, range_key: string}
     */
    public static function resolveRange(array $args, ?int $now = null): array
    {
        if ($now === null || $now <= 0) {
            $now = isset($args['now']) ? (int) $args['now'] : time();
        }
        if ($now <= 0) {
            $now = time();
        }
        $until = date('Y-m-d 00:00:00', $now + 86400);

        $from = self::normalizeDay($args['from'] ?? null);
        $to = self::normalizeDay($args['to'] ?? null);
        if ($from !== null && $to !== null && $from <= $to) {
            $next = strtotime($to . ' +1 day');
            if ($next !== false) {
                $until = date('Y-m-d 00:00:00', $next);
            }

            return [
                'since' => $from . ' 00:00:00',
                'until' => $until,
                'days' => self::inclusiveDayCount($from, $to),
                'range_key' => 'custom',
            ];
        }

        $range = '';
        if (isset($args['range']) && is_scalar($args['range'])) {
            $range = strtolower(trim((string) $args['range']));
        }
        if (!in_array($range, self::ALLOWED_RANGES, true)) {
            $range = '';
        }
        if ($range === '' && array_key_exists('days', $args)) {
            $range = self::sanitizeDays($args['days']) . 'd';
        }
        if ($range === '') {
            $range = self::DEFAULT_DAYS . 'd';
        }

        if ($range === 'all') {
            return [
                'since' => self::RANGE_ALL_SINCE,
                'until' => $until,
                'days' => self::DEFAULT_DAYS,
                'range_key' => 'all',
            ];
        }
        if ($range === 'today') {
            return [
                'since' => date('Y-m-d 00:00:00', $now),
                'until' => $until,
                'days' => 1,
                'range_key' => 'today',
            ];
        }

        $days = match ($range) {
            '7d' => 7,
            '14d' => 14,
            '30d' => 30,
            '90d' => 90,
            default => self::DEFAULT_DAYS,
        };

        return [
            'since' => date('Y-m-d 00:00:00', $now - (($days - 1) * 86400)),
            'until' => $until,
            'days' => $days,
            'range_key' => $days . 'd',
        ];
    }

    /**
     * Build the full report payload for the ACP Analytics screen.
     *
     * @param array<string, mixed> $args {
     *     @type int|string $days          Window 7|14|30|90 (default 30). Used when range and from/to are absent.
     *     @type string     $range         today|7d|14d|30d|90d|all. Overrides `days` when valid.
     *     @type string     $from          Inclusive start YYYY-MM-DD. With `to`, overrides `range`.
     *     @type string     $to            Inclusive end YYYY-MM-DD.
     *     @type int        $limit         Max rows for top lists (default 10).
     *     @type int        $now           Unix timestamp for relative ranges (tests).
     *     @type bool       $exclude_noise Forwarded to report queries when set.
     * }
     *
     * @return array{
     *     enabled: bool,
     *     retention_days: int,
     *     days: int,
     *     summary: array{today: int, last_7_days: int, last_30_days: int},
     *     top_paths: list<array{path: string, object_id: int, hits: int}>,
     *     top_referrers: list<array{referrer: string, hits: int}>,
     *     daily: list<array{day: string, hits: int}>,
     *     has_hits: bool,
     *     range: array{since: string, until: string},
     *     range_key: string,
     *     breakdowns: array{
     *         sources: list<array{value: string, hits: int, uniques: int}>,
     *         mediums: list<array{value: string, hits: int, uniques: int}>,
     *         campaigns: list<array{value: string, hits: int, uniques: int}>,
     *         contents: list<array{value: string, hits: int, uniques: int}>
     *     },
     *     source_landing: list<array{source: string, path: string, hits: int, uniques: int}>,
     *     short_links: list<array{slug: string, hits: int, uniques: int}>,
     *     top_referrer_hosts: list<array{referrer_host: string, hits: int, uniques: int}>,
     *     totals: array{hits: int, uniques: int}
     * }
     */
    public static function getReport(?AP_DB $db = null, array $args = []): array
    {
        $limit = 10;
        if (isset($args['limit']) && is_numeric($args['limit'])) {
            $limit = max(1, min(100, (int) $args['limit']));
        }
        $now = isset($args['now']) ? (int) $args['now'] : time();
        if ($now <= 0) {
            $now = time();
        }
        $resolved = self::resolveRange($args, $now);
        $days = $resolved['days'];

        $enabled = false;
        $retention = 90;
        if (class_exists('AP_Analytics', false)) {
            $enabled = AP_Analytics::isEnabled($db);
            $retention = AP_Analytics::getRetentionDays($db);
        }

        $summary = ['today' => 0, 'last_7_days' => 0, 'last_30_days' => 0];
        $topPaths = [];
        $topReferrers = [];
        $daily = [];
        $breakdowns = [
            'sources' => [],
            'mediums' => [],
            'campaigns' => [],
            'contents' => [],
        ];
        $sourceLanding = [];
        $shortLinks = [];
        $topReferrerHosts = [];
        $totals = ['hits' => 0, 'uniques' => 0];

        $since = $resolved['since'];
        $until = $resolved['until'];
        $noise = [];
        if (array_key_exists('exclude_noise', $args)) {
            $noise['exclude_noise'] = $args['exclude_noise'];
        }
        $fillGaps = true;
        $sinceTs = strtotime($since);
        $untilTs = strtotime($until);
        if ($sinceTs !== false && $untilTs !== false && $untilTs > $sinceTs) {
            $spanDays = (int) (($untilTs - $sinceTs) / 86400);
            if ($spanDays > 366) {
                $fillGaps = false;
            }
        }

        if (class_exists('AP_Analytics', false)) {
            $summary = AP_Analytics::getSummary($db, $now, $noise);
            $rangeArgs = array_merge([
                'since' => $since,
                'until' => $until,
                'exclude_admin' => true,
                'limit' => $limit,
            ], $noise);
            $topPaths = AP_Analytics::getTopPaths($db, $rangeArgs);
            $topReferrers = AP_Analytics::getTopReferrers($db, $rangeArgs);
            $daily = AP_Analytics::getDailyTotals($db, array_merge([
                'since' => $since,
                'until' => $until,
                'now' => $now,
                'exclude_admin' => true,
                'fill_gaps' => $fillGaps,
            ], $noise));
            $breakdowns = [
                'sources' => AP_Analytics::getBreakdown('utm_source', $db, $rangeArgs),
                'mediums' => AP_Analytics::getBreakdown('utm_medium', $db, $rangeArgs),
                'campaigns' => AP_Analytics::getBreakdown('utm_campaign', $db, $rangeArgs),
                'contents' => AP_Analytics::getBreakdown('utm_content', $db, $rangeArgs),
            ];
            $sourceLanding = AP_Analytics::getSourceLandingPairs($db, $rangeArgs);
            $shortLinks = AP_Analytics::getShortLinkLeaderboard($db, $rangeArgs);
            $topReferrerHosts = AP_Analytics::getTopReferrerHosts($db, $rangeArgs);
            $totals = AP_Analytics::getTotals($db, $rangeArgs);
        } elseif (function_exists('ap_analytics_summary')) {
            $summary = ap_analytics_summary($db, $now);
        }

        $hasHits = ((int) ($summary['last_30_days'] ?? 0)) > 0
            || ((int) ($summary['today'] ?? 0)) > 0
            || ((int) ($summary['last_7_days'] ?? 0)) > 0
            || $topPaths !== []
            || $topReferrers !== [];

        if (!$hasHits && $daily !== []) {
            foreach ($daily as $row) {
                if ((int) ($row['hits'] ?? 0) > 0) {
                    $hasHits = true;
                    break;
                }
            }
        }

        return [
            'enabled' => $enabled,
            'retention_days' => $retention,
            'days' => $days,
            'summary' => $summary,
            'top_paths' => $topPaths,
            'top_referrers' => $topReferrers,
            'daily' => $daily,
            'has_hits' => $hasHits,
            'range' => [
                'since' => $since,
                'until' => $until,
            ],
            'range_key' => $resolved['range_key'],
            'breakdowns' => $breakdowns,
            'source_landing' => $sourceLanding,
            'short_links' => $shortLinks,
            'top_referrer_hosts' => $topReferrerHosts,
            'totals' => $totals,
        ];
    }

    /**
     * Max hit count in a daily series (for simple bar scaling). 0 when empty.
     *
     * @param list<array{day?: string, hits?: int}> $daily
     */
    public static function maxDailyHits(array $daily): int
    {
        $max = 0;
        foreach ($daily as $row) {
            $hits = (int) ($row['hits'] ?? 0);
            if ($hits > $max) {
                $max = $hits;
            }
        }

        return $max;
    }

    /**
     * Truncate a path or referrer for table display.
     */
    public static function truncateLabel(string $label, int $max = 64): string
    {
        $label = trim($label);
        if ($label === '') {
            return '—';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($label, 'UTF-8') <= $max) {
                return $label;
            }

            return mb_substr($label, 0, $max - 1, 'UTF-8') . '…';
        }
        if (strlen($label) <= $max) {
            return $label;
        }

        return substr($label, 0, $max - 1) . '…';
    }

    /**
     * Classify the overall empty / disabled state for the Analytics screen.
     *
     * @return 'disabled_no_data'|'disabled_with_history'|'enabled_no_data'|'has_data'
     */
    public static function emptyStateKind(bool $enabled, bool $hasHits): string
    {
        if ($hasHits) {
            return $enabled ? 'has_data' : 'disabled_with_history';
        }

        return $enabled ? 'enabled_no_data' : 'disabled_no_data';
    }

    /**
     * User-facing empty copy for a report widget (paths, referrers, daily, page).
     *
     * When the list for the selected window is empty, messages distinguish:
     * collection off with no history, collection on but nothing recorded yet,
     * and “no activity in this window” when history exists elsewhere.
     *
     * @param string $widget  One of: paths, referrers, daily, page.
     * @param int    $days    Selected report window (for “this window” copy).
     * @param bool   $listEmpty True when the widget’s current list has no rows / no hits.
     *
     * @return array{kind: string, title: string, message: string, show_settings_link: bool}
     */
    public static function emptyStateFor(
        string $widget,
        bool $enabled,
        bool $hasHits,
        int $days = self::DEFAULT_DAYS,
        bool $listEmpty = true
    ): array {
        $kind = self::emptyStateKind($enabled, $hasHits);
        $days = self::sanitizeDays($days);
        $widget = strtolower(trim($widget));
        if (!in_array($widget, ['paths', 'referrers', 'daily', 'page'], true)) {
            $widget = 'page';
        }

        // Widget has rows — caller should not render empty UI.
        if (!$listEmpty) {
            return [
                'kind' => $kind,
                'title' => '',
                'message' => '',
                'show_settings_link' => false,
            ];
        }

        // History exists (possibly outside this window): window-specific empty.
        if ($hasHits) {
            $title = 'No activity in this window';
            if ($widget === 'referrers') {
                $message = 'No referrers recorded in the last ' . $days . ' days.';
            } elseif ($widget === 'paths') {
                $message = 'No pageviews in the last ' . $days . ' days.';
            } elseif ($widget === 'daily') {
                $message = 'No pageviews in the last ' . $days . ' days.';
            } else {
                $message = 'No pageviews in the selected window.';
            }

            return [
                'kind' => $kind,
                'title' => $title,
                'message' => $message,
                'show_settings_link' => false,
            ];
        }

        // No hits at all.
        if (!$enabled) {
            $title = 'No data yet';
            $message = 'Collection is off. Enable pageview collection in Analytics settings '
                . 'to start recording public visits. Nothing is stored until you opt in.';
            if ($widget === 'referrers') {
                $message = 'No referrers yet. Turn on collection in Analytics settings to record public page views.';
            } elseif ($widget === 'paths') {
                $message = 'No pageviews yet. Turn on collection in Analytics settings to start recording public visits.';
            } elseif ($widget === 'daily') {
                $message = 'No data yet. Turn on collection in Analytics settings to start recording public page views.';
            }

            return [
                'kind' => 'disabled_no_data',
                'title' => $title,
                'message' => $message,
                'show_settings_link' => true,
            ];
        }

        // Enabled, never recorded a hit (or all pruned).
        $title = 'Waiting for pageviews';
        $message = 'Collection is on. Public GET/HEAD visits will appear here after the next page load. '
            . 'Admin screens and logged-in administrators are excluded by default.';
        if ($widget === 'referrers') {
            $message = 'Collection is on, but no referrers have been recorded yet. '
                . 'Referrers appear when public visitors arrive from other sites.';
        } elseif ($widget === 'paths') {
            $message = 'Collection is on, but no pageviews have been recorded yet. '
                . 'Visit a public page (while not logged in as an administrator) to generate the first hit.';
        } elseif ($widget === 'daily') {
            $message = 'Collection is on, but no pageviews have been recorded yet. '
                . 'Daily totals fill in as public traffic is recorded.';
        }

        return [
            'kind' => 'enabled_no_data',
            'title' => $title,
            'message' => $message,
            'show_settings_link' => false,
        ];
    }

    /**
     * Render a compact empty-state block for an Analytics widget.
     *
     * @param array{kind?: string, title?: string, message?: string, show_settings_link?: bool} $state
     */
    public static function renderEmptyState(array $state, string $extraClass = ''): string
    {
        $message = trim((string) ($state['message'] ?? ''));
        if ($message === '') {
            return '';
        }
        $title = trim((string) ($state['title'] ?? ''));
        $kind = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($state['kind'] ?? 'empty'))) ?: 'empty';
        $showLink = !empty($state['show_settings_link']);
        $class = 'ap-analytics-empty ap-analytics-empty--' . $kind;
        if ($extraClass !== '') {
            $class .= ' ' . trim($extraClass);
        }

        $html = '<div class="' . ap_esc_attr($class) . '" role="status" data-empty-kind="' . ap_esc_attr($kind) . '">';
        if ($title !== '') {
            $html .= '<p class="ap-analytics-empty-title"><strong>' . ap_esc_html($title) . '</strong></p>';
        }
        $html .= '<p class="ap-analytics-empty-message">' . ap_esc_html($message) . '</p>';
        if ($showLink) {
            $html .= '<p class="ap-analytics-empty-action">'
                . '<a href="#ap-analytics-settings">Open Analytics settings</a>'
                . '</p>';
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * Attribution tables for the Analytics screen (SPEC D12).
     *
     * Four breakdowns (Value, Hits, Uniques), Source x Landing Page, the short
     * link leaderboard, and top referrer hosts. Text cells are escaped. Hit
     * and unique counts are integers.
     *
     * @param array<string, mixed> $report Payload from {@see getReport()}.
     */
    public static function renderAttributionTables(array $report): string
    {
        $breakdowns = [];
        if (isset($report['breakdowns']) && is_array($report['breakdowns'])) {
            $breakdowns = $report['breakdowns'];
        }
        $valueColumns = self::attributionValueColumns();

        $html = '<div class="ap-analytics-attribution">';
        $html .= '<div class="ap-analytics-grid ap-analytics-breakdowns">';
        $html .= self::renderMetricSection(
            'Source',
            'ap-analytics-sources-title',
            $valueColumns,
            self::metricRows($breakdowns['sources'] ?? null)
        );
        $html .= self::renderMetricSection(
            'Medium',
            'ap-analytics-mediums-title',
            $valueColumns,
            self::metricRows($breakdowns['mediums'] ?? null)
        );
        $html .= self::renderMetricSection(
            'Campaign',
            'ap-analytics-campaigns-title',
            $valueColumns,
            self::metricRows($breakdowns['campaigns'] ?? null)
        );
        $html .= self::renderMetricSection(
            'Content',
            'ap-analytics-contents-title',
            $valueColumns,
            self::metricRows($breakdowns['contents'] ?? null)
        );
        $html .= '</div>';
        $html .= self::renderMetricSection(
            'Source x Landing Page',
            'ap-analytics-landing-title',
            [
                ['key' => 'source', 'label' => 'Source', 'int' => false],
                ['key' => 'path', 'label' => 'Landing page', 'int' => false],
                ['key' => 'hits', 'label' => 'Hits', 'int' => true],
                ['key' => 'uniques', 'label' => 'Uniques', 'int' => true],
            ],
            self::metricRows($report['source_landing'] ?? null)
        );
        $html .= self::renderMetricSection(
            'Short link leaderboard',
            'ap-analytics-leaderboard-title',
            [
                ['key' => 'slug', 'label' => 'Slug', 'int' => false],
                ['key' => 'hits', 'label' => 'Hits', 'int' => true],
                ['key' => 'uniques', 'label' => 'Uniques', 'int' => true],
            ],
            self::metricRows($report['short_links'] ?? null)
        );
        $html .= self::renderMetricSection(
            'Top referrer hosts',
            'ap-analytics-referrer-hosts-title',
            [
                ['key' => 'referrer_host', 'label' => 'Host', 'int' => false],
                ['key' => 'hits', 'label' => 'Hits', 'int' => true],
                ['key' => 'uniques', 'label' => 'Uniques', 'int' => true],
            ],
            self::metricRows($report['top_referrer_hosts'] ?? null)
        );
        $html .= '</div>';

        return $html;
    }

    /**
     * @return list<array{key: string, label: string, int: bool}>
     */
    private static function attributionValueColumns(): array
    {
        return [
            ['key' => 'value', 'label' => 'Value', 'int' => false],
            ['key' => 'hits', 'label' => 'Hits', 'int' => true],
            ['key' => 'uniques', 'label' => 'Uniques', 'int' => true],
        ];
    }

    /**
     * @param list<array{key: string, label: string, int: bool}> $columns
     * @param list<array<string, mixed>>                         $rows
     */
    private static function renderMetricSection(
        string $heading,
        string $headingId,
        array $columns,
        array $rows
    ): string {
        $html = '<section class="ap-metabox ap-analytics-widget" aria-labelledby="'
            . ap_esc_attr($headingId) . '">';
        $html .= '<h2 id="' . ap_esc_attr($headingId) . '" class="ap-metabox-title">'
            . ap_esc_html($heading) . '</h2>';
        $html .= '<div class="ap-metabox-body"><div class="ap-table-scroll">';
        $html .= '<table class="ap-table ap-analytics-table"><thead><tr>';
        foreach ($columns as $column) {
            $class = !empty($column['int']) ? ' class="ap-num"' : '';
            $html .= '<th scope="col"' . $class . '>' . ap_esc_html($column['label']) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        if ($rows === []) {
            $html .= '<tr><td colspan="' . count($columns) . '">'
                . ap_esc_html('No data in this range.') . '</td></tr>';
        } else {
            foreach ($rows as $row) {
                $html .= '<tr>';
                foreach ($columns as $column) {
                    $html .= self::metricCell($row, $column);
                }
                $html .= '</tr>';
            }
        }
        $html .= '</tbody></table></div></div></section>';

        return $html;
    }

    /**
     * @param array<string, mixed>                             $row
     * @param array{key: string, label: string, int: bool}    $column
     */
    private static function metricCell(array $row, array $column): string
    {
        $key = $column['key'];
        if (!empty($column['int'])) {
            return '<td class="ap-num">' . (int) ($row[$key] ?? 0) . '</td>';
        }
        $raw = trim((string) ($row[$key] ?? ''));
        $shown = self::truncateLabel($raw, 72);

        return '<td><span class="ap-analytics-label" title="' . ap_esc_attr($raw) . '">'
            . ap_esc_html($shown) . '</span></td>';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function metricRows(mixed $rows): array
    {
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * Accept a real YYYY-MM-DD day, or null when the value is not one.
     */
    private static function normalizeDay(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $ts = strtotime($value . ' 00:00:00');
        if ($ts === false || date('Y-m-d', $ts) !== $value) {
            return null;
        }

        return $value;
    }

    /**
     * Inclusive calendar-day count from $from through $to (both YYYY-MM-DD).
     */
    private static function inclusiveDayCount(string $from, string $to): int
    {
        $cursor = strtotime($from . ' 00:00:00');
        $end = strtotime($to . ' 00:00:00');
        if ($cursor === false || $end === false || $end < $cursor) {
            return 1;
        }
        $span = 1;
        $guard = 0;
        while ($cursor < $end && $guard < 3660) {
            $next = strtotime('+1 day', $cursor);
            if ($next === false || $next <= $cursor) {
                break;
            }
            $cursor = $next;
            $span++;
            $guard++;
        }

        return $span;
    }
}
