<?php

/**
 * Add Plugins and Add Themes POST handler for a verified catalog install or plugin update.
 *
 * Capability is checked before the nonce. Failure notices are fixed sentences
 * and never include the raw installer code. Theme updates are not an action.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

/**
 * Request gate for installing a catalog plugin or theme, or updating a plugin.
 */
final class AP_Admin_Ext_Action
{
    public const NOTICE_BAD_REQUEST = 'That request was not understood.';

    public const NOTICE_FORBIDDEN = 'You do not have permission to install extensions.';

    public const NOTICE_BAD_NONCE = 'Security check failed. Please try again.';

    private const SIGNATURE_CODES = [
        'sha256_mismatch',
        'size_mismatch',
        'signature_mismatch',
        'comment_mismatch',
        'bad_signature',
        'bad_global_signature',
        'key_id_mismatch',
        'unsupported_algorithm',
        'bad_format',
        'bad_key',
        'url_not_allowed',
    ];

    /**
     * Accept or refuse one install or plugin-update POST.
     *
     * Ignored unless the method is POST and ap_ext_action is install or update.
     * A bad type or slug, or a theme update, is refused before the capability check.
     *
     * @param array<string, mixed> $post
     * @param array<string, mixed> $catalog
     * @param array<string, mixed> $opts Passed unchanged to AP_Ext_Installer.
     * @return array{
     *   handled: bool,
     *   status: string,
     *   notice: string,
     *   notice_type: string,
     *   redirect_query: array<string, string>|null
     * }
     */
    public static function handle(
        string $method,
        array $post,
        int $userId,
        ?AP_DB $db,
        array $catalog,
        ?callable $transport = null,
        array $opts = []
    ): array {
        $action = self::field($post, 'ap_ext_action');
        if (strtoupper($method) !== 'POST' || !in_array($action, ['install', 'update'], true)) {
            return self::outcome(false, 'ignored', '', '');
        }

        $type = self::field($post, 'ext_type');
        $slug = self::field($post, 'ext_slug');
        if (!self::shapeOk($type, $slug, $opts) || ($action === 'update' && $type !== 'plugin')) {
            return self::outcome(true, 'bad_request', self::NOTICE_BAD_REQUEST, 'error');
        }

        $cap = $type === 'theme' ? 'install_themes' : 'install_plugins';
        if (!AP_Admin::userCan($userId, $cap, null, $db)) {
            return self::outcome(true, 'forbidden', self::NOTICE_FORBIDDEN, 'error');
        }

        $nonceAction = 'ext-' . $action . '_' . $type . '_' . $slug;
        if (!ap_check_nonce(self::field($post, '_ap_nonce'), $nonceAction, $userId)) {
            return self::outcome(true, 'bad_nonce', self::NOTICE_BAD_NONCE, 'error');
        }

        $result = $action === 'update'
            ? AP_Ext_Installer::update($type, $slug, $catalog, $transport, $opts)
            : AP_Ext_Installer::install($type, $slug, $catalog, $transport, $opts);
        if (($result['ok'] ?? false) !== true) {
            $code = isset($result['code']) && is_string($result['code']) ? $result['code'] : '';

            return self::outcome(
                true,
                'failed',
                self::failureNotice($code, $type, $action === 'update'),
                'error'
            );
        }

        $status = $action === 'update' ? 'updated' : 'installed';
        $message = $action === 'update' ? 'ext_updated' : 'ext_installed';

        return self::outcome(
            true,
            $status,
            '',
            'success',
            self::successQuery($catalog, $type, $slug, $result, $message)
        );
    }

    /**
     * Success sentence built from the redirect query. The caller escapes it.
     *
     * @param array<string, mixed> $query
     */
    public static function successNotice(array $query): string
    {
        $message = self::field($query, 'message');
        $type = self::field($query, 'ext_type');
        $name = self::clip(self::strip($query, 'ext_name', '/[^\x20-\x7E]/'), 60);
        $version = self::clip(self::strip($query, 'ext_version', '/[^0-9A-Za-z.+-]/'), 30);
        if ($name === '' || $version === '') {
            return '';
        }
        if ($message === 'ext_installed' && $type === 'plugin') {
            return 'Installed ' . $name . ' ' . $version . '. Activate it on the Installed Plugins screen.';
        }
        if ($message === 'ext_installed' && $type === 'theme') {
            return 'Installed ' . $name . ' ' . $version . '. Activate it on the Themes screen.';
        }
        if ($message === 'ext_updated' && $type === 'plugin') {
            return 'Updated ' . $name . ' to ' . $version . '. The previous version was kept as a backup.';
        }

        return '';
    }

