<?php

/**
 * Unified Updates screen helper: collects available core, theme, and plugin updates,
 * drives the conditional sidebar badge count, renders the Updates UI, and handles
 * single-item and Update All POST actions.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Admin_Updates
{
    public const NONCE_CHECK = 'updates-check';
    public const NONCE_UPDATE_ALL = 'updates-run-all';
    public const NONCE_UPDATE_CORE = 'updates-run-core';

    private const SLUG_REGEX = '/\A[a-z0-9][a-z0-9-]{0,63}\z/';

    /**
     * Optional test provider for installed extensions:
     * function(string $type): list<array{slug: string, name: string, version: string, active: bool}>
     *
     * @var callable|null
     */
    private static $installedProvider = null;

    /**
     * Optional test public key override for catalog cache verification.
     */
    private static ?string $catalogPubKeyOverride = null;

    /**
     * Override installed plugin/theme discovery (tests only). Pass null to restore.
     */
    public static function setInstalledProvider(?callable $provider): void
    {
        self::$installedProvider = $provider;
    }

    /**
     * Override catalog public key for cached sidebar checks (tests only). Pass null to restore.
     */
    public static function setCatalogPubKeyOverride(?string $pubKeyB64): void
    {
        self::$catalogPubKeyOverride = $pubKeyB64;
    }

    public static function canUpdateCore(int $userId, ?AP_DB $db = null): bool
    {
        if ($userId < 1) {
            return false;
        }

        return AP_Admin::userCan($userId, 'update_core', null, $db);
    }

    public static function canUpdateThemes(int $userId, ?AP_DB $db = null): bool
    {
        if ($userId < 1) {
            return false;
        }

        return AP_Admin::userCan($userId, 'update_themes', null, $db)
            || AP_Admin::userCan($userId, 'install_themes', null, $db);
    }

    public static function canUpdatePlugins(int $userId, ?AP_DB $db = null): bool
    {
        if ($userId < 1) {
            return false;
        }

        return AP_Admin::userCan($userId, 'update_plugins', null, $db)
            || AP_Admin::userCan($userId, 'install_plugins', null, $db);
    }

    public static function canAccess(int $userId, ?AP_DB $db = null): bool
    {
        return self::canUpdateCore($userId, $db)
            || self::canUpdateThemes($userId, $db)
            || self::canUpdatePlugins($userId, $db);
    }

    /**
     * Collect available updates across AgoraPress core, installed themes, and installed plugins.
     *
     * @param array<string, mixed> $opts
     * @return array{
     *   core: array{current_version: string, new_version: string, download_url: string, changelog_url: string, checked_at: int}|null,
     *   themes: list<array<string, mixed>>,
     *   plugins: list<array<string, mixed>>,
     *   counts: array{core: int, themes: int, plugins: int, total: int},
     *   core_checked_at: int,
     *   catalog_ok: bool,
     *   catalog_too_old: bool,
     *   catalog_fetched_at: int,
     *   catalog: array<string, mixed>
     * }
     */
    public static function collect(?AP_DB $db = null, array $opts = []): array
    {
        $cacheOnly = !empty($opts['cache_only']);
        $userId = isset($opts['user_id']) ? (int) $opts['user_id'] : 0;
        $allowCore = $userId > 0 ? self::canUpdateCore($userId, $db) : true;
        $allowThemes = $userId > 0 ? self::canUpdateThemes($userId, $db) : true;
        $allowPlugins = $userId > 0 ? self::canUpdatePlugins($userId, $db) : true;

        $currentVersion = isset($opts['current_core_version']) && is_string($opts['current_core_version'])
            ? $opts['current_core_version']
            : (class_exists('AP_Version_Check', false) ? AP_Version_Check::currentVersion() : (defined('AP_VERSION') ? (string) AP_VERSION : ''));

        $coreInfo = self::resolveCoreInfo($db, $cacheOnly, $opts);
        $coreUpdate = null;
        if (
            $allowCore
            && !empty($coreInfo['ok'])
            && is_string($coreInfo['version'] ?? null)
            && $coreInfo['version'] !== ''
            && class_exists('AP_Version_Check', false)
            && AP_Version_Check::isNewer($coreInfo['version'], $currentVersion)
        ) {
            $coreUpdate = [
                'current_version' => $currentVersion,
                'new_version' => $coreInfo['version'],
                'download_url' => is_string($coreInfo['download_url'] ?? null) ? $coreInfo['download_url'] : '',
                'changelog_url' => is_string($coreInfo['changelog_url'] ?? null) ? $coreInfo['changelog_url'] : '',
                'checked_at' => (int) ($coreInfo['checked_at'] ?? 0),
            ];
        }

        $catalog = self::resolveCatalog($db, $cacheOnly, $opts);
        $catalogUsable = !empty($catalog['ok']) && empty($catalog['too_old']);

        $themeUpdates = [];
        $pluginUpdates = [];

        if ($catalogUsable && class_exists('AP_Ext_Browse', false)) {
            if ($allowThemes) {
                $themeEntries = is_array($catalog['themes'] ?? null) ? $catalog['themes'] : [];
                $installedThemes = self::resolveInstalled('theme', $opts);
                $protected = class_exists('AP_Theme_Installer', false) ? AP_Theme_Installer::PROTECTED_SLUGS : [];
                foreach (AP_Ext_Browse::rows($themeEntries, $installedThemes, $currentVersion) as $row) {
                    if (!is_array($row) || ($row['state'] ?? '') !== 'update') {
                        continue;
                    }
                    $slug = (string) ($row['slug'] ?? '');
                    if ($slug === '' || in_array($slug, $protected, true)) {
                        continue;
                    }
                    $themeUpdates[] = $row;
                }
            }

            if ($allowPlugins) {
                $pluginEntries = is_array($catalog['plugins'] ?? null) ? $catalog['plugins'] : [];
                $installedPlugins = self::resolveInstalled('plugin', $opts);
                foreach (AP_Ext_Browse::rows($pluginEntries, $installedPlugins, $currentVersion) as $row) {
                    if (!is_array($row) || ($row['state'] ?? '') !== 'update') {
                        continue;
                    }
                    $slug = (string) ($row['slug'] ?? '');
                    if ($slug === '') {
                        continue;
                    }
                    $pluginUpdates[] = $row;
                }
            }
        }

        $coreCount = $coreUpdate !== null ? 1 : 0;
        $themeCount = count($themeUpdates);
        $pluginCount = count($pluginUpdates);

        return [
            'core' => $coreUpdate,
            'themes' => $themeUpdates,
            'plugins' => $pluginUpdates,
            'counts' => [
                'core' => $coreCount,
                'themes' => $themeCount,
                'plugins' => $pluginCount,
                'total' => $coreCount + $themeCount + $pluginCount,
            ],
            'core_checked_at' => (int) ($coreInfo['checked_at'] ?? 0),
            'catalog_ok' => !empty($catalog['ok']),
            'catalog_too_old' => !empty($catalog['too_old']),
            'catalog_fetched_at' => (int) ($catalog['fetched_at'] ?? 0),
            'catalog' => $catalog,
        ];
    }

    /**
     * Total number of cached available updates for sidebar visibility and badge count.
     *
     * Never performs outbound network requests.
     *
     * @param array<string, mixed> $opts
     */
    public static function availableCount(?AP_DB $db = null, int $userId = 0, array $opts = []): int
    {
        $opts['cache_only'] = true;
        $opts['user_id'] = $userId;
        if (!array_key_exists('pub_key', $opts) && self::$catalogPubKeyOverride !== null) {
            $opts['pub_key'] = self::$catalogPubKeyOverride;
        }

        try {
            $data = self::collect($db, $opts);

            return (int) $data['counts']['total'];
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Handle POST actions on ap-admin/updates.php: check, update_core, update_theme,
     * update_plugin, and update_all.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $opts Injectable runners and overrides for tests.
     * @return array{
     *   handled: bool,
     *   status: string,
     *   notices: list<array{message: string, type: string}>,
     *   results: array<string, mixed>
     * }
     */
    public static function handlePost(
        string $method,
        array $post,
        int $userId,
        ?AP_DB $db = null,
        array $opts = []
    ): array {
        if (strtoupper($method) !== 'POST') {
            return self::outcome(false, 'ignored', []);
        }

        $action = strtolower(trim(is_string($post['ap_updates_action'] ?? null) ? $post['ap_updates_action'] : ''));
        if ($action === '') {
            return self::outcome(false, 'ignored', []);
        }

        $nonce = is_string($post['_ap_nonce'] ?? null) ? $post['_ap_nonce'] : '';
        $uid = $userId > 0 ? $userId : null;

        if ($action === 'check') {
            if (!self::canAccess($userId, $db)) {
                return self::outcome(true, 'forbidden', [[
                    'message' => 'You do not have permission to check for updates.',
                    'type' => 'error',
                ]]);
            }
            if (!ap_check_nonce($nonce, self::NONCE_CHECK, $uid)) {
                return self::outcome(true, 'bad_nonce', [[
                    'message' => 'Security check failed. Please try again.',
                    'type' => 'error',
                ]]);
            }

            $coreRes = isset($opts['core_check_runner']) && is_callable($opts['core_check_runner'])
                ? ($opts['core_check_runner'])($db)
                : ap_force_version_check($db);
            $catRes = isset($opts['catalog_refresh_runner']) && is_callable($opts['catalog_refresh_runner'])
                ? ($opts['catalog_refresh_runner'])($db)
                : AP_Ext_Catalog_Store::refresh($db);

            $coreOk = is_array($coreRes) && !empty($coreRes['ok']);
            $catOk = is_array($catRes) && !empty($catRes['ok']);

            if ($coreOk && $catOk) {
                return self::outcome(true, 'checked', [[
                    'message' => 'Update check complete.',
                    'type' => 'success',
                ]], ['core_ok' => true, 'catalog_ok' => true]);
            }

            return self::outcome(true, 'checked_partial', [[
                'message' => 'Update check completed, but one or more update sources could not be reached.',
                'type' => 'warning',
            ]], ['core_ok' => $coreOk, 'catalog_ok' => $catOk]);
        }

        if ($action === 'update_core') {
            if (!self::canUpdateCore($userId, $db)) {
                return self::outcome(true, 'forbidden', [[
                    'message' => 'You do not have permission to update AgoraPress core.',
                    'type' => 'error',
                ]]);
            }
            if (!ap_check_nonce($nonce, self::NONCE_UPDATE_CORE, $uid)) {
                return self::outcome(true, 'bad_nonce', [[
                    'message' => 'Security check failed. Please try again.',
                    'type' => 'error',
                ]]);
            }

            $res = self::runCoreUpdate($db, $opts);
            if ($res['ok']) {
                return self::outcome(true, 'updated', [[
                    'message' => $res['message'],
                    'type' => 'success',
                ]], ['core' => $res]);
            }

            return self::outcome(true, 'failed', [[
                'message' => $res['message'],
                'type' => 'error',
            ]], ['core' => $res]);
        }

        if ($action === 'update_theme' || $action === 'update_plugin') {
            $type = $action === 'update_theme' ? 'theme' : 'plugin';
            $slug = trim(is_string($post['ext_slug'] ?? null) ? $post['ext_slug'] : '');
            $protected = $type === 'theme' && class_exists('AP_Theme_Installer', false)
                ? AP_Theme_Installer::PROTECTED_SLUGS
                : [];
            if ($slug === '' || 1 !== preg_match(self::SLUG_REGEX, $slug) || in_array($slug, $protected, true)) {
                return self::outcome(true, 'bad_request', [[
                    'message' => 'That update request was not understood.',
                    'type' => 'error',
                ]]);
            }

            $allowed = $type === 'theme'
                ? self::canUpdateThemes($userId, $db)
                : self::canUpdatePlugins($userId, $db);
            if (!$allowed) {
                return self::outcome(true, 'forbidden', [[
                    'message' => 'You do not have permission to update ' . $type . 's.',
                    'type' => 'error',
                ]]);
            }

            $nonceAction = self::itemNonceAction($type, $slug);
            if (!ap_check_nonce($nonce, $nonceAction, $uid)) {
                return self::outcome(true, 'bad_nonce', [[
                    'message' => 'Security check failed. Please try again.',
                    'type' => 'error',
                ]]);
            }

            $catalog = self::resolveCatalog($db, false, $opts);
            $res = self::runExtUpdate($type, $slug, $catalog, $opts);
            if ($res['ok']) {
                return self::outcome(true, 'updated', [[
                    'message' => $res['message'],
                    'type' => 'success',
                ]], [$type => $res]);
            }

            return self::outcome(true, 'failed', [[
                'message' => $res['message'],
                'type' => 'error',
            ]], [$type => $res]);
        }

        if ($action === 'update_all') {
            if (!self::canAccess($userId, $db)) {
                return self::outcome(true, 'forbidden', [[
                    'message' => 'You do not have permission to run updates.',
                    'type' => 'error',
                ]]);
            }
            if (!ap_check_nonce($nonce, self::NONCE_UPDATE_ALL, $uid)) {
                return self::outcome(true, 'bad_nonce', [[
                    'message' => 'Security check failed. Please try again.',
                    'type' => 'error',
                ]]);
            }

            return self::runUpdateAll($userId, $db, $opts);
        }

        return self::outcome(true, 'bad_request', [[
            'message' => 'That update request was not understood.',
            'type' => 'error',
        ]]);
    }

    public static function itemNonceAction(string $type, string $slug): string
    {
        return 'updates-run-' . $type . '_' . $slug;
    }

    /**
     * Render the Unified Updates screen body.
     *
     * @param array{
     *   core: array{current_version: string, new_version: string, download_url: string, changelog_url: string, checked_at: int}|null,
     *   themes: list<array<string, mixed>>,
     *   plugins: list<array<string, mixed>>,
     *   counts: array{core: int, themes: int, plugins: int, total: int},
     *   core_checked_at: int,
     *   catalog_ok: bool,
     *   catalog_too_old: bool,
     *   catalog_fetched_at: int,
     *   catalog: array<string, mixed>
     * } $data
     */
    public static function render(array $data, int $userId, ?AP_DB $db = null): string
    {
        $url = ap_esc_url(AP_Admin::url('updates.php'));
        $total = (int) ($data['counts']['total'] ?? 0);

        $html = '<div class="ap-page-header"><h1>Updates</h1></div>' . "
";
        $html .= '<div class="ap-updates-toolbar">' . "
";
        $html .= '  <div class="ap-updates-toolbar-meta">' . "
";
        $html .= '    <p class="ap-updates-summary">';
        if ($total === 0) {
            $html .= 'Everything is up to date.';
        } elseif ($total === 1) {
            $html .= '1 update is available.';
        } else {
            $html .= ap_esc_html((string) $total) . ' updates are available.';
        }
        $html .= '</p>' . "
";

        $lastChecked = max((int) ($data['core_checked_at'] ?? 0), (int) ($data['catalog_fetched_at'] ?? 0));
        if ($lastChecked > 0) {
            $html .= '    <p class="ap-updates-checked">Last checked: '
                . ap_esc_html(gmdate('Y-m-d H:i', $lastChecked)) . ' UTC</p>' . "
";
        }
        $html .= '  </div>' . "
";

        $html .= '  <div class="ap-updates-toolbar-actions">' . "
";
        $html .= '    <form method="post" action="' . $url . '" class="ap-updates-inline-form">';
        $html .= ap_nonce_field(self::NONCE_CHECK, '_ap_nonce', true, $userId);
        $html .= '<input type="hidden" name="ap_updates_action" value="check">';
        $html .= '<button type="submit" class="button">Check Again</button>';
        $html .= '</form>' . "
";

        if ($total > 0 && self::canAccess($userId, $db)) {
            $html .= '    <form method="post" action="' . $url . '" class="ap-updates-inline-form">';
            $html .= ap_nonce_field(self::NONCE_UPDATE_ALL, '_ap_nonce', true, $userId);
            $html .= '<input type="hidden" name="ap_updates_action" value="update_all">';
            $html .= '<button type="submit" class="button button-primary">Update All ('
                . ap_esc_html((string) $total) . ')</button>';
            $html .= '</form>' . "
";
        }
        $html .= '  </div>' . "
";
        $html .= '</div>' . "
";

        if ($total === 0) {
            $html .= '<div class="ap-card ap-updates-empty">' . "
";
            $html .= '  <h2>Everything is up to date</h2>' . "
";
            $html .= '  <p>AgoraPress core, installed themes, and installed plugins are all running the latest available versions.</p>' . "
";
            $html .= '</div>' . "
";

            return $html;
        }

        if ($data['core'] !== null) {
            $core = $data['core'];
            $html .= '<section class="ap-card ap-updates-section" aria-labelledby="ap-updates-core-heading">' . "
";
            $html .= '  <h2 id="ap-updates-core-heading">AgoraPress Core</h2>' . "
";
            $html .= '  <div class="ap-updates-core-row">' . "
";
            $html .= '    <div class="ap-updates-core-info">' . "
";
            $html .= '      <p class="ap-updates-version-line"><strong>AgoraPress</strong>: '
                . '<code>' . ap_esc_html($core['current_version']) . '</code> &rarr; '
                . '<code>' . ap_esc_html($core['new_version']) . '</code></p>' . "
";
            $changelog = self::safeHttpsUrl($core['changelog_url']);
            if ($changelog !== '') {
                $html .= '      <p class="ap-updates-links"><a href="' . ap_esc_attr($changelog)
                    . '" target="_blank" rel="noopener noreferrer">View changelog</a></p>' . "
";
            }
            $html .= '    </div>' . "
";
            if (self::canUpdateCore($userId, $db)) {
                $html .= '    <form method="post" action="' . $url . '" class="ap-updates-inline-form">';
                $html .= ap_nonce_field(self::NONCE_UPDATE_CORE, '_ap_nonce', true, $userId);
                $html .= '<input type="hidden" name="ap_updates_action" value="update_core">';
                $html .= '<button type="submit" class="button button-primary">Update Core</button>';
                $html .= '</form>' . "
";
            }
            $html .= '  </div>' . "
";
            $html .= '</section>' . "
";
        }

        if ($data['themes'] !== []) {
            $html .= self::renderExtSection(
                'theme',
                'Themes',
                'ap-updates-themes-heading',
                $data['themes'],
                $url,
                $userId,
                self::canUpdateThemes($userId, $db)
            );
        }

        if ($data['plugins'] !== []) {
            $html .= self::renderExtSection(
                'plugin',
                'Plugins',
                'ap-updates-plugins-heading',
                $data['plugins'],
                $url,
                $userId,
                self::canUpdatePlugins($userId, $db)
            );
        }

        return $html;
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private static function renderExtSection(
        string $type,
        string $title,
        string $headingId,
        array $rows,
        string $actionUrl,
        int $userId,
        bool $canUpdate
    ): string {
        $actionName = $type === 'theme' ? 'update_theme' : 'update_plugin';

        $html = '<section class="ap-card ap-updates-section" aria-labelledby="' . ap_esc_attr($headingId) . '">' . "
";
        $html .= '  <h2 id="' . ap_esc_attr($headingId) . '">' . ap_esc_html($title) . '</h2>' . "
";
        $html .= '  <table class="ap-list-table ap-updates-table">' . "
";
        $html .= '    <thead><tr><th>Name</th><th>Type</th><th>Version</th><th class="ap-updates-action-col">Action</th></tr></thead>' . "
";
        $html .= '    <tbody>' . "
";
        foreach ($rows as $row) {
            $slug = (string) ($row['slug'] ?? '');
            $name = (string) ($row['name'] ?? $slug);
            $installedVer = (string) ($row['installed_version'] ?? '');
            $newVer = (string) ($row['version'] ?? '');
            $typeLabel = $type === 'theme' ? 'Theme' : 'Plugin';

            $html .= '      <tr data-update-type="' . ap_esc_attr($type) . '" data-update-slug="' . ap_esc_attr($slug) . '">' . "
";
            $html .= '        <td><strong>' . ap_esc_html($name) . '</strong></td>' . "
";
            $html .= '        <td>' . ap_esc_html($typeLabel) . '</td>' . "
";
            $html .= '        <td><code>' . ap_esc_html($installedVer) . '</code> &rarr; <code>' . ap_esc_html($newVer) . '</code></td>' . "
";
            $html .= '        <td class="ap-updates-action-col">';
            if ($canUpdate) {
                $html .= '<form method="post" action="' . $actionUrl . '" class="ap-updates-inline-form">';
                $html .= ap_nonce_field(self::itemNonceAction($type, $slug), '_ap_nonce', true, $userId);
                $html .= '<input type="hidden" name="ap_updates_action" value="' . ap_esc_attr($actionName) . '">';
                $html .= '<input type="hidden" name="ext_slug" value="' . ap_esc_attr($slug) . '">';
                $html .= '<button type="submit" class="button">Update</button>';
                $html .= '</form>';
            }
            $html .= '</td>' . "
";
            $html .= '      </tr>' . "
";
        }
        $html .= '    </tbody>' . "
";
        $html .= '  </table>' . "
";
        $html .= '</section>' . "
";

        return $html;
    }

    /**
     * Orchestrate Update All: plugins first, then themes, then core last.
     * Continues through remaining items if one item fails.
     *
     * @param array<string, mixed> $opts
     * @return array{
     *   handled: bool,
     *   status: string,
     *   notices: list<array{message: string, type: string}>,
     *   results: array<string, mixed>
     * }
     */
    private static function runUpdateAll(int $userId, ?AP_DB $db, array $opts): array
    {
        $collectOpts = $opts;
        $collectOpts['user_id'] = $userId;
        $data = self::collect($db, $collectOpts);

        if ($data['counts']['total'] === 0) {
            return self::outcome(true, 'up_to_date', [[
                'message' => 'Everything is already up to date.',
                'type' => 'info',
            ]], ['succeeded' => [], 'failed' => []]);
        }

        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }

        $succeeded = [];
        $failed = [];
        $catalog = $data['catalog'];

        foreach ($data['plugins'] as $row) {
            $slug = (string) ($row['slug'] ?? '');
            $label = 'Plugin ' . (string) ($row['name'] ?? $slug);
            $res = self::runExtUpdate('plugin', $slug, $catalog, $opts);
            if ($res['ok']) {
                $succeeded[] = $label . ' (' . (string) ($row['version'] ?? $res['version']) . ')';
            } else {
                $failed[] = $label . ': ' . $res['message'];
            }
        }

        foreach ($data['themes'] as $row) {
            $slug = (string) ($row['slug'] ?? '');
            $label = 'Theme ' . (string) ($row['name'] ?? $slug);
            $res = self::runExtUpdate('theme', $slug, $catalog, $opts);
            if ($res['ok']) {
                $succeeded[] = $label . ' (' . (string) ($row['version'] ?? $res['version']) . ')';
            } else {
                $failed[] = $label . ': ' . $res['message'];
            }
        }

        if ($data['core'] !== null) {
            $res = self::runCoreUpdate($db, $opts);
            if ($res['ok']) {
                $succeeded[] = 'AgoraPress Core (' . ($res['version'] !== '' ? $res['version'] : $data['core']['new_version']) . ')';
            } else {
                $failed[] = 'AgoraPress Core: ' . $res['message'];
            }
        }

        $results = ['succeeded' => $succeeded, 'failed' => $failed];

        if ($failed === []) {
            return self::outcome(true, 'updated_all', [[
                'message' => 'All updates completed: ' . implode(', ', $succeeded) . '.',
                'type' => 'success',
            ]], $results);
        }

        if ($succeeded === []) {
            return self::outcome(true, 'failed_all', [[
                'message' => 'Updates failed: ' . implode('; ', $failed) . '.',
                'type' => 'error',
            ]], $results);
        }

        return self::outcome(true, 'partial', [
            [
                'message' => 'Completed updates: ' . implode(', ', $succeeded) . '.',
                'type' => 'success',
            ],
            [
                'message' => 'Some updates failed: ' . implode('; ', $failed) . '.',
                'type' => 'warning',
            ],
        ], $results);
    }

    /**
     * @param array<string, mixed> $opts
     * @return array{ok: bool, version: string, message: string}
     */
    private static function runCoreUpdate(?AP_DB $db, array $opts): array
    {
        try {
            $res = isset($opts['core_update_runner']) && is_callable($opts['core_update_runner'])
                ? ($opts['core_update_runner'])($db)
                : ap_run_core_update($db, ['force_check' => false]);
        } catch (Throwable $e) {
            return ['ok' => false, 'version' => '', 'message' => 'AgoraPress core update failed unexpectedly.'];
        }

        if (is_array($res) && !empty($res['ok'])) {
            $to = is_string($res['to_version'] ?? null) && $res['to_version'] !== ''
                ? $res['to_version']
                : (is_string($res['package_version'] ?? null) ? $res['package_version'] : '');

            return [
                'ok' => true,
                'version' => $to,
                'message' => $to !== ''
                    ? 'AgoraPress core updated to ' . $to . '.'
                    : 'AgoraPress core updated.',
            ];
        }

        $errors = is_array($res) && is_array($res['errors'] ?? null) ? $res['errors'] : [];
        $msg = $errors !== []
            ? implode(' ', array_map('strval', $errors))
            : 'AgoraPress core update could not be completed.';

        return ['ok' => false, 'version' => '', 'message' => $msg];
    }

    /**
     * @param array<string, mixed> $catalog
     * @param array<string, mixed> $opts
     * @return array{ok: bool, version: string, message: string}
     */
    private static function runExtUpdate(string $type, string $slug, array $catalog, array $opts): array
    {
        try {
            $res = isset($opts['ext_update_runner']) && is_callable($opts['ext_update_runner'])
                ? ($opts['ext_update_runner'])($type, $slug, $catalog)
                : AP_Ext_Installer::update($type, $slug, $catalog);
        } catch (Throwable) {
            return ['ok' => false, 'version' => '', 'message' => 'The ' . $type . ' update failed unexpectedly.'];
        }

        if (is_array($res) && !empty($res['ok'])) {
            $ver = is_string($res['version'] ?? null) ? $res['version'] : '';
            $label = ucfirst($type) . ' ' . $slug;

            return [
                'ok' => true,
                'version' => $ver,
                'message' => $ver !== '' ? $label . ' updated to ' . $ver . '.' : $label . ' updated.',
            ];
        }

        $err = is_array($res) && is_string($res['message'] ?? null) && $res['message'] !== ''
            ? $res['message']
            : 'The ' . $type . ' could not be updated.';

        return ['ok' => false, 'version' => '', 'message' => $err];
    }

    /**
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private static function resolveCoreInfo(?AP_DB $db, bool $cacheOnly, array $opts): array
    {
        if (isset($opts['core_info']) && is_array($opts['core_info'])) {
            return $opts['core_info'];
        }
        if (!class_exists('AP_Version_Check', false)) {
            return ['ok' => false, 'version' => '', 'download_url' => '', 'changelog_url' => '', 'checked_at' => 0];
        }

        return $cacheOnly
            ? AP_Version_Check::getCachedRemoteInfo($db)
            : AP_Version_Check::getRemoteInfo($db);
    }

    /**
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private static function resolveCatalog(?AP_DB $db, bool $cacheOnly, array $opts): array
    {
        if (isset($opts['catalog']) && is_array($opts['catalog'])) {
            return $opts['catalog'];
        }
        if (!class_exists('AP_Ext_Catalog_Store', false)) {
            return ['ok' => false, 'too_old' => false, 'fetched_at' => 0, 'plugins' => [], 'themes' => []];
        }

        $pubKey = isset($opts['pub_key']) && is_string($opts['pub_key']) && $opts['pub_key'] !== ''
            ? $opts['pub_key']
            : self::$catalogPubKeyOverride;
        $now = isset($opts['now']) && is_int($opts['now']) ? $opts['now'] : null;

        return $cacheOnly
            ? AP_Ext_Catalog_Store::loadCached($db, $now, $pubKey)
            : AP_Ext_Catalog_Store::load($db, false, null, $now, $pubKey);
    }

    /**
     * @param array<string, mixed> $opts
     * @return list<array<string, mixed>>
     */
    private static function resolveInstalled(string $type, array $opts): array
    {
        $key = $type === 'theme' ? 'installed_themes' : 'installed_plugins';
        if (isset($opts[$key]) && is_array($opts[$key])) {
            return array_values($opts[$key]);
        }
        if (self::$installedProvider !== null) {
            $provided = (self::$installedProvider)($type);

            return is_array($provided) ? array_values($provided) : [];
        }
        if ($type === 'theme') {
            return class_exists('AP_Ext_Browse', false) ? AP_Ext_Browse::installedThemes() : [];
        }

        return class_exists('AP_Plugin_Installer', false) ? AP_Plugin_Installer::listInstalled() : [];
    }

    private static function safeHttpsUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || !str_starts_with(strtolower($url), 'https://')) {
            return '';
        }

        return $url;
    }

    /**
     * @param list<array{message: string, type: string}> $notices
     * @param array<string, mixed>                       $results
     * @return array{
     *   handled: bool,
     *   status: string,
     *   notices: list<array{message: string, type: string}>,
     *   results: array<string, mixed>
     * }
     */
    private static function outcome(bool $handled, string $status, array $notices, array $results = []): array
    {
        return [
            'handled' => $handled,
            'status' => $status,
            'notices' => $notices,
            'results' => $results,
        ];
    }
}
