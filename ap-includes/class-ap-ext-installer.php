<?php

/**
 * Install a verified catalog plugin or theme, or update an official plugin.
 *
 * Download failures keep the verifier error code. Nothing is activated.
 * Theme updates are refused. A plugin update keeps the previous version as a backup.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Ext_Installer
{
    /**
     * Install one official plugin or theme from a loaded catalog. Never activates it.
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
     * Replace an installed official plugin with a newer catalog version. Never activates it.
     *
     * Themes are refused with unsupported_type. install() is the theme path.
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
    public static function update(
        string $type,
        string $slug,
        array $catalog,
        ?callable $transport = null,
        array $opts = []
    ): array {
        return self::run(true, $type, $slug, $catalog, $transport, $opts);
    }

    /**
     * Shared install and plugin-update path. install() passes false. update() passes true.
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
        if ($type !== 'plugin' && $type !== 'theme') {
            return self::fail($slug, 'unsupported_type');
        }
        if ($update && $type !== 'plugin') {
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
        if ($type === 'theme' && in_array($slug, AP_Theme_Installer::PROTECTED_SLUGS, true)) {
            return self::fail($slug, 'protected_slug');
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
        $previousLimit = (int) ini_get('max_execution_time');
        @set_time_limit(120);
        try {
            $staging = self::stagingDir($opts);
            foreach (glob($staging . '/apext*') ?: [] as $path) {
                $mtime = @filemtime($path);
                if ($mtime !== false && (time() - $mtime) > 3600) {
                    @unlink($path);
                }
            }

            // Installed checks stay inside the lock. A held lock returns busy
            // before not_installed, not_newer, or already_installed.
            if ($type === 'plugin') {
                $installedVersion = self::installedPluginVersion($slug, $opts);
                if ($update) {
                    if ($installedVersion === null) {
                        return self::fail($slug, 'not_installed');
                    }
                    $catalogVersion = isset($entry['version']) && is_string($entry['version'])
                        ? $entry['version']
                        : '';
                    if ($catalogVersion === '' || version_compare($catalogVersion, $installedVersion, '<=')) {
                        return self::fail($slug, 'not_newer');
                    }
                } elseif ($installedVersion !== null || self::pluginsRootNamesSlug($slug, $opts)) {
                    return self::fail($slug, 'already_installed');
                }
            } elseif (self::themesRootNamesSlug($slug)) {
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
            try {
                if (isset($opts['after_download']) && is_callable($opts['after_download'])) {
                    $opts['after_download']($zipPath);
                }
                if ($type === 'theme') {
                    return self::installTheme($slug, $entry, $zipPath);
                }

                return self::installPlugin($slug, $entry, $zipPath, $opts, $update);
            } finally {
                if ($zipPath !== '') {
                    @unlink($zipPath);
                }
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
            // The 120s cap covers this install only. Restore the process limit
            // so a long CLI suite is not killed after the lock is released.
            @set_time_limit($previousLimit > 0 ? $previousLimit : 0);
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
     * Installed plugin version for this slug, or null when listInstalled has no row.
     *
     * @param array<string, mixed> $opts
     */
    private static function installedPluginVersion(string $slug, array $opts): ?string
    {
        if (isset($opts['plugins_root']) && is_string($opts['plugins_root'])) {
            $rows = AP_Plugin_Installer::listInstalled(['plugins_root' => $opts['plugins_root']]);
        } else {
            $rows = AP_Plugin_Installer::listInstalled();
        }

        foreach ($rows as $row) {
            if (strtolower($row['slug']) === $slug) {
                return (string) $row['version'];
            }
        }

        return null;
    }

    /**
     * Install the verified plugin zip. A changed zip is install_sha256_mismatch.
     *
     * @param array<string, mixed> $entry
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
    private static function installPlugin(
        string $slug,
        array $entry,
        string $zipPath,
        array $opts,
        bool $update
    ): array {
        $sha = $entry['sha256'] ?? '';
        $installOpts = [
            'overwrite' => $update,
            'activate' => false,
            'expected_sha256' => is_string($sha) ? $sha : '',
        ];
        if (isset($opts['plugins_root']) && is_string($opts['plugins_root'])) {
            $installOpts['plugins_root'] = $opts['plugins_root'];
        }
        if (isset($opts['content_dir']) && is_string($opts['content_dir'])) {
            $installOpts['content_dir'] = $opts['content_dir'];
        }

        $result = AP_Plugin_Installer::install($zipPath, $installOpts);
        if ($result instanceof AP_Plugin_Install_Error) {
            return self::fail($slug, 'install_' . $result->code());
        }

        return [
            'ok' => true,
            'code' => $update ? 'updated' : 'installed',
            'slug' => $result->slug(),
            'version' => $result->version(),
            'previous_version' => (string) $result->previousVersion(),
            'backup_path' => (string) $result->backupPath(),
            'activated' => $result->activated(),
        ];
    }

    /**
     * Install the verified theme zip. A changed zip is sha256_mismatch, not install_sha256_mismatch.
     *
     * The theme installer is never asked to overwrite. Any refusal is install_theme_failed.
     *
     * @param array<string, mixed> $entry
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
    private static function installTheme(string $slug, array $entry, string $zipPath): array
    {
        $expected = strtolower(is_string($entry['sha256'] ?? null) ? $entry['sha256'] : '');
        $actual = hash_file('sha256', $zipPath);
        if (!is_string($actual) || $expected === '' || !hash_equals($expected, $actual)) {
            return self::fail($slug, 'sha256_mismatch');
        }

        $args = ['overwrite' => false, 'slug' => $slug];
        if (class_exists('AP_Theme', false)) {
            $root = AP_Theme::themesRoot();
            if ($root !== '') {
                $args['themes_root'] = $root;
            }
        }
        $installed = AP_Theme_Installer::installFromZip($zipPath, $args);
        if (($installed['ok'] ?? false) !== true) {
            return self::fail($slug, 'install_theme_failed');
        }

        $headers = is_array($installed['headers'] ?? null) ? $installed['headers'] : [];
        $version = isset($headers['Version']) && is_string($headers['Version']) ? $headers['Version'] : '';
        if ($version === '' && isset($entry['version']) && is_string($entry['version'])) {
            $version = $entry['version'];
        }
        $installedSlug = isset($installed['slug']) && is_string($installed['slug']) && $installed['slug'] !== ''
            ? $installed['slug']
            : $slug;

        return [
            'ok' => true,
            'code' => 'installed',
            'slug' => $installedSlug,
            'version' => $version,
            'previous_version' => '',
            'backup_path' => '',
            'activated' => false,
        ];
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
     * True when the themes root has a directory whose name matches this slug in any case.
     *
     * listThemes skips a folder such as Test-Theme. This scan does not.
     */
    private static function themesRootNamesSlug(string $slug): bool
    {
        if (!class_exists('AP_Theme', false)) {
            return false;
        }
        $entries = @scandir(AP_Theme::themesRoot());
        if (!is_array($entries)) {
            return false;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (strtolower($entry) === $slug) {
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
