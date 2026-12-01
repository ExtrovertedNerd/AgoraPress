<?php

/**
 * Admin extension browse render.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Admin_Ext_Browse
{
    private const CAPS = [
        'plugin' => 'install_plugins',
        'theme'  => 'install_themes',
    ];

    private const SCREENS = [
        'plugin' => 'plugin-install.php',
        'theme'  => 'theme-install.php',
    ];

    public static function render(
        string $type,
        array $rows,
        int $userId,
        ?AP_DB $db = null
    ): string {
        if (!isset(self::CAPS[$type]) || $userId < 1) {
            return '';
        }

        if (!AP_Admin::userCan($userId, self::CAPS[$type], null, $db)) {
            return '';
        }

        if ($rows === []) {
            return '<p class="ap-ext-empty">No ' . $type . 's are available yet.</p>';
        }

        $html = '<div class="ap-ext-browse">';
        foreach ($rows as $row) {
            $html .= self::card($type, $row, $userId);
        }
        $html .= '</div>';

        return $html;
    }

    private static function card(
        string $type,
        array $row,
        int $userId
    ): string {
        $slug = ap_esc_attr($row['slug']);
        $name = ap_esc_html($row['name']);
        $version = ap_esc_html($row['version']);
        $desc = $row['description'] ?? '';
        $license = $row['license'] ?? '';
        $state = $row['state'] ?? 'available';

        $html = '<article class="ap-ext-card" data-slug="' . $slug . '">';
        $html .= '<h3>' . $name . '</h3>';
        $html .= '<p class="ap-ext-version">Version ' . $version . '</p>';

        if ($desc !== '') {
            $html .= '<p class="ap-ext-description">' . ap_esc_html($desc) . '</p>';
        }

        if ($license !== '') {
            $html .= '<p class="ap-ext-license">' . ap_esc_html($license) . '</p>';
        }

        switch ($state) {
            case 'installed':
                $instVer = ap_esc_html($row['installed_version']);
                $html .= '<p class="ap-ext-state">Installed (' . $instVer . ')</p>';
                break;
            case 'update':
                $instV = ap_esc_html((string) ($row['installed_version'] ?? ''));
                if ($type === 'theme') {
                    $html .= '<p class="ap-ext-state">Installed (' . $instV . ')</p>';
                    break;
                }
                $msg = 'Update available: ' . $instV . ' installed, ' . $version . ' available';
                $html .= '<p class="ap-ext-state">' . $msg . '</p>';
                $html .= self::form(
                    $type,
                    (string) $row['slug'],
                    'update',
                    'Update to ' . (string) $row['version'],
                    $userId
                );
                break;
            case 'incompatible':
                $req = ap_esc_html($row['requires']);
                $html .= '<p class="ap-ext-state">Requires AgoraPress ' . $req . ' or newer</p>';
                break;
            default:
                $html .= self::form($type, $row['slug'], 'install', 'Install', $userId);
                break;
        }

        $html .= '</article>';

        return $html;
    }

    private static function form(
        string $type,
        string $slug,
        string $action,
        string $label,
        int $userId
    ): string {
        $url = ap_esc_url(AP_Admin::url(self::SCREENS[$type]));
        $nonceAction = 'ext-' . $action . '_' . $type . '_' . $slug;
        $escapedSlug = ap_esc_attr($slug);
        $escapedAction = ap_esc_attr($action);
        $escapedType = ap_esc_attr($type);
        $escapedLabel = ap_esc_html($label);

        $html = '<form method="post" action="' . $url . '">';
        $html .= ap_nonce_field($nonceAction, '_ap_nonce', true, $userId);
        $html .= '<input type="hidden" name="ap_ext_action" value="' . $escapedAction . '">';
        $html .= '<input type="hidden" name="ext_type" value="' . $escapedType . '">';
        $html .= '<input type="hidden" name="ext_slug" value="' . $escapedSlug . '">';
        $html .= '<button type="submit" class="button button-primary">' . $escapedLabel . '</button>';
        $html .= '</form>';

        return $html;
    }

    public static function statusNotice(array $load): string
    {
        $securityCodes = [
            'bad_signature', 'bad_global_signature', 'key_id_mismatch',
            'unsupported_algorithm', 'wrong_signature_scope', 'bad_format',
            'bad_key', 'generated_at_mismatch', 'bad_json',
        ];

        if ($load['ok']) {
            if ($load['too_old']) {
                return '<div class="ap-notice ap-notice--warning ap-ext-notice">'
                    . 'The catalog has not been refreshed for over 7 days. '
                    . 'Installs and updates are paused until it can be refreshed.'
                    . '</div>';
            }

            if (!$load['stale']) {
                return '';
            }

            $code = (string) ($load['error'] ?? '');
            $isSecurity = in_array($code, $securityCodes, true) || $code === 'catalog_rollback';
            $why = $isSecurity
                ? 'The newest catalog failed a security check and was ignored.'
                : 'The catalog server could not be reached just now.';

            return '<div class="ap-notice ap-notice--warning ap-ext-notice">'
                . 'Showing the last saved catalog. ' . $why . '</div>';
        }

        $code = (string) ($load['error'] ?? '');
        $reason = '';

        if ($code === 'network' || $code === 'too_large' || str_starts_with($code, 'http_')) {
            $reason = 'The catalog server could not be reached.';
        } elseif (in_array($code, $securityCodes, true)) {
            $reason = 'The catalog failed its signature check and was ignored.';
        } elseif ($code === 'catalog_rollback') {
            $reason = 'The server sent an older catalog than one already seen, so it was ignored.';
        } elseif ($code === 'unsupported_version') {
            $reason = 'This catalog needs a newer AgoraPress.';
        } elseif ($code === 'sodium_missing') {
            $reason = 'This server needs the PHP sodium extension to verify extensions.';
        } else {
            $reason = 'The catalog could not be verified.';
        }

        return '<div class="ap-notice ap-notice--error ap-ext-notice">'
            . 'The extension catalog could not be loaded. '
            . ap_esc_html($reason) . '</div>';
    }
}
