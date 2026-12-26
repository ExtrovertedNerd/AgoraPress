<?php

/**
 * Short vanity links (/go/<slug>) for analytics attribution.
 *
 * Each link stores a clean destination and optional UTM tags. A public
 * GET or HEAD to /go/<slug> records one analytics hit (when collection
 * is on and the visitor is not a bot, DNT, or an excluded admin) and
 * then 302-redirects to the destination unchanged. The shutdown recorder
 * does not also record /go/ paths.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

/**
 * CRUD and request handling for {prefix}analytics_links.
 */
class AP_Analytics_Links
{
    /** Column width of analytics_links.destination. */
    public const MAX_DESTINATION_LENGTH = 2048;

    /** Slug pattern: lowercase letters, digits, underscore, hyphen. Length 1–64. */
    public const MAX_SLUG_LENGTH = 64;

    /**
     * Location value from the latest short-link redirect in this process.
     *
     * CLI tests cannot read headers_list(). This mirrors the Location header
     * {@see maybeHandleRequest()} sends.
     */
    private static ?string $lastLocation = null;

    /**
     * Active and inactive links, ordered by slug.
     *
     * @return list<array{
     *     link_id: int,
     *     slug: string,
     *     destination: string,
     *     utm_source: string,
     *     utm_medium: string,
     *     utm_campaign: string,
     *     utm_content: string,
     *     is_active: int,
     *     created_at: string,
     *     updated_at: string
     * }>
     */
    public static function listLinks(?AP_DB $db = null): array
    {
        $db = self::resolveDb($db);
        if ($db === null) {
            return [];
        }

        try {
            $table = $db->quoteIdentifier($db->table('analytics_links'));
            $rows = $db->getResults(
                'SELECT link_id, slug, destination, utm_source, utm_medium, utm_campaign,'
                . ' utm_content, is_active, created_at, updated_at FROM ' . $table
                . ' ORDER BY ' . $db->quoteIdentifier('slug') . ' ASC'
            );
        } catch (Throwable) {
            return [];
        }

        $links = [];
        foreach ($rows as $row) {
            if (!is_object($row)) {
                continue;
            }
            $links[] = self::linkFromRow($row);
        }

        return $links;
    }

    /**
     * One link by slug, including inactive rows. Null when missing or invalid.
     *
     * @return array{
     *     link_id: int,
     *     slug: string,
     *     destination: string,
     *     utm_source: string,
     *     utm_medium: string,
     *     utm_campaign: string,
     *     utm_content: string,
     *     is_active: int,
     *     created_at: string,
     *     updated_at: string
     * }|null
     */
    public static function getBySlug(string $slug, ?AP_DB $db = null): ?array
    {
        $slug = self::normalizeSlug($slug);
        if ($slug === '') {
            return null;
        }

        $db = self::resolveDb($db);
        if ($db === null) {
            return null;
        }

        try {
            $table = $db->quoteIdentifier($db->table('analytics_links'));
            $row = $db->getRow(
                'SELECT link_id, slug, destination, utm_source, utm_medium, utm_campaign,'
                . ' utm_content, is_active, created_at, updated_at FROM ' . $table
                . ' WHERE ' . $db->quoteIdentifier('slug') . ' = ? LIMIT 1',
                [$slug]
            );
        } catch (Throwable) {
            return null;
        }

        if (!is_object($row)) {
            return null;
        }

        return self::linkFromRow($row);
    }

