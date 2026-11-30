<?php

/**
 * Locked-down HTTPS GET for the extension catalog: allowlisted URLs only, timeout, size cap.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Ext_Http
{
    public const ALLOWED_HOST = 'raw.githubusercontent.com';
    public const ALLOWED_PATH_PREFIX = '/ExtrovertedNerd/AgoraPress-Extensions/';
    public const CATALOG_URL = 'https://raw.githubusercontent.com/ExtrovertedNerd/'
        . 'AgoraPress-Extensions/master/catalog.json';
    public const CATALOG_SIG_URL = 'https://raw.githubusercontent.com/ExtrovertedNerd/'
        . 'AgoraPress-Extensions/master/catalog.json.minisig';
    public const TIMEOUT_SECONDS = 8;
    public const CONNECT_TIMEOUT_SECONDS = 5;

    /**
     * @return string User agent string.
     */
    public static function userAgent(): string
    {
        $version = defined('AP_VERSION') ? AP_VERSION : 'dev';
        return 'AgoraPress/' . $version . ' (ExtCatalog; no-site-id)';
    }

    /**
     * @param string $url URL to validate.
     * @return bool True if allowed.
     */
    public static function urlAllowed(string $url): bool
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        if (($parts['scheme'] ?? null) !== 'https') {
            return false;
        }
        if (($parts['host'] ?? null) !== self::ALLOWED_HOST) {
            return false;
        }
        if (
            isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || isset($parts['query']) || isset($parts['fragment'])
        ) {
            return false;
        }

        $path = $parts['path'] ?? '';
        if (!str_starts_with($path, self::ALLOWED_PATH_PREFIX)) {
            return false;
        }
        if (strpos($path, '..') !== false) {
            return false;
        }
        if (preg_match('#\A[A-Za-z0-9._/-]+\z#', $path) !== 1) {
            return false;
        }

        return true;
    }

    /**
     * @param string $url URL to fetch.
     * @param int $maxBytes Maximum response size.
     * @param ?callable $transport Custom transport callback.
     * @param int $timeout Request timeout in seconds.
     * @return array{ok: bool, status: int, body: string, error: string}
     */
    public static function get(
        string $url,
        int $maxBytes,
        ?callable $transport = null,
        int $timeout = self::TIMEOUT_SECONDS
    ): array {
        if (!self::urlAllowed($url)) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'url_not_allowed'];
        }

        if ($transport === null) {
            $transport = [self::class, 'curlTransport'];
        }

        $opts = [
            'timeout' => $timeout,
            'connect_timeout' => 5,
            'max_bytes' => $maxBytes,
            'user_agent' => self::userAgent(),
        ];

        $result = $transport($url, $opts);

        if (($result['error'] ?? '') === 'too_large' || strlen($result['body'] ?? '') > $maxBytes) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'too_large'];
        }

        if (!empty($result['error']) || ($result['status'] ?? 0) === 0) {
            return ['ok' => false, 'status' => $result['status'] ?? 0, 'body' => '', 'error' => 'network'];
        }

        if (($result['status'] ?? 0) !== 200) {
            return [
                'ok' => false,
                'status' => $result['status'],
                'body' => '',
                'error' => 'http_' . $result['status'],
            ];
        }

        return ['ok' => true, 'status' => 200, 'body' => $result['body'], 'error' => ''];
    }

    /**
     * @param string $url URL to fetch.
     * @param array $opts Options including timeout, connect_timeout, max_bytes, user_agent.
     * @return array{status: int, body: string, error: string}
     */
    public static function curlTransport(string $url, array $opts): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'curl missing'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'curl missing'];
        }

        $body = '';
        $maxBytes = $opts['max_bytes'] ?? 0;
        $overflow = false;

        $protocols = defined('CURLOPT_PROTOCOLS_STR')
            ? [CURLOPT_PROTOCOLS_STR => 'https']
            : [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];

        curl_setopt_array($ch, $protocols + [
            CURLOPT_HTTPGET => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $opts['timeout'],
            CURLOPT_CONNECTTIMEOUT => $opts['connect_timeout'],
            CURLOPT_USERAGENT => $opts['user_agent'],
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER => ['Accept: */*'],
            CURLOPT_WRITEFUNCTION => static function (
                $curl,
                $data
            ) use (
                &$body,
                &$overflow,
                $maxBytes
            ): int {
                if (strlen($body . $data) > $maxBytes) {
                    $overflow = true;
                    return 0;
                }
                $body .= $data;
                return strlen($data);
            },
            CURLOPT_RETURNTRANSFER => true,
        ]);

        curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($overflow) {
            return ['status' => 0, 'body' => '', 'error' => 'too_large'];
        }

        return ['status' => $status, 'body' => $body, 'error' => $error];
    }
}
