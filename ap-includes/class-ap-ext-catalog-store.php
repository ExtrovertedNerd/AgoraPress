<?php

/**
 * Extension catalog fetch and cache store.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Ext_Catalog_Store
{
    public const OPTION = 'ext_catalog_cache';
    public const HIGH_WATER_OPTION = 'ext_catalog_high_water';
    public const TTL_SECONDS = 43200;
    public const MAX_STALE_SECONDS = 604800;
    public const BACKOFF_SECONDS = 600;
    public const ATTEMPT_OPTION = 'ext_catalog_last_attempt';
    private const MAX_CATALOG_BYTES = 1048576;
    private const MAX_SIG_BYTES = 4096;

    /**
     * @return array{ok: bool, error: string, stale: bool, too_old: bool, from_cache: bool, fetched_at: int, generated_at: string, plugins: list, themes: list, skipped: int}
     */
    public static function load(
        ?AP_DB $db = null,
        bool $force = false,
        ?callable $transport = null,
        ?int $now = null,
        ?string $pubKeyB64 = null
    ): array {
        $now ??= time();
        $defaultResult = [
            'ok' => false,
            'error' => '',
            'stale' => false,
            'too_old' => false,
            'from_cache' => false,
            'fetched_at' => 0,
            'generated_at' => '',
            'plugins' => [],
            'themes' => [],
            'skipped' => 0,
        ];

        $cached = AP_Options::get(self::OPTION, false, $db);
        $validCache = false;
        $cacheParsed = [];
        if (
            is_array($cached) && isset($cached['fetched_at'], $cached['body'], $cached['minisig'])
            && is_int($cached['fetched_at']) && is_string($cached['body']) && is_string($cached['minisig'])
        ) {
            $parsed = AP_Ext_Catalog::parse($cached['body'], $cached['minisig'], $pubKeyB64);
            if ($parsed['ok']) {
                $validCache = true;
                $cacheParsed = $parsed;
                if (!$force && ($now - $cached['fetched_at']) < self::TTL_SECONDS && $now >= $cached['fetched_at']) {
                    return array_merge($defaultResult, [
                        'ok' => true,
                        'from_cache' => true,
                        'fetched_at' => $cached['fetched_at'],
                        'generated_at' => $parsed['generated_at'],
                        'plugins' => $parsed['plugins'],
                        'themes' => $parsed['themes'],
                        'skipped' => $parsed['skipped'],
                    ]);
                }
            }
        }

        if (!$force) {
            $attempt = AP_Options::get(self::ATTEMPT_OPTION, false, $db);
            if (is_array($attempt) && isset($attempt['at'], $attempt['error']) && is_int($attempt['at'])) {
                if ($now >= $attempt['at'] && ($now - $attempt['at']) < self::BACKOFF_SECONDS) {
                    return self::failOrStale(
                        $defaultResult,
                        $validCache ? $cacheParsed : null,
                        $cached,
                        $attempt['error'],
                        $now
                    );
                }
            }
        }

        $catalogRes = self::doFetch(AP_Ext_Http::CATALOG_URL, self::MAX_CATALOG_BYTES, $transport);
        if (!$catalogRes['ok']) {
            AP_Options::update(self::ATTEMPT_OPTION, ['at' => $now, 'error' => $catalogRes['error']], $db, 'no');
            return self::failOrStale(
                $defaultResult,
                $validCache ? $cacheParsed : null,
                $cached,
                $catalogRes['error'],
                $now
            );
        }

        $sigRes = self::doFetch(AP_Ext_Http::CATALOG_SIG_URL, self::MAX_SIG_BYTES, $transport);
        if (!$sigRes['ok']) {
            AP_Options::update(self::ATTEMPT_OPTION, ['at' => $now, 'error' => $sigRes['error']], $db, 'no');
            return self::failOrStale(
                $defaultResult,
                $validCache ? $cacheParsed : null,
                $cached,
                $sigRes['error'],
                $now
            );
        }

        $parsed = AP_Ext_Catalog::parse($catalogRes['body'], $sigRes['body'], $pubKeyB64);
        if (!$parsed['ok']) {
            AP_Options::update(self::ATTEMPT_OPTION, ['at' => $now, 'error' => $parsed['error']], $db, 'no');
            return self::failOrStale(
                $defaultResult,
                $validCache ? $cacheParsed : null,
                $cached,
                $parsed['error'],
                $now
            );
        }

        $digest = hash('sha256', $catalogRes['body']);
        $mark = AP_Options::get(self::HIGH_WATER_OPTION, false, $db);
        $hasMark = is_array($mark) && isset($mark['generated_at'], $mark['sha256'])
            && is_string($mark['generated_at']) && is_string($mark['sha256']);
        $cmp = $hasMark ? strcmp($parsed['generated_at'], $mark['generated_at']) : 1;

        if ($hasMark && ($cmp < 0 || ($cmp === 0 && !hash_equals($mark['sha256'], $digest)))) {
            AP_Options::update(self::ATTEMPT_OPTION, ['at' => $now, 'error' => 'catalog_rollback'], $db, 'no');
            return self::failOrStale(
                $defaultResult,
                $validCache ? $cacheParsed : null,
                $cached,
                'catalog_rollback',
                $now
            );
        }

        AP_Options::update(self::OPTION, [
            'fetched_at' => $now,
            'body' => $catalogRes['body'],
            'minisig' => $sigRes['body'],
        ], $db, 'no');

        if (!$hasMark || $cmp > 0) {
            AP_Options::update(
                self::HIGH_WATER_OPTION,
                ['generated_at' => $parsed['generated_at'], 'sha256' => $digest],
                $db,
                'no'
            );
        }

        AP_Options::delete(self::ATTEMPT_OPTION, $db);

        return array_merge($defaultResult, [
            'ok' => true,
            'from_cache' => false,
            'fetched_at' => $now,
            'generated_at' => $parsed['generated_at'],
            'plugins' => $parsed['plugins'],
            'themes' => $parsed['themes'],
            'skipped' => $parsed['skipped'],
        ]);
    }

    /**
     * Read and verify the cached catalog without making any outbound HTTP call.
     *
     * @return array{ok: bool, error: string, stale: bool, too_old: bool, from_cache: bool, fetched_at: int, generated_at: string, plugins: list, themes: list, skipped: int}
     */
    public static function loadCached(
        ?AP_DB $db = null,
        ?int $now = null,
        ?string $pubKeyB64 = null
    ): array {
        $now ??= time();
        $defaultResult = [
            'ok' => false,
            'error' => 'no_cache',
            'stale' => false,
            'too_old' => false,
            'from_cache' => false,
            'fetched_at' => 0,
            'generated_at' => '',
            'plugins' => [],
            'themes' => [],
            'skipped' => 0,
        ];

        if (!class_exists('AP_Options', false)) {
            return $defaultResult;
        }

        $cached = AP_Options::get(self::OPTION, false, $db);
        if (
            !is_array($cached)
            || !isset($cached['fetched_at'], $cached['body'], $cached['minisig'])
            || !is_int($cached['fetched_at'])
            || !is_string($cached['body'])
            || !is_string($cached['minisig'])
        ) {
            return $defaultResult;
        }

        $parsed = AP_Ext_Catalog::parse($cached['body'], $cached['minisig'], $pubKeyB64);
        if (!$parsed['ok']) {
            return array_merge($defaultResult, ['error' => $parsed['error']]);
        }

        $age = $now - $cached['fetched_at'];
        $stale = $age >= self::TTL_SECONDS || $age < 0;
        $tooOld = $age > self::MAX_STALE_SECONDS;

        return array_merge($defaultResult, [
            'ok' => true,
            'error' => '',
            'stale' => $stale,
            'too_old' => $tooOld,
            'from_cache' => true,
            'fetched_at' => $cached['fetched_at'],
            'generated_at' => $parsed['generated_at'],
            'plugins' => $parsed['plugins'],
            'themes' => $parsed['themes'],
            'skipped' => $parsed['skipped'],
        ]);
    }

    /**
     * Bypass the 12-hour TTL. A failed attempt still inside the backoff window
     * makes no HTTP call and leaves the cache and last-attempt option unchanged.
     *
     * @return array{ok: bool, error: string, stale: bool, too_old: bool, from_cache: bool, fetched_at: int, generated_at: string, plugins: list, themes: list, skipped: int}
     */
    public static function refresh(
        ?AP_DB $db = null,
        ?callable $transport = null,
        ?int $now = null,
        ?string $pubKeyB64 = null
    ): array {
        $now ??= time();
        if (self::backoffApplies($db, $now)) {
            return self::backoffResult($db, $now, $pubKeyB64);
        }

        return self::load($db, true, $transport, $now, $pubKeyB64);
    }

    private static function backoffApplies(?AP_DB $db, int $now): bool
    {
        $attempt = AP_Options::get(self::ATTEMPT_OPTION, false, $db);
        if (!is_array($attempt) || !isset($attempt['at'], $attempt['error']) || !is_int($attempt['at'])) {
            return false;
        }

        return $now >= $attempt['at'] && ($now - $attempt['at']) < self::BACKOFF_SECONDS;
    }

    /**
     * @return array{ok: bool, error: string, stale: bool, too_old: bool, from_cache: bool, fetched_at: int, generated_at: string, plugins: list, themes: list, skipped: int}
     */
    private static function backoffResult(?AP_DB $db, int $now, ?string $pubKeyB64): array
    {
        $defaultResult = [
            'ok' => false,
            'error' => '',
            'stale' => false,
            'too_old' => false,
            'from_cache' => false,
            'fetched_at' => 0,
            'generated_at' => '',
            'plugins' => [],
            'themes' => [],
            'skipped' => 0,
        ];
        $cached = AP_Options::get(self::OPTION, false, $db);
        $cacheParsed = null;
        if (
            is_array($cached) && isset($cached['fetched_at'], $cached['body'], $cached['minisig'])
            && is_int($cached['fetched_at']) && is_string($cached['body']) && is_string($cached['minisig'])
        ) {
            $parsed = AP_Ext_Catalog::parse($cached['body'], $cached['minisig'], $pubKeyB64);
            if ($parsed['ok']) {
                $cacheParsed = $parsed;
            }
        }

        return self::failOrStale($defaultResult, $cacheParsed, $cached, 'backoff', $now);
    }

    /**
     * @return array{ok: bool, body: string, error: string}
     */
    private static function doFetch(string $url, int $maxBytes, ?callable $transport): array
    {
        $response = AP_Ext_Http::get($url, $maxBytes, $transport);
        if (!$response['ok']) {
            return ['ok' => false, 'body' => '', 'error' => $response['error']];
        }

        return ['ok' => true, 'body' => $response['body'], 'error' => ''];
    }

    /**
     * @param array{ok: bool, error: string, stale: bool, too_old: bool, from_cache: bool, fetched_at: int, generated_at: string, plugins: list, themes: list, skipped: int} $default
     * @return array{ok: bool, error: string, stale: bool, too_old: bool, from_cache: bool, fetched_at: int, generated_at: string, plugins: list, themes: list, skipped: int}
     */
    private static function failOrStale(
        array $default,
        ?array $cacheParsed,
        mixed $cached,
        string $errorCode,
        int $now
    ): array {
        if ($cacheParsed !== null && is_array($cached)) {
            $age = $now - $cached['fetched_at'];
            $tooOld = $age < 0 || $age > self::MAX_STALE_SECONDS;
            return array_merge($default, [
                'generated_at' => $cacheParsed['generated_at'],
                'plugins' => $cacheParsed['plugins'],
                'themes' => $cacheParsed['themes'],
                'skipped' => $cacheParsed['skipped'],
                'ok' => true,
                'from_cache' => true,
                'stale' => true,
                'fetched_at' => $cached['fetched_at'],
                'error' => $errorCode,
                'too_old' => $tooOld,
            ]);
        }

        return array_merge($default, ['error' => $errorCode]);
    }
}
