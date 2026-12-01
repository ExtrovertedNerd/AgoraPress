<?php

/**
 * Install a verified catalog plugin through the existing plugin installer.
 *
 * Download failures keep the verifier error code. The plugin is never activated.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Ext_Installer
{
    /**
     * Install one official plugin from a loaded catalog. Never activates it.
     *
     * @param array<string, mixed> $catalog Catalog from AP_Ext_Catalog_Store::load().
     * @param array<string, mixed> $opts    plugins_root, content_dir, tmp_dir, pub_key, ap_version, after_download.
     * @return array{
     *   ok: bool,
     *   code: string,
     *   slug: string,
     *   version: string,
     *   previous_version: string,
     *   backup_path: string,
     *   activated: bool
     * }
     */
    public static function install(
        string $type,
        string $slug,
        array $catalog,
        ?callable $transport = null,
        array $opts = []
    ): array {
        return self::run(false, $type, $slug, $catalog, $transport, $opts);
    }

    /**
     * Shared install path. $update is reserved for a later charter; install() passes false.
     *
     * @param array<string, mixed> $catalog
     * @param array<string, mixed> $opts
     * @return array{
     *   ok: bool,
     *   code: string,
     *   slug: string,
     *   version: string,
     *   previous_version: string,
     *   backup_path: string,
     *   activated: bool
     * }
     */
    private static function run(
        bool $update,
        string $type,
        string $slug,
        array $catalog,
        ?callable $transport,
        array $opts
    ): array {
        if ($type !== 'plugin') {
            return self::fail($slug, 'unsupported_type');
        }

        if (!empty($catalog['too_old'])) {
            return self::fail($slug, 'catalog_too_old');
        }

        $entry = AP_Ext_Catalog::find($catalog, $type, $slug);
        if ($entry === null) {
            return self::fail($slug, 'not_in_catalog');
        }

        $apVersion = isset($opts['ap_version']) && is_string($opts['ap_version'])
            ? $opts['ap_version']
            : (defined('AP_VERSION') ? (string) AP_VERSION : '');
        if (!AP_Ext_Browse::compatible((string) ($entry['requires'] ?? ''), $apVersion)) {
            return self::fail($slug, 'incompatible');
        }

        $handle = @fopen(self::contentDir($opts) . '/.ap-ext-lock', 'c');
        if ($handle === false) {
            return self::fail($slug, 'lock_failed');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return self::fail($slug, 'busy');
        }

        ignore_user_abort(true);
        @set_time_limit(120);
        try {
            $staging = self::stagingDir($opts);
            foreach (glob($staging . '/apext*') ?: [] as $path) {
                $mtime = @filemtime($path);
                if ($mtime !== false && (time() - $mtime) > 3600) {
                    @unlink($path);
                }
            }

            // Installed checks stay inside the lock. A mixed-case folder such as
            // AP-Buttons is invisible to listInstalled, so an install also scans names.
            if (
                self::alreadyInstalled($slug, $opts)
                || (!$update && self::pluginsRootNamesSlug($slug, $opts))
            ) {
                return self::fail($slug, 'already_installed');
            }

            $fetchOpts = ['tmp_dir' => $staging];
            if (isset($opts['pub_key']) && is_string($opts['pub_key'])) {
                $fetchOpts['pub_key'] = $opts['pub_key'];
            }

            $fetched = AP_Ext_Download::fetchVerified($entry, $transport, $fetchOpts);
            if (!$fetched['ok']) {
                return self::fail($slug, (string) $fetched['error']);
            }

            $zipPath = (string) $fetched['path'];
            $sha = $entry['sha256'] ?? '';
            $installOpts = [
                'overwrite' => false,
                'activate' => false,
                'expected_sha256' => is_string($sha) ? $sha : '',
            ];
            if (isset($opts['plugins_root']) && is_string($opts['plugins_root'])) {
                $installOpts['plugins_root'] = $opts['plugins_root'];
            }
            if (isset($opts['content_dir']) && is_string($opts['content_dir'])) {
                $installOpts['content_dir'] = $opts['content_dir'];
            }

            try {
                if (isset($opts['after_download']) && is_callable($opts['after_download'])) {
                    $opts['after_download']($zipPath);
                }
                $result = AP_Plugin_Installer::install($zipPath, $installOpts);
            } finally {
                if ($zipPath !== '') {
                    @unlink($zipPath);
                }
            }

            if ($result instanceof AP_Plugin_Install_Error) {
                return self::fail($slug, 'install_' . $result->code());
            }

            return [
                'ok' => true,
                'code' => 'installed',
                'slug' => $result->slug(),
                'version' => $result->version(),
                'previous_version' => (string) $result->previousVersion(),
                'backup_path' => (string) $result->backupPath(),
                'activated' => $result->activated(),
            ];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Content directory that owns the default staging folder.
     *
     * An explicit non-empty content_dir wins. Otherwise AP_CONTENT_DIR when
     * defined, otherwise the system temp directory.
     *
     * @param array<string, mixed> $opts
     */
    private static function contentDir(array $opts): string
    {
        if (isset($opts['content_dir']) && is_string($opts['content_dir']) && $opts['content_dir'] !== '') {
            return $opts['content_dir'];
        }
        if (defined('AP_CONTENT_DIR')) {
            return (string) AP_CONTENT_DIR;
        }

        return sys_get_temp_dir();
    }

    /**
     * Folder passed to fetchVerified as tmp_dir.
     *
     * An explicit non-empty tmp_dir wins. Otherwise the folder is
     * `<content dir>/.ap-ext-staging`, created at mode 0700.
     *
     * @param array<string, mixed> $opts
     */
    private static function stagingDir(array $opts): string
    {
        if (isset($opts['tmp_dir']) && is_string($opts['tmp_dir']) && $opts['tmp_dir'] !== '') {
            return $opts['tmp_dir'];
        }

        $dir = self::contentDir($opts) . '/.ap-ext-staging';
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        chmod($dir, 0700);

        return $dir;
    }

    /**
     * @param array<string, mixed> $opts
     */
    private static function alreadyInstalled(string $slug, array $opts): bool
    {
        if (isset($opts['plugins_root']) && is_string($opts['plugins_root'])) {
            $rows = AP_Plugin_Installer::listInstalled(['plugins_root' => $opts['plugins_root']]);
        } else {
            $rows = AP_Plugin_Installer::listInstalled();
        }

        foreach ($rows as $row) {
            if (strtolower($row['slug']) === $slug) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the plugins root has this slug as a folder or flat `{slug}.php` in any case.
     *
     * Used only for install. An update does not treat a mixed-case name as already installed.
     * `$opts['plugins_root']` wins; otherwise the folder is `<content dir>/plugins`.
     *
     * @param array<string, mixed> $opts
     */
    private static function pluginsRootNamesSlug(string $slug, array $opts): bool
    {
        if (isset($opts['plugins_root']) && is_string($opts['plugins_root'])) {
            $root = $opts['plugins_root'];
        } else {
            $root = self::contentDir($opts) . '/plugins';
        }

        $entries = @scandir($root);
        if (!is_array($entries)) {
            return false;
        }

        $flat = $slug . '.php';
        foreach ($entries as $entry) {
            $name = strtolower($entry);
            if ($name === $slug || $name === $flat) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{
     *   ok: false,
     *   code: string,
     *   slug: string,
     *   version: string,
     *   previous_version: string,
     *   backup_path: string,
     *   activated: false
     * }
     */
    private static function fail(string $slug, string $code): array
    {
        return [
            'ok' => false,
            'code' => $code,
            'slug' => $slug,
            'version' => '',
            'previous_version' => '',
            'backup_path' => '',
            'activated' => false,
        ];
    }
}