    /**
     * Insert a link or update the row with the same slug.
     *
     * Slugs are lowercased and must match [a-z0-9_-]{1,64}. Destination is a
     * site path starting with "/" (not "//") or an absolute http(s) URL.
     * Optional utm_* tags are passed through {@see AP_Analytics::sanitizeUtmValue()}.
     *
     * @param array<string, mixed> $data slug, destination, optional utm_source,
     *                                    utm_medium, utm_campaign, utm_content, is_active.
     *
     * @return array{ok: bool, link_id: int, slug: string, error: string}
     */
    public static function saveLink(array $data, ?AP_DB $db = null): array
    {
        $slug = self::normalizeSlug($data['slug'] ?? '');
        if ($slug === '') {
            return self::saveResult(
                false,
                0,
                '',
                'Enter a slug using lowercase letters, digits, underscores, or hyphens (1-64 characters).'
            );
        }

        $destination = $data['destination'] ?? '';
        if (!is_string($destination) || !self::isValidDestination($destination)) {
            return self::saveResult(
                false,
                0,
                $slug,
                'Destination must be a site path starting with / or an absolute http(s) URL.'
            );
        }
        $destination = trim($destination);

        $db = self::resolveDb($db);
        if ($db === null) {
            return self::saveResult(false, 0, $slug, 'Could not save the short link.');
        }

        $existing = self::getBySlug($slug, $db);
        $tags = self::tagsForSave($data, $existing);
        $active = self::activeForSave($data, $existing);
        if ($active === null) {
            return self::saveResult(false, 0, $slug, 'Active must be yes or no.');
        }

        $now = self::nowLocal();

        try {
            if ($existing === null) {
                $ok = $db->insert('analytics_links', [
                    'slug' => $slug,
                    'destination' => $destination,
                    'utm_source' => $tags['utm_source'],
                    'utm_medium' => $tags['utm_medium'],
                    'utm_campaign' => $tags['utm_campaign'],
                    'utm_content' => $tags['utm_content'],
                    'is_active' => $active,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                if ($ok === false) {
                    return self::saveResult(false, 0, $slug, 'Could not save the short link.');
                }

                return self::saveResult(true, (int) $db->lastInsertId(), $slug, '');
            }

            $updated = $db->update('analytics_links', [
                'destination' => $destination,
                'utm_source' => $tags['utm_source'],
                'utm_medium' => $tags['utm_medium'],
                'utm_campaign' => $tags['utm_campaign'],
                'utm_content' => $tags['utm_content'],
                'is_active' => $active,
                'updated_at' => $now,
            ], [
                'link_id' => $existing['link_id'],
            ]);
            if ($updated === false) {
                return self::saveResult(false, 0, $slug, 'Could not save the short link.');
            }

            return self::saveResult(true, $existing['link_id'], $slug, '');
        } catch (Throwable) {
            return self::saveResult(false, 0, $slug, 'Could not save the short link.');
        }
    }

    /**
     * Delete a link by slug. False when the slug is invalid or missing.
     */
    public static function deleteLink(string $slug, ?AP_DB $db = null): bool
    {
        $slug = self::normalizeSlug($slug);
        if ($slug === '') {
            return false;
        }

        $db = self::resolveDb($db);
        if ($db === null) {
            return false;
        }

        try {
            $deleted = $db->delete('analytics_links', ['slug' => $slug]);
        } catch (Throwable) {
            return false;
        }

        return is_int($deleted) && $deleted > 0;
    }

    /**
     * Redirect GET/HEAD /go/<slug> when the slug is active.
     *
     * Unknown or inactive slugs return without a redirect. A known link logs
     * one analytics_hits row when collection is enabled and the visitor is
     * not a bot, DNT, a logged-in admin, or a HEAD request, then sends
     * `Location` with status 302. The destination string is not rewritten.
     *
     * Filter `ap_analytics_short_link_exit` (default true) lets tests skip exit.
     */
    public static function maybeHandleRequest(?AP_DB $db = null): void
    {
        try {
            $destination = self::resolveRedirect($db);
        } catch (Throwable) {
            return;
        }

        if ($destination === null) {
            return;
        }

        self::sendRedirect($destination);
    }

    /**
     * Location header value from the latest redirect, or null when none was sent.
     *
     * @internal CLI tests cannot observe headers_list().
     */
    public static function lastLocation(): ?string
    {
        return self::$lastLocation;
    }

    /**
     * Clear the per-process redirect marker (tests).
     *
     * @internal
     */
    public static function resetRequestState(): void
    {
        self::$lastLocation = null;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array{utm_source: string, utm_medium: string, utm_campaign: string, utm_content: string}
     */
    private static function tagsForSave(array $data, ?array $existing): array
    {
        $tags = [
            'utm_source' => '',
            'utm_medium' => '',
            'utm_campaign' => '',
            'utm_content' => '',
        ];
        foreach (array_keys($tags) as $key) {
            if (array_key_exists($key, $data)) {
                $tags[$key] = AP_Analytics::sanitizeUtmValue($data[$key]);
                continue;
            }
            if ($existing !== null) {
                $tags[$key] = (string) ($existing[$key] ?? '');
            }
        }

        return $tags;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $existing
     */
    private static function activeForSave(array $data, ?array $existing): ?int
    {
        if (!array_key_exists('is_active', $data)) {
            if ($existing !== null) {
                return (int) $existing['is_active'] === 1 ? 1 : 0;
            }

            return 1;
        }

        return self::normalizeActive($data['is_active']);
    }

    private static function normalizeActive(mixed $value): ?int
    {
        if ($value === true || $value === 1 || $value === '1') {
            return 1;
        }
        if ($value === false || $value === 0 || $value === '0') {
            return 0;
        }
        if (!is_string($value)) {
            return null;
        }

        $flag = strtolower(trim($value));
        if (in_array($flag, ['1', 'true', 'yes', 'on', 'active'], true)) {
            return 1;
        }
        if (in_array($flag, ['0', 'false', 'no', 'off', 'inactive'], true)) {
            return 0;
        }

        return null;
    }

    /**
     * Lowercase slug, or '' when it is not [a-z0-9_-] of length 1–64.
     */
    private static function normalizeSlug(mixed $value): string
    {
        if (!is_string($value)) {
            return '';
        }

        $value = strtolower(trim($value));
        $limit = self::MAX_SLUG_LENGTH;
        if (preg_match('/^[a-z0-9_-]{1,' . $limit . '}$/', $value) !== 1) {
            return '';
        }

        return $value;
    }

    /**
     * Site-relative path (single leading slash) or absolute http(s) URL.
     */
    private static function isValidDestination(string $destination): bool
    {
        $destination = trim($destination);
        if ($destination === '') {
            return false;
        }

        $length = function_exists('mb_strlen')
            ? mb_strlen($destination, 'UTF-8')
            : strlen($destination);
        if ($length > self::MAX_DESTINATION_LENGTH) {
            return false;
        }

        // Keep the Location header free of injection and raw whitespace.
        if (preg_match('/[\x00-\x20\x7F]/', $destination) === 1) {
            return false;
        }
        if (str_contains($destination, '\\')) {
            return false;
        }

        if (str_starts_with($destination, '/') && !str_starts_with($destination, '//')) {
            return true;
        }

        if (preg_match('#^https?://#i', $destination) !== 1) {
            return false;
        }

        $parts = parse_url($destination);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }
        $host = $parts['host'] ?? '';

        return is_string($host) && $host !== '';
    }

    /**
     * Destination to redirect to, or null when this request is not an active short link.
     * Logs the hit as a side effect when the visitor should be counted.
     */
    private static function resolveRedirect(?AP_DB $db): ?string
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== '' && $method !== 'GET' && $method !== 'HEAD') {
            return null;
        }

        $db = self::resolveDb($db);
        $path = self::currentRequestPath($db);
        if (preg_match('#^/go/([A-Za-z0-9_-]{1,64})$#', $path, $match) !== 1) {
            return null;
        }

        $slug = strtolower($match[1]);
        $link = self::getBySlug($slug, $db);
        if ($link === null || $link['is_active'] !== 1) {
            return null;
        }

        if (self::shouldLogVisit($db, $method)) {
            self::logRedirectHit($link, $db);
        }

        return $link['destination'];
    }

    private static function shouldLogVisit(?AP_DB $db, string $method): bool
    {
        if ($method === 'HEAD') {
            return false;
        }
        if (!AP_Analytics::isEnabled($db)) {
            return false;
        }
        if (self::isDoNotTrack()) {
            return false;
        }

        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        if (AP_Analytics::classifyUserAgent($ua) === AP_Analytics::UA_BOT) {
            return false;
        }

        $excludeAdmins = true;
        if (function_exists('ap_apply_filters')) {
            $excludeAdmins = (bool) ap_apply_filters('ap_analytics_exclude_admins', true, $db);
        }
        if ($excludeAdmins && self::currentUserIsAdmin($db)) {
            return false;
        }

        return true;
    }

    /**
     * @param array{
     *     link_id: int,
     *     slug: string,
     *     destination: string,
     *     utm_source: string,
     *     utm_medium: string,
     *     utm_campaign: string,
     *     utm_content: string,
     *     is_active: int,
     *     created_at: string,
     *     updated_at: string
     * } $link
     */
    private static function logRedirectHit(array $link, ?AP_DB $db): void
    {
        $requestUtms = AP_Analytics::utmFromQuery(self::currentRequestQuery());
        $tags = [
            'utm_source' => $link['utm_source'],
            'utm_medium' => $link['utm_medium'],
            'utm_campaign' => $link['utm_campaign'],
            'utm_content' => $link['utm_content'],
            'utm_term' => $requestUtms['utm_term'],
        ];
        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content'] as $key) {
            if ($requestUtms[$key] !== '') {
                $tags[$key] = $requestUtms[$key];
            }
        }

        $referrer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $hitTime = self::nowLocal();
        $day = substr($hitTime, 0, 10);

        AP_Analytics::recordHit([
            'path' => self::hitPathForDestination($link['destination'], $db),
            'object_id' => 0,
            'status_code' => 302,
            'referrer' => $referrer,
            'ua_class' => AP_Analytics::classifyUserAgent($ua),
            'is_admin' => self::currentUserIsAdmin($db) ? 1 : 0,
            'hit_time' => $hitTime,
            'utm_source' => $tags['utm_source'],
            'utm_medium' => $tags['utm_medium'],
            'utm_campaign' => $tags['utm_campaign'],
            'utm_content' => $tags['utm_content'],
            'utm_term' => $tags['utm_term'],
            'referrer_host' => AP_Analytics::referrerHost($referrer, self::siteHost($db)),
            'visitor_hash' => AP_Analytics::visitorHash(self::clientIp(), $ua, $day),
            'go_slug' => $link['slug'],
        ], $db);
    }

