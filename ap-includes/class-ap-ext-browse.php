<?php

/**
 * Extension browse logic for installed versus available items.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Ext_Browse
{
    private const TAG_REGEX = '/\A[a-z0-9][a-z0-9-]{0,31}\z/';
    private const MAX_TAGS = 16;
    private const SEARCH_MAX = 100;

    public static function compatible(string $requires, string $apVersion): bool
    {
        return $requires === '' || version_compare($apVersion, $requires, '>=');
    }

    /**
     * @param array[] $entries
     * @param array[] $installed
     * @return array[]
     */
    public static function rows(array $entries, array $installed, string $apVersion): array
    {
        if ($entries === []) {
            return [];
        }

        $installedMap = [];
        foreach ($installed as $item) {
            $installedMap[$item['slug']] = $item;
        }

        $rows = [];
        foreach ($entries as $entry) {
            $slug = $entry['slug'];
            $installedItem = $installedMap[$slug] ?? null;
            $isInstalled = $installedItem !== null;
            $installedVersion = $isInstalled ? $installedItem['version'] : '';
            $isActive = $isInstalled && $installedItem['active'];

            $requires = $entry['requires'] ?? '';
            $catalogVersion = $entry['version'];
            $isCompatible = self::compatible($requires, $apVersion);

            if (!$isInstalled) {
                $state = $isCompatible ? 'available' : 'incompatible';
            } elseif (version_compare($catalogVersion, $installedVersion, '>')) {
                $state = $isCompatible ? 'update' : 'incompatible';
            } else {
                $state = 'installed';
            }

            $rows[] = [
                'slug' => $slug,
                'name' => $entry['name'],
                'version' => $catalogVersion,
                'description' => $entry['description'] ?? '',
                'tags' => self::rowTags($entry),
                'license' => $entry['license'] ?? '',
                'requires' => $requires,
                'type' => $entry['type'] ?? '',
                'state' => $state,
                'installed_version' => $installedVersion,
                'active' => $isActive,
                'screenshot' => is_string($entry['screenshot'] ?? null) ? $entry['screenshot'] : '',
                'screenshot_url' => is_string($entry['screenshot_url'] ?? null) ? $entry['screenshot_url'] : '',
            ];
        }

        usort($rows, function (array $a, array $b): int {
            return strcasecmp($a['name'], $b['name']);
        });

        return $rows;
    }

    /**
     * Keep rows that match a search and a single tag slug.
     *
     * Search is trimmed and clipped to 100 characters. An empty search does
     * not filter text. Matching is a case-insensitive substring of name, slug,
     * description, and tag slugs. An empty tag keeps every tag. A tag that is
     * not a valid slug, or that no row has, yields no rows.
     *
     * @param array[] $rows
     * @return array[]
     */
    public static function filter(array $rows, string $search, string $tag): array
    {
        $search = trim($search);
        if (mb_strlen($search, 'UTF-8') > self::SEARCH_MAX) {
            $search = mb_substr($search, 0, self::SEARCH_MAX, 'UTF-8');
        }

        if ($tag !== '' && 1 !== preg_match(self::TAG_REGEX, $tag)) {
            return [];
        }

        $matched = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($tag !== '' && !self::rowHasTag($row, $tag)) {
                continue;
            }
            if ($search !== '' && !self::rowMatchesSearch($row, $search)) {
                continue;
            }
            $matched[] = $row;
        }

        return $matched;
    }

    /**
     * Unique valid tag slugs from the rows, in case-sensitive string order.
     *
     * @param array[] $rows
     * @return list<string>
     */
    public static function availableTags(array $rows): array
    {
        $list = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $tags = $row['tags'] ?? null;
            if (!is_array($tags)) {
                continue;
            }
            foreach ($tags as $tag) {
                if (!is_string($tag) || 1 !== preg_match(self::TAG_REGEX, $tag) || in_array($tag, $list, true)) {
                    continue;
                }
                $list[] = $tag;
            }
        }
        sort($list, SORT_STRING);

        return $list;
    }

    /**
     * Installed themes as slug, name, version, and whether that theme is active.
     *
     * Rows come from AP_Theme::listThemes(), which skips dot entries and folder
     * names that are not already safe slugs. Order is by slug.
     *
     * @return list<array{slug: string, name: string, version: string, active: bool}>
     */
    public static function installedThemes(): array
    {
        if (!class_exists('AP_Theme', false)) {
            return [];
        }

        $active = AP_Theme::getStylesheet();
        $rows = [];
        foreach (AP_Theme::listThemes() as $slug => $headers) {
            $name = trim((string) ($headers['Theme Name'] ?? ''));
            $rows[] = [
                'slug' => (string) $slug,
                'name' => $name !== '' ? $name : (string) $slug,
                'version' => trim((string) ($headers['Version'] ?? '')),
                'active' => (string) $slug === $active,
            ];
        }

        return $rows;
    }

    /**
     * Valid tag slugs on one catalog entry, in listed order, at most 16.
     *
     * @param array<string, mixed> $entry
     * @return list<string>
     */
    private static function rowTags(array $entry): array
    {
        $raw = $entry['tags'] ?? null;
        if (!is_array($raw)) {
            return [];
        }

        $tags = [];
        foreach ($raw as $tag) {
            if (!is_string($tag) || 1 !== preg_match(self::TAG_REGEX, $tag) || in_array($tag, $tags, true)) {
                continue;
            }
            $tags[] = $tag;
            if (count($tags) >= self::MAX_TAGS) {
                break;
            }
        }

        return $tags;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowHasTag(array $row, string $tag): bool
    {
        $tags = $row['tags'] ?? null;
        if (!is_array($tags)) {
            return false;
        }
        foreach ($tags as $candidate) {
            if ($candidate === $tag) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rowMatchesSearch(array $row, string $search): bool
    {
        foreach (['name', 'slug', 'description'] as $field) {
            $value = $row[$field] ?? '';
            if (is_string($value) && mb_stripos($value, $search, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        $tags = $row['tags'] ?? null;
        if (!is_array($tags)) {
            return false;
        }
        foreach ($tags as $candidate) {
            if (is_string($candidate) && mb_stripos($candidate, $search, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        return false;
    }
}
