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

    /**
     * Search text from the s query: one line, trimmed, clipped to 100 characters.
     */
    public static function querySearch(mixed $raw): string
    {
        return self::queryLine($raw);
    }

    /**
     * Tag text from the tag query. filter() rejects anything that is not a tag slug.
     */
    public static function queryTag(mixed $raw): string
    {
        return self::queryLine($raw);
    }

    /**
     * Cards, GET toolbar, and last-checked line for Add Plugins or Add Themes.
     *
     * Pass rows already run through AP_Ext_Browse::filter(). $view['tags'] is the
     * unfiltered availableTags() list. Omit fetched_at to skip the last-checked line.
     * A non-empty search or tag with no rows uses the filter empty state.
     *
     * @param array<int, mixed>    $rows
     * @param array<string, mixed> $view
     */
    public static function render(
        string $type,
        array $rows,
        int $userId,
        ?AP_DB $db = null,
        array $view = []
    ): string {
        if (!isset(self::CAPS[$type]) || $userId < 1) {
            return '';
        }

        if (!AP_Admin::userCan($userId, self::CAPS[$type], null, $db)) {
            return '';
        }

        $search = self::viewString($view, 'search');
        $tag = self::viewString($view, 'tag');
        $applied = $search !== '' || $tag !== '';
        $tags = self::viewTags($view, $rows);
        $checked = '';
        if (array_key_exists('fetched_at', $view)) {
            $checked = self::lastChecked((int) $view['fetched_at']);
        }

        if ($rows === [] && !$applied) {
            $empty = '<p class="ap-ext-empty">No ' . $type . 's are available yet.</p>';

            return $checked . $empty;
        }

        $html = $checked . self::toolbar($type, $search, $tag, $tags, $userId);
        if ($rows === []) {
            return $html . self::filterMiss($type);
        }

        $html .= '<div class="ap-ext-browse">';
        foreach ($rows as $row) {
            $html .= self::card($type, $row, $userId);
        }
        $html .= '</div>';

        return $html;
    }

    private static function queryLine(mixed $raw): string
    {
        if (!is_string($raw)) {
            return '';
        }
        $text = ap_sanitize_text_field($raw);
        if (mb_strlen($text, 'UTF-8') > 100) {
            return mb_substr($text, 0, 100, 'UTF-8');
        }

        return $text;
    }

    /**
     * @param array<string, mixed> $view
     */
    private static function viewString(array $view, string $key): string
    {
        $value = $view[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * Tag choices for the toolbar. Missing tags fall back to the rows on screen.
     *
     * @param array<string, mixed> $view
     * @param array<int, mixed>    $rows
     * @return list<string>
     */
    private static function viewTags(array $view, array $rows): array
    {
        if (!array_key_exists('tags', $view)) {
            return AP_Ext_Browse::availableTags($rows);
        }
        if (!is_array($view['tags'])) {
            return [];
        }

        $tags = [];
        foreach ($view['tags'] as $tag) {
            if (is_string($tag) && $tag !== '') {
                $tags[] = $tag;
            }
        }

        return $tags;
    }

    /**
     * @param list<string> $tags
     */
    private static function toolbar(string $type, string $search, string $tag, array $tags, int $userId): string
    {
        $action = self::screenUrl($type);
        $placeholder = ap_esc_attr('Search ' . $type . 's');
        $html = '<form method="get" class="ap-ext-filter" action="' . $action . '">';
        $html .= '<input type="search" name="s" value="' . ap_esc_attr($search) . '"';
        $html .= ' placeholder="' . $placeholder . '">';
        if ($tags !== []) {
            $html .= '<select name="tag">';
            $selectedAll = $tag === '' ? ' selected' : '';
            $html .= '<option value=""' . $selectedAll . '>All tags</option>';
            foreach ($tags as $slug) {
                $selected = $slug === $tag ? ' selected' : '';
                $html .= '<option value="' . ap_esc_attr($slug) . '"' . $selected . '>';
                $html .= ap_esc_html($slug) . '</option>';
            }
            $html .= '</select>';
        }
        $html .= '<button type="submit" class="button">Filter</button>';
        $html .= '</form>';
        $html .= self::refreshForm($type, $userId);

        return $html;
    }

    private static function refreshForm(string $type, int $userId): string
    {
        $url = self::screenUrl($type);
        $html = '<form method="post" class="ap-ext-refresh" action="' . $url . '">';
        $html .= ap_nonce_field('ext-refresh-catalog', '_ap_nonce', true, $userId);
        $html .= '<input type="hidden" name="ap_ext_action" value="refresh">';
        $html .= '<input type="hidden" name="ext_type" value="' . ap_esc_attr($type) . '">';
        $html .= '<button type="submit" class="button">Refresh catalog</button>';
        $html .= '</form>';

        return $html;
    }

    private static function filterMiss(string $type): string
    {
        $sentence = 'No ' . $type . 's match that search. ';

        return '<p class="ap-ext-empty">' . $sentence . self::clearLink($type) . '</p>';
    }

    private static function clearLink(string $type): string
    {
        return '<a href="' . self::screenUrl($type) . '">Clear</a>';
    }

    private static function screenUrl(string $type): string
    {
        return ap_esc_url(AP_Admin::url(self::SCREENS[$type]));
    }

    private static function lastChecked(int $fetchedAt): string
    {
        if ($fetchedAt > 0) {
            $stamp = gmdate('Y-m-d H:i', $fetchedAt);

            return '<p class="ap-ext-checked">Last checked: ' . $stamp . ' UTC</p>';
        }

        return '<p class="ap-ext-checked">The catalog has not been fetched yet.</p>';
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

        $html = '<article class="ap-ext-card" id="ap-ext-' . $slug . '" data-slug="' . $slug . '">';
        if ($type === 'theme') {
            $html .= self::themePreview($row);
        }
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

    private const THEME_SCREENSHOT_BASE = 'https://raw.githubusercontent.com/ExtrovertedNerd/'
        . 'AgoraPress-Extensions/master/themes/';

    /**
     * Resolve a safe HTTPS preview thumbnail URL for a theme catalog row, or ''.
     *
     * Uses an explicit screenshot_url or screenshot field when present; if an
     * explicit value fails allowlist/scheme/extension validation, returns ''
     * rather than falling back. When omitted, builds the safe catalog fallback
     * URL for the theme slug.
     *
     * @param array<string, mixed> $row
     */
    public static function themeScreenshotUrl(array $row): string
    {
        $explicit = '';
        if (isset($row['screenshot_url']) && is_string($row['screenshot_url']) && trim($row['screenshot_url']) !== '') {
            $explicit = trim($row['screenshot_url']);
        } elseif (isset($row['screenshot']) && is_string($row['screenshot']) && trim($row['screenshot']) !== '') {
            $explicit = trim($row['screenshot']);
        }

        if ($explicit !== '') {
            return self::isAllowedScreenshotUrl($explicit) ? $explicit : '';
        }

        $slug = is_string($row['slug'] ?? null) ? trim($row['slug']) : '';
        if ($slug === '' || 1 !== preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/', $slug)) {
            return '';
        }

        $fallback = self::THEME_SCREENSHOT_BASE . $slug . '/screenshot.png';

        return self::isAllowedScreenshotUrl($fallback) ? $fallback : '';
    }

    private static function isAllowedScreenshotUrl(string $url): bool
    {
        if (!AP_Ext_Http::urlAllowed($url)) {
            return false;
        }

        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');

        return 1 === preg_match('/\.(?:png|jpe?g|webp)\z/i', $path);
    }

    /**
     * Render the 4:3 theme preview thumbnail or placeholder markup.
     *
     * @param array<string, mixed> $row
     */
    private static function themePreview(array $row): string
    {
        $url = self::themeScreenshotUrl($row);
        $name = is_string($row['name'] ?? null) ? $row['name'] : '';
        $alt = $name !== '' ? $name . ' theme preview' : 'Theme preview';

        $html = '<div class="ap-ext-card-preview">';
        if ($url !== '') {
            $html .= '<img class="ap-ext-card-thumb" src="' . ap_esc_url($url) . '"'
                . ' alt="' . ap_esc_attr($alt) . '"'
                . ' loading="lazy" decoding="async"'
                . ' onerror="this.hidden=true;if(this.nextElementSibling){this.nextElementSibling.hidden=false;}">';
            $html .= '<div class="ap-ext-card-placeholder" hidden aria-hidden="true">No preview available</div>';
        } else {
            $html .= '<div class="ap-ext-card-placeholder" aria-hidden="true">No preview available</div>';
        }
        $html .= '</div>';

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

    /**
     * Update badge and View update link for one installed slug, or ''.
     *
     * A normal catalog load (no force, no refresh) supplies the rows. The badge
     * is returned only when that load is ok and not too old, the row state is
     * update, this user can install the type, and the slug is not protected.
     * Screens pass no public key, so the bundled catalog key is used.
     */
    public static function updateBadge(
        string $type,
        string $slug,
        int $userId,
        ?AP_DB $db = null,
        ?string $pubKeyB64 = null
    ): string {
        if (!isset(self::CAPS[$type]) || $userId < 1 || $slug === '') {
            return '';
        }

        if (in_array($slug, AP_Theme_Installer::PROTECTED_SLUGS, true)) {
            return '';
        }

        if (!AP_Admin::userCan($userId, self::CAPS[$type], null, $db)) {
            return '';
        }

        $key = $pubKeyB64 === '' ? null : $pubKeyB64;
        $load = AP_Ext_Catalog_Store::load($db, false, null, null, $key);
        if (empty($load['ok']) || !empty($load['too_old'])) {
            return '';
        }

        $listKey = $type === 'plugin' ? 'plugins' : 'themes';
        $entries = $load[$listKey] ?? [];
        if (!is_array($entries)) {
            return '';
        }

        $installed = $type === 'plugin'
            ? AP_Plugin_Installer::listInstalled()
            : AP_Ext_Browse::installedThemes();
        $apVersion = defined('AP_VERSION') ? (string) AP_VERSION : '';
        foreach (AP_Ext_Browse::rows($entries, $installed, $apVersion) as $row) {
            if (!is_array($row) || ($row['slug'] ?? '') !== $slug) {
                continue;
            }

            return ($row['state'] ?? '') === 'update' ? self::badgeHtml($type, $slug) : '';
        }

        return '';
    }

    private static function badgeHtml(string $type, string $slug): string
    {
        $url = AP_Admin::url(self::SCREENS[$type], ['s' => $slug]) . '#ap-ext-' . $slug;
        $html = '<span class="ap-badge">Update available</span> ';
        $html .= '<a href="' . ap_esc_url($url) . '">View update</a>';

        return $html;
    }
}