    /**
     * Stored hit path: site-relative when the destination is on this site,
     * otherwise the destination URL path. Query strings are dropped.
     */
    private static function hitPathForDestination(string $destination, ?AP_DB $db): string
    {
        $destination = trim($destination);
        if ($destination === '' || preg_match('#^https?://#i', $destination) !== 1) {
            return AP_Analytics::normalizePath($destination);
        }

        $parts = parse_url($destination);
        $path = '/';
        $destHost = '';
        if (is_array($parts)) {
            if (isset($parts['path']) && is_string($parts['path']) && $parts['path'] !== '') {
                $path = $parts['path'];
            }
            if (isset($parts['host']) && is_string($parts['host'])) {
                $destHost = $parts['host'];
            }
        }

        $siteHost = self::siteHost($db);
        $onSite = $destHost !== ''
            && $siteHost !== ''
            && AP_Analytics::referrerHost('http://' . $destHost . '/', $siteHost) === '';
        if ($onSite) {
            $path = self::stripHomePrefix($path, $db);
        }

        return AP_Analytics::normalizePath($path);
    }

    private static function sendRedirect(string $destination): void
    {
        self::$lastLocation = $destination;
        if (!headers_sent()) {
            header('Location: ' . $destination, true, 302);
        }

        $shouldExit = true;
        if (function_exists('ap_apply_filters')) {
            $shouldExit = (bool) ap_apply_filters('ap_analytics_short_link_exit', true);
        }
        if ($shouldExit) {
            exit;
        }
    }

