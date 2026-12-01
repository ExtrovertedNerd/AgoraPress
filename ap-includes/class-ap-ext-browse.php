<?php

/**
 * Extension browse logic for installed versus available items.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Ext_Browse
{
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
                'license' => $entry['license'] ?? '',
                'requires' => $requires,
                'type' => $entry['type'] ?? '',
                'state' => $state,
                'installed_version' => $installedVersion,
                'active' => $isActive,
            ];
        }

        usort($rows, function (array $a, array $b): int {
            return strcasecmp($a['name'], $b['name']);
        });

        return $rows;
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
}
