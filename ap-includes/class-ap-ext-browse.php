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
}