    /**
     * @param array<string, mixed> $opts
     */
    private static function shapeOk(string $type, string $slug, array $opts): bool
    {
        if (($type !== 'plugin' && $type !== 'theme') || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $slug) !== 1) {
            return false;
        }
        $only = $opts['only_type'] ?? '';

        return !is_string($only) || $only === '' || $only === $type;
    }

    /**
     * @param array<string, mixed> $catalog
     * @param array<string, mixed> $result
     * @return array<string, string>
     */
    private static function successQuery(
        array $catalog,
        string $type,
        string $slug,
        array $result,
        string $message
    ): array {
        $entry = AP_Ext_Catalog::find($catalog, $type, $slug);
        $name = $slug;
        if (is_array($entry) && isset($entry['name']) && is_string($entry['name']) && $entry['name'] !== '') {
            $name = $entry['name'];
        }
        $version = isset($result['version']) && is_scalar($result['version']) ? (string) $result['version'] : '';

        return [
            'message' => $message,
            'ext_type' => $type,
            'ext_name' => $name,
            'ext_version' => $version,
        ];
    }

    private static function failureNotice(string $code, string $type, bool $update): string
    {
        $fixed = [
            'not_in_catalog' => 'That extension is not in the catalog.',
            'incompatible' => 'That extension needs a newer AgoraPress.',
            'already_installed' => 'That extension is already installed.',
            'not_installed' => 'That extension is not installed.',
            'not_newer' => 'That extension is already up to date.',
            'protected_slug' => 'That name is reserved. Nothing was changed.',
            'catalog_too_old' => 'The catalog is too old to install from. Try again after it refreshes.',
            'busy' => 'Another install is running. Try again in a minute.',
            'lock_failed' => 'The content folder is not writable. Nothing was changed.',
        ];
        if (isset($fixed[$code])) {
            return $fixed[$code];
        }
        if (in_array($code, self::SIGNATURE_CODES, true)) {
            return $update
                ? 'The download failed its signature check. Nothing was changed.'
                : 'The download failed its signature check and was not installed.';
        }
        if ($code === 'network' || $code === 'too_large' || str_starts_with($code, 'http_')) {
            return $update
                ? 'The download could not be fetched. Nothing was changed.'
                : 'The download could not be fetched. Nothing was installed.';
        }
        if (str_starts_with($code, 'install_')) {
            return 'The ' . $type . ' could not be installed. Nothing was changed.';
        }

        return 'The extension could not be installed.';
    }

    /**
     * @param array<string, mixed> $source
     */
    private static function field(array $source, string $key): string
    {
        if (!isset($source[$key]) || !is_scalar($source[$key])) {
            return '';
        }

        return (string) $source[$key];
    }

    /**
     * @param array<string, mixed> $query
     */
    private static function strip(array $query, string $key, string $pattern): string
    {
        $clean = preg_replace($pattern, '', self::field($query, $key));

        return is_string($clean) ? $clean : '';
    }

    private static function clip(string $value, int $max): string
    {
        return substr($value, 0, $max);
    }

    /**
     * @param array<string, string>|null $redirect
     * @return array{
     *   handled: bool,
     *   status: string,
     *   notice: string,
     *   notice_type: string,
     *   redirect_query: array<string, string>|null
     * }
     */
    private static function outcome(
        bool $handled,
        string $status,
        string $notice,
        string $noticeType,
        ?array $redirect = null
    ): array {
        return [
            'handled' => $handled,
            'status' => $status,
            'notice' => $notice,
            'notice_type' => $noticeType,
            'redirect_query' => $redirect,
        ];
    }
}
