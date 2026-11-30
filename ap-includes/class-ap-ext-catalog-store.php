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
    public const TTL_SECONDS = 43200;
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

        $catalogRes = self::doFetch(AP_Ext_Http::CATALOG_URL, self::MAX_CATALOG_BYTES, $transport);
        if (!$catalogRes['ok']) {
            return self::failOrStale($defaultResult, $validCache ? $cacheParsed : null, $cached, $catalogRes['error']);
        }

        $sigRes = self::doFetch(AP_Ext_Http::CATALOG_SIG_URL, self::MAX_SIG_BYTES, $transport);
        if (!$sigRes['ok']) {
            return self::failOrStale($defaultResult, $validCache ? $cacheParsed : null, $cached, $sigRes['error']);
        }

        $parsed = AP_Ext_Catalog::parse($catalogRes['body'], $sigRes['body'], $pubKeyB64);
        if (!$parsed['ok']) {
            return self::failOrStale($defaultResult, $validCache ? $cacheParsed : null, $cached, $parsed['error']);
        }

        AP_Options::update(self::OPTION, [
            'fetched_at' => $now,
            'body' => $catalogRes['body'],
            'minisig' => $sigRes['body'],
        ], $db, 'no');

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
     * @return array{ok: bool, body: string, error: string}
     */
    private static function doFetch(string $url, int $maxBytes, ?callable $transport): array
    {
        $response = $transport !== null ? $transport($url, []) : AP_Ext_Http::get($url);
        if (!isset($response['status']) || $response['status'] === 0) {
            return ['ok' => false, 'body' => '', 'error' => 'network'];
        }
        if ($response['status'] === 404) {
            return ['ok' => false, 'body' => '', 'error' => 'http_404'];
        }
        if (strlen($response['body']) > $maxBytes) {
            return ['ok' => false, 'body' => '', 'error' => 'too_large'];
        }

        return ['ok' => true, 'body' => $response['body'], 'error' => ''];
    }

    /**
     * @param array{ok: bool, error: string, stale: bool, too_old: bool, from_cache: bool, fetched_at: int, generated_at: string, plugins: list, themes: list, skipped: int} $default
     * @return array{ok: bool, error: string, stale: bool, too_old: bool, from_cache: bool, fetched_at: int, generated_at: string, plugins: list, themes: list, skipped: int}
     */
    private static function failOrStale(array $default, ?array $cacheParsed, mixed $cached, string $errorCode): array
    {
        if ($cacheParsed !== null && is_array($cached)) {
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
            ]);
        }

        return array_merge($default, ['error' => $errorCode]);
    }
}
