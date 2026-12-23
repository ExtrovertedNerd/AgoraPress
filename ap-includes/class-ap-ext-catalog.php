<?php

/**
 * Extension catalog parsing and validation.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Ext_Catalog
{
    public const SCHEMA_VERSION = 1;
    public const MAX_ZIP_BYTES = 16777216;
    public const MIN_GENERATED_AT = '2026-11-28T23:19:27Z';

    private const VERSION_REGEX = '/\A\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?\z/';
    private const COMMENT_REGEX = '/\Acatalog\.json generated_at:(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z)\z/';
    private const TAG_REGEX = '/\A[a-z0-9][a-z0-9-]{0,31}\z/';
    private const MAX_TAGS = 16;

    /**
     * @return array{ok: bool, error: string, generated_at: string, plugins: array, themes: array, skipped: int}
     */
    public static function parse(
        string $json,
        string $minisig,
        ?string $publicKeyB64 = null
    ): array {
        $verify = AP_Minisign::verifyString($json, $minisig, $publicKeyB64, 1048576);
        if (! $verify['ok']) {
            return self::fail($verify['error']);
        }

        $comment = $verify['trusted_comment'];
        if (1 !== preg_match(self::COMMENT_REGEX, $comment, $m)) {
            return self::fail('wrong_signature_scope');
        }

        $object = json_decode($json);
        $data = json_decode($json, true);
        if (! ($object instanceof \stdClass) || ! is_array($data)) {
            return self::fail('bad_json');
        }

        if (($data['generated_at'] ?? null) !== $m[1]) {
            return self::fail('generated_at_mismatch');
        }

        if (strcmp($m[1], self::MIN_GENERATED_AT) < 0) {
            return self::fail('catalog_rollback');
        }

        if (($data['catalog_version'] ?? null) !== self::SCHEMA_VERSION) {
            return self::fail('unsupported_version');
        }

        $plugins = [];
        $themes = [];
        $skipped = 0;
        $seenSlugs = ['plugin' => [], 'theme' => []];

        foreach (['plugin', 'theme'] as $type) {
            $listKey = 'plugin' === $type ? 'plugins' : 'themes';
            $entries = $data[$listKey] ?? [];
            foreach ($entries as $entry) {
                if (! is_array($entry) || ! self::validEntry($entry, $type)) {
                    $skipped++;
                    continue;
                }
                $slug = $entry['slug'];
                if (isset($seenSlugs[$type][$slug])) {
                    $skipped++;
                    continue;
                }
                $seenSlugs[$type][$slug] = true;
                if ('plugin' === $type) {
                    $plugins[] = self::normalize($entry);
                } else {
                    $themes[] = self::normalize($entry);
                }
            }
        }

        return [
            'ok' => true,
            'error' => '',
            'generated_at' => $m[1],
            'plugins' => $plugins,
            'themes' => $themes,
            'skipped' => $skipped,
        ];
    }

    /**
     * @param array{ok: bool, error: string, generated_at: string, plugins: array, themes: array, skipped: int} $parsed
     */
    public static function find(array $parsed, string $type, string $slug): ?array
    {
        if ('plugin' === $type) {
            foreach ($parsed['plugins'] as $entry) {
                if ($entry['slug'] === $slug) {
                    return $entry;
                }
            }
        } elseif ('theme' === $type) {
            foreach ($parsed['themes'] as $entry) {
                if ($entry['slug'] === $slug) {
                    return $entry;
                }
            }
        }

        return null;
    }

    public static function validEntry(array $e, string $type): bool
    {
        $strKeys = [
            'slug', 'name', 'version', 'requires', 'type',
            'download_url', 'signature_url', 'sha256',
            'signature', 'signature_trusted_comment',
        ];
        foreach ($strKeys as $k) {
            if (! isset($e[$k]) || ! is_string($e[$k])) {
                return false;
            }
        }

        if (! isset($e['size']) || ! is_int($e['size']) || $e['size'] < 1 || $e['size'] > self::MAX_ZIP_BYTES) {
            return false;
        }

        if ($e['type'] !== $type) {
            return false;
        }

        if (1 !== preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/', $e['slug'])) {
            return false;
        }

        $nameLen = mb_strlen($e['name'], 'UTF-8');
        if ($nameLen < 1 || $nameLen > 100) {
            return false;
        }

        if (1 !== preg_match(self::VERSION_REGEX, $e['version'])) {
            return false;
        }

        if ('' !== $e['requires'] && 1 !== preg_match(self::VERSION_REGEX, $e['requires'])) {
            return false;
        }

        if (1 !== preg_match('/\A[a-f0-9]{64}\z/', $e['sha256'])) {
            return false;
        }

        if ('' === $e['signature']) {
            return false;
        }

        $zip = $e['slug'] . '-' . $e['version'] . '.zip';
        $dlUrl = $e['download_url'];
        if (! AP_Ext_Http::urlAllowed($dlUrl) || substr($dlUrl, -strlen('/' . $zip)) !== '/' . $zip) {
            return false;
        }

        $expectedSigUrl = $e['download_url'] . '.minisig';
        if ($e['signature_url'] !== $expectedSigUrl || ! AP_Ext_Http::urlAllowed($e['signature_url'])) {
            return false;
        }

        $expectedCommentStart = $zip . ' sha256:' . $e['sha256'];
        if (0 !== strpos($e['signature_trusted_comment'], $expectedCommentStart)) {
            return false;
        }

        // Optional tags and category never skip an entry. Invalid tag strings
        // are dropped by entryTags(); anything it keeps must be a tag slug.
        foreach (self::entryTags($e) as $tag) {
            if (1 !== preg_match(self::TAG_REGEX, $tag)) {
                return false;
            }
        }

        return true;
    }

    private static function normalize(array $e): array
    {
        $strKeys = [
            'slug', 'name', 'version', 'description', 'requires',
            'license', 'type', 'download_url', 'signature_url',
            'sha256', 'signature', 'signature_trusted_comment',
            'screenshot', 'screenshot_url',
        ];
        $out = [];
        foreach ($strKeys as $k) {
            $out[$k] = is_string($e[$k] ?? null) ? $e[$k] : '';
        }
        $out['size'] = is_int($e['size'] ?? null) ? $e['size'] : 0;
        $out['tags'] = self::entryTags($e);

        return $out;
    }

    /**
     * Optional tags in listed order, with a valid category slug folded in.
     *
     * A missing, empty, or non-array tags value is an empty list. Invalid tag
     * strings are dropped. At most 16 unique tags. Category is appended only
     * when it is a valid slug, is not already listed, and there is room.
     *
     * @param array<string, mixed> $e
     * @return list<string>
     */
    private static function entryTags(array $e): array
    {
        $tags = [];
        $raw = $e['tags'] ?? null;
        if (is_array($raw)) {
            foreach ($raw as $tag) {
                if (! is_string($tag) || 1 !== preg_match(self::TAG_REGEX, $tag) || in_array($tag, $tags, true)) {
                    continue;
                }
                $tags[] = $tag;
                if (count($tags) >= self::MAX_TAGS) {
                    break;
                }
            }
        }

        $category = $e['category'] ?? null;
        if (
            is_string($category)
            && 1 === preg_match(self::TAG_REGEX, $category)
            && ! in_array($category, $tags, true)
            && count($tags) < self::MAX_TAGS
        ) {
            $tags[] = $category;
        }

        return $tags;
    }

    /**
     * @return array{ok: bool, error: string, generated_at: string, plugins: array, themes: array, skipped: int}
     */
    private static function fail(string $error): array
    {
        return [
            'ok' => false,
            'error' => $error,
            'generated_at' => '',
            'plugins' => [],
            'themes' => [],
            'skipped' => 0,
        ];
    }
}
