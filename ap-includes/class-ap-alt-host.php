<?php

/**
 * Alternate request hosts for one install on clearnet, Tor, and I2P.
 *
 * The saved `alternate_hosts` option is the only trust root. A request is
 * alternate only when its plain Host header equals a saved key. The scheme
 * and host in generated URLs always come from that saved entry. Nothing here
 * writes options or reflects the request host.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

/**
 * Allowlisted alternate hosts, resolved at request time.
 */
class AP_Alt_Host
{
    public const OPTION = 'alternate_hosts';

    private const MAX_LINES = 20;

    private const MAX_LINE_LENGTH = 255;

    private const MAX_BYTES = 4096;

    private const MAX_HOST_LENGTH = 253;

    /** @var list<array{key: string, scheme: string, target: string}>|null */
    private static ?array $entries = null;

    private static bool $matchReady = false;

    /** @var array{key: string, scheme: string, target: string}|null */
    private static ?array $matched = null;

    private static string $matchedHost = '';

    private static int $storedDepth = 0;

    /** Host of the stored home base. Null until read. */
    private static ?string $homeHost = null;

    /**
     * Parse stored text into entries. Malformed lines are skipped.
     *
     * Each entry holds the key host, the scheme, and the target host.
     *
     * @return list<array{key: string, scheme: string, target: string}>
     */
    public static function parse(string $raw): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $raw);
        if ($text === '') {
            return [];
        }

        $entries = [];
        $seen = [];
        foreach (explode("\n", $text) as $line) {
            $entry = self::entryFromLine($line);
            if ($entry === null || isset($seen[$entry['key']])) {
                continue;
            }
            $seen[$entry['key']] = true;
            $entries[] = $entry;
        }

        return $entries;
    }

    /**
     * Normalise a list for save.
     *
     * Null keeps the stored value. A valid list is returned lowercase, one
     * bare URL or `key=target` per line, with no trailing newline. Invalid
     * input throws and the message names the 1-based line only.
     *
     * @throws InvalidArgumentException When the list is not allowed.
     */
    public static function sanitizeList(mixed $raw): string
    {
        if ($raw === null) {
            return self::readOption(self::OPTION, self::resolveDb(null));
        }

        $text = self::coerceText($raw);
        $normalized = str_replace("\r\n", "\n", $text);
        if (str_contains($normalized, "\r")) {
            $pos = strpos($normalized, "\r");
            $line = $pos === false ? 1 : substr_count(substr($normalized, 0, $pos), "\n") + 1;
            self::reject($line);
        }
        if (strlen($text) > self::MAX_BYTES) {
            $cut = substr($normalized, 0, self::MAX_BYTES);
            self::reject(substr_count($cut, "\n") + 1);
        }

        $blocked = self::clearnetHosts();
        $lines = $normalized === '' ? [] : explode("\n", $normalized);
        $out = [];
        $seenKey = [];
        $seenTarget = [];
        $kept = 0;
        foreach ($lines as $index => $line) {
            $lineNo = $index + 1;
            if (strlen($line) > self::MAX_LINE_LENGTH) {
                self::reject($lineNo);
            }
            if ($line === '') {
                continue;
            }
            $kept++;
            if ($kept > self::MAX_LINES) {
                self::reject($lineNo);
            }
            $entry = self::entryFromLine($line);
            if ($entry === null) {
                self::reject($lineNo);
            }
            if (isset($seenKey[$entry['key']]) || isset($seenTarget[$entry['target']])) {
                self::reject($lineNo);
            }
            if (isset($blocked[$entry['key']]) || isset($blocked[$entry['target']])) {
                self::reject($lineNo);
            }
            $seenKey[$entry['key']] = true;
            $seenTarget[$entry['target']] = true;
            $out[] = self::formatEntry($entry);
        }

        return implode("\n", $out);
    }

    /**
     * Lowercased bare Host header, or an empty string when it is not a plain host.
     *
     * Only `$_SERVER['HTTP_HOST']` is read. The value must be at most 253
     * characters and contain only letters, digits, dots, and hyphens, with no port.
     */
    public static function requestHost(): string
    {
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if (!is_string($host)) {
            return '';
        }
        $host = strtolower($host);
        if ($host === '' || strlen($host) > self::MAX_HOST_LENGTH) {
            return '';
        }
        if (preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return '';
        }

        return $host;
    }

    /**
     * Saved entry whose key equals the request host, or null.
     *
     * Exact match only. Returns null while a stored scope is open.
     *
     * @return array{key: string, scheme: string, target: string}|null
     */
    public static function match(?AP_DB $db = null): ?array
    {
        if (self::$storedDepth > 0) {
            return null;
        }

        $host = self::requestHost();
        if (self::$matchReady && self::$matchedHost === $host) {
            return self::$matched;
        }

        $entries = self::loadEntries($db);
        if ($entries === null) {
            return null;
        }

        $found = null;
        if ($host !== '') {
            foreach ($entries as $entry) {
                if ($entry['key'] === $host) {
                    $found = $entry;
                    break;
                }
            }
        }

        self::$matchReady = true;
        self::$matchedHost = $host;
        self::$matched = $found;

        return $found;
    }

    /**
     * Replace the scheme and host of a stored base with the saved entry.
     *
     * The path of `$storedBase` is kept. With no match, or when `$storedBase`
     * has no scheme and host, the string is returned unchanged. Calling this
     * on its own result yields the same string. The scheme is the saved scheme.
     */
    public static function applyToBase(string $storedBase, ?AP_DB $db = null): string
    {
        $entry = self::match($db);
        if ($entry === null) {
            return $storedBase;
        }

        $parts = parse_url($storedBase);
        if (!is_array($parts) || !self::hasSchemeAndHost($parts)) {
            return $storedBase;
        }

        $path = '';
        if (isset($parts['path']) && is_string($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/') {
            $path = str_starts_with($parts['path'], '/') ? $parts['path'] : '/' . $parts['path'];
        }

        return $entry['scheme'] . '://' . $entry['target'] . $path;
    }

    /**
     * Rewrite a URL when its host is the stored home host.
     *
     * Any other host, including one that is already alternate, is unchanged.
     */
    public static function applyToUrl(string $url, ?AP_DB $db = null): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['host']) || !is_string($parts['host']) || $parts['host'] === '') {
            return $url;
        }

        $home = self::storedHomeHost($db);
        if ($home === '' || strtolower($parts['host']) !== $home) {
            return $url;
        }

        return self::applyToBase($url, $db);
    }

    /**
     * Run `$fn` with the resolver off.
     *
     * The depth counter is closed in a finally block, so an exception cannot
     * leave the resolver off.
     *
     * @param callable(): mixed $fn
     */
    public static function runStored(callable $fn): mixed
    {
        self::$storedDepth++;
        try {
            return $fn();
        } finally {
            if (self::$storedDepth > 0) {
                self::$storedDepth--;
            }
        }
    }

    /**
     * Whether the current request host is an allowlisted alternate host.
     */
    public static function active(?AP_DB $db = null): bool
    {
        return self::$storedDepth < 1 && self::match($db) !== null;
    }

    /**
     * Clear the per-request list, match, and stored-home cache.
     */
    public static function reset(): void
    {
        self::$entries = null;
        self::$matchReady = false;
        self::$matched = null;
        self::$matchedHost = '';
        self::$homeHost = null;
    }

    /**
     * @return array{key: string, scheme: string, target: string}|null
     */
    private static function entryFromLine(string $line): ?array
    {
        if ($line === '' || preg_match('/[\x00-\x1F\x7F\s]/', $line) === 1) {
            return null;
        }

        $line = strtolower($line);
        $key = null;
        $url = $line;
        $eq = strpos($line, '=');
        if ($eq !== false) {
            if ($eq === 0) {
                return null;
            }
            $key = substr($line, 0, $eq);
            $url = substr($line, $eq + 1);
        }

        $split = self::splitAbsoluteHost($url);
        if ($split === null || !self::isHost($split['target'])) {
            return null;
        }
        $scheme = $split['scheme'];
        $target = $split['target'];
        if ($key === null) {
            $key = $target;
        } elseif (!self::isHost($key)) {
            return null;
        }

        return [
            'key' => $key,
            'scheme' => $scheme,
            'target' => $target,
        ];
    }

    /**
     * Scheme and host from `http://host` or `https://host` with nothing else.
     *
     * @return array{scheme: string, target: string}|null
     */
    private static function splitAbsoluteHost(string $url): ?array
    {
        if (str_starts_with($url, 'https://')) {
            $scheme = 'https';
            $host = substr($url, 8);
        } elseif (str_starts_with($url, 'http://')) {
            $scheme = 'http';
            $host = substr($url, 7);
        } else {
            return null;
        }
        if ($host === '' || preg_match('/[\/?#@:]/', $host) === 1) {
            return null;
        }

        return ['scheme' => $scheme, 'target' => $host];
    }

    private static function isHost(string $host): bool
    {
        if ($host === '' || strlen($host) > self::MAX_HOST_LENGTH || !str_contains($host, '.')) {
            return false;
        }
        if (str_contains($host, '*') || str_contains($host, '[') || str_contains($host, ']')) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        foreach (explode('.', $host) as $label) {
            $length = strlen($label);
            if ($length < 1 || $length > 63) {
                return false;
            }
            if (str_starts_with($label, '-') || str_ends_with($label, '-')) {
                return false;
            }
            if (preg_match('/^[a-z0-9-]+$/', $label) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array{key: string, scheme: string, target: string} $entry
     */
    private static function formatEntry(array $entry): string
    {
        $url = $entry['scheme'] . '://' . $entry['target'];
        if ($entry['key'] === $entry['target']) {
            return $url;
        }

        return $entry['key'] . '=' . $url;
    }

    private static function coerceText(mixed $raw): string
    {
        if (is_string($raw)) {
            return $raw;
        }
        if (is_array($raw)) {
            $parts = [];
            foreach ($raw as $item) {
                if (is_scalar($item)) {
                    $parts[] = (string) $item;
                }
            }

            return implode("\n", $parts);
        }
        if (is_int($raw) || is_float($raw) || is_bool($raw)) {
            return (string) $raw;
        }

        self::reject(1);
    }

    /**
     * @return list<array{key: string, scheme: string, target: string}>|null
     */
    private static function loadEntries(?AP_DB $db): ?array
    {
        if (self::$entries !== null) {
            return self::$entries;
        }

        $resolved = self::resolveDb($db);
        if ($resolved === null) {
            return null;
        }

        self::$entries = self::parse(self::readOption(self::OPTION, $resolved));

        return self::$entries;
    }

    private static function storedHomeHost(?AP_DB $db): string
    {
        if (self::$homeHost !== null) {
            return self::$homeHost;
        }

        $resolved = self::resolveDb($db);
        if ($resolved === null) {
            return '';
        }

        $host = self::hostFromUrl(self::readOption('home', $resolved));
        if ($host === '') {
            $host = self::hostFromUrl(self::readOption('siteurl', $resolved));
        }
        self::$homeHost = $host;

        return $host;
    }

    /**
     * @return array<string, true>
     */
    private static function clearnetHosts(): array
    {
        $db = self::resolveDb(null);
        $hosts = [];
        if ($db === null) {
            return $hosts;
        }
        foreach (['home', 'siteurl'] as $name) {
            $host = self::hostFromUrl(self::readOption($name, $db));
            if ($host !== '') {
                $hosts[$host] = true;
            }
        }

        return $hosts;
    }

    private static function hostFromUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || !isset($parts['host']) || !is_string($parts['host'])) {
            return '';
        }

        return strtolower($parts['host']);
    }

    private static function readOption(string $name, ?AP_DB $db): string
    {
        if ($db === null) {
            return '';
        }

        try {
            $value = $db->getVar(
                'SELECT option_value FROM ' . $db->quoteIdentifier($db->table('options'))
                . ' WHERE option_name = ? LIMIT 1',
                [$name]
            );
        } catch (Throwable) {
            return '';
        }

        if ($value === null) {
            return '';
        }

        return is_string($value) ? $value : (string) $value;
    }

    private static function resolveDb(?AP_DB $db): ?AP_DB
    {
        if ($db instanceof AP_DB) {
            return $db;
        }
        if (isset($GLOBALS['apdb']) && $GLOBALS['apdb'] instanceof AP_DB) {
            return $GLOBALS['apdb'];
        }
        if (!function_exists('ap_db')) {
            return null;
        }

        try {
            return ap_db();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $parts
     */
    private static function hasSchemeAndHost(array $parts): bool
    {
        if (!isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        if (!is_string($parts['scheme']) || $parts['scheme'] === '') {
            return false;
        }

        return is_string($parts['host']) && $parts['host'] !== '';
    }

    /**
     * @return never
     */
    private static function reject(int $line): never
    {
        throw new InvalidArgumentException('Invalid alternate host on line ' . max(1, $line) . '.');
    }
}