    /**
     * Site-relative path with the home prefix removed, matching currentRequestPath().
     */
    private static function currentRequestPath(?AP_DB $db): string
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

        $path = self::stripHomePrefix($path, $db);

        return AP_Analytics::normalizePath($path !== '' ? $path : '/');
    }

    private static function stripHomePrefix(string $path, ?AP_DB $db): string
    {
        if ($path === '' || !function_exists('ap_resolve_home_base')) {
            return $path;
        }

        try {
            $home = (string) ap_resolve_home_base($db);
        } catch (Throwable) {
            return $path;
        }

        $homePath = (string) (parse_url($home, PHP_URL_PATH) ?: '');
        $homePath = rtrim($homePath, '/');
        if ($homePath !== '' && $homePath !== '/' && str_starts_with($path, $homePath)) {
            $path = substr($path, strlen($homePath)) ?: '/';
        }

        return $path;
    }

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

    private static function siteHost(?AP_DB $db): string
    {
        if (!function_exists('ap_home_url')) {
            return '';
        }

        try {
            $home = (string) ap_home_url('', $db);
        } catch (Throwable) {
            return '';
        }

        if ($home !== '' && !str_contains($home, '://')) {
            $home = 'http://' . ltrim($home, '/');
        }
        $host = parse_url($home, PHP_URL_HOST);

        return is_string($host) ? $host : '';
    }

    private static function clientIp(): string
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

    private static function isDoNotTrack(): bool
    {
        $dnt = $_SERVER['HTTP_DNT'] ?? null;
        if ($dnt === null || $dnt === '') {
            return false;
        }

        return (string) $dnt === '1';
    }

    private static function currentUserIsAdmin(?AP_DB $db): bool
    {
        if (function_exists('ap_current_user_can')) {
            try {
                return ap_current_user_can('manage_options', null, $db);
            } catch (Throwable) {
                return false;
            }
        }
        if (class_exists('AP_Roles', false)) {
            try {
                return AP_Roles::currentUserCan('manage_options', null, $db);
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

    /**
     * @return array{ok: bool, link_id: int, slug: string, error: string}
     */
    private static function saveResult(bool $ok, int $linkId, string $slug, string $error): array
    {
        return [
            'ok' => $ok,
            'link_id' => $linkId,
            'slug' => $slug,
            'error' => $error,
        ];
    }

    /**
     * @return array{
     *     link_id: int,
     *     slug: string,
     *     destination: string,
     *     utm_source: string,
     *     utm_medium: string,
     *     utm_campaign: string,
     *     utm_content: string,
     *     is_active: int,
     *     created_at: string,
     *     updated_at: string
     * }
     */
    private static function linkFromRow(object $row): array
    {
        return [
            'link_id' => (int) ($row->link_id ?? 0),
            'slug' => (string) ($row->slug ?? ''),
            'destination' => (string) ($row->destination ?? ''),
            'utm_source' => (string) ($row->utm_source ?? ''),
            'utm_medium' => (string) ($row->utm_medium ?? ''),
            'utm_campaign' => (string) ($row->utm_campaign ?? ''),
            'utm_content' => (string) ($row->utm_content ?? ''),
            'is_active' => (int) ($row->is_active ?? 0) === 1 ? 1 : 0,
            'created_at' => (string) ($row->created_at ?? ''),
            'updated_at' => (string) ($row->updated_at ?? ''),
        ];
    }

    private static function resolveDb(?AP_DB $db): ?AP_DB
    {
        if ($db instanceof AP_DB) {
            return $db;
        }
        if (isset($GLOBALS['apdb']) && $GLOBALS['apdb'] instanceof AP_DB) {
            return $GLOBALS['apdb'];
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

        return null;
    }
}
