<?php

/**
 * Tools — Short links (/go/<slug>).
 *
 * Lists vanity links and handles create, edit, activate, deactivate, and
 * delete. Cap: manage_options (administrators).
 *
 * Define AP_ANALYTICS_LINKS_LIBRARY before including this file to load
 * {@see AP_Admin_Analytics_Links} without rendering the screen.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

if (!class_exists('AP_Admin_Analytics_Links', false)) {
    /**
     * ACP short-link list, forms, and nonce-protected mutations.
     */
    class AP_Admin_Analytics_Links
    {
        /** Capability required to view and change short links. */
        public const CAPABILITY = 'manage_options';

        /** POST field that selects save, activate, deactivate, or delete. */
        public const ACTION_FIELD = 'ap_analytics_link_action';

        /** Nonce action for the create / edit form. */
        public const NONCE_SAVE = 'ap_analytics_link_save';

        /** Nonce action prefix for activate (suffix `:slug`). */
        public const NONCE_ACTIVATE = 'ap_analytics_link_activate';

        /** Nonce action prefix for deactivate (suffix `:slug`). */
        public const NONCE_DEACTIVATE = 'ap_analytics_link_deactivate';

        /** Nonce action prefix for delete (suffix `:slug`). */
        public const NONCE_DELETE = 'ap_analytics_link_delete';

        /**
         * Whether the request is a short-link form POST.
         *
         * @param array<string, mixed> $post   Typically $_POST.
         * @param array<string, mixed> $server Typically $_SERVER.
         */
        public static function isMutationPost(array $post = [], array $server = []): bool
        {
            if ($post === [] && isset($_POST) && is_array($_POST)) {
                $post = $_POST;
            }
            if ($server === [] && isset($_SERVER) && is_array($_SERVER)) {
                $server = $_SERVER;
            }
            $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
            if ($method !== 'POST') {
                return false;
            }

            return isset($post[self::ACTION_FIELD]);
        }

        /**
         * Apply a short-link form POST.
         *
         * @param array<string, mixed> $post
         *
         * @return array{ok: bool, error: string, message_key: string, form: array<string, string>}
         */
        public static function handlePost(array $post, ?int $userId, ?AP_DB $db): array
        {
            if ($userId === null && function_exists('ap_get_current_user_id')) {
                $userId = (int) ap_get_current_user_id();
            }
            $userId = (int) ($userId ?? 0);
            $form = self::formFromPost($post);

            if (!self::userCanManage($userId, $db)) {
                return self::fail('You do not have permission to manage short links.', $form);
            }
            if (!class_exists('AP_Analytics_Links', false)) {
                return self::fail('Short links are not available.', $form);
            }

            $action = strtolower(trim((string) ($post[self::ACTION_FIELD] ?? '')));

            return match ($action) {
                'save' => self::handleSave($post, $userId, $db, $form),
                'activate' => self::handleActive($post, $userId, $db, true),
                'deactivate' => self::handleActive($post, $userId, $db, false),
                'delete' => self::handleDelete($post, $userId, $db),
                default => self::fail('Unknown short link action.', $form),
            };
        }

        /**
         * Success notice for a redirect `message` key. Empty when unknown.
         */
        public static function flashMessage(string $key): string
        {
            $key = strtolower(trim($key));

            return match ($key) {
                'link_created' => 'Short link created.',
                'link_updated' => 'Short link updated.',
                'link_activated' => 'Short link activated.',
                'link_deactivated' => 'Short link deactivated.',
                'link_deleted' => 'Short link deleted.',
                default => '',
            };
        }

        /**
         * Public `/go/<slug>` URL for a slug.
         */
        public static function shortUrl(string $slug, ?AP_DB $db = null): string
        {
            $slug = strtolower(trim($slug));
            $path = 'go/' . $slug;
            if (function_exists('ap_home_url')) {
                try {
                    $url = ap_home_url($path, $db);
                } catch (Throwable) {
                    $url = '';
                }
                if (is_string($url) && $url !== '') {
                    return $url;
                }
            }

            return '/' . $path;
        }

        /**
         * Recorded hits for this slug in the last 30 calendar days, including today.
         *
         * The window matches the Analytics summary: start of the day 29 days
         * before `$now` through the start of the next day.
         */
        public static function hitsInLast30Days(string $slug, ?AP_DB $db = null, ?int $now = null): int
        {
            $slug = strtolower(trim($slug));
            if ($slug === '' || preg_match('/^[a-z0-9_-]{1,64}$/', $slug) !== 1) {
                return 0;
            }
            if (!$db instanceof AP_DB) {
                return 0;
            }

            $now = ($now !== null && $now > 0) ? $now : time();
            $since = date('Y-m-d 00:00:00', $now - (29 * 86400));
            $until = date('Y-m-d 00:00:00', $now + 86400);

            try {
                $table = $db->quoteIdentifier($db->table('analytics_hits'));
                $slugCol = $db->quoteIdentifier('go_slug');
                $timeCol = $db->quoteIdentifier('hit_time');
                $sql = 'SELECT COUNT(*) FROM ' . $table
                    . ' WHERE ' . $slugCol . ' = ? AND ' . $timeCol . ' >= ? AND ' . $timeCol . ' < ?';
                $n = $db->getVar($sql, [$slug, $since, $until]);
            } catch (Throwable) {
                return 0;
            }

            return max(0, (int) $n);
        }

        /**
         * Screen body: editor, error, and the links table. Output is escaped.
         *
         * @param array<string, mixed> $query Request query (uses `edit`).
         * @param array<string, mixed> $form  Posted values to redisplay. Empty loads `edit`.
         */
        public static function renderPage(
            ?AP_DB $db,
            array $query,
            array $form,
            string $error,
            int $userId,
            ?int $now = null
        ): string {
            $editor = self::editorState($db, $query, $form);
            $links = ($db instanceof AP_DB && class_exists('AP_Analytics_Links', false))
                ? AP_Analytics_Links::listLinks($db)
                : [];

            $html = '<div class="ap-page-header"><h1>Short links</h1></div>';
            $html .= '<p class="ap-analytics-links-intro">';
            $html .= self::escHtml(
                'Vanity URLs under /go/ record one hit, then redirect to the destination you set here.'
            );
            $html .= ' <a href="' . self::escUrl(self::analyticsUrl()) . '">';
            $html .= self::escHtml('Analytics');
            $html .= '</a></p>';

            if ($error !== '') {
                $html .= '<div class="ap-notice ap-notice--error ap-analytics-link-error" role="alert"><p>';
                $html .= self::escHtml($error);
                $html .= '</p></div>';
            }

            $html .= self::renderEditor($editor, $userId);
            $html .= self::renderTable($links, $db, $userId, $now);

            return $html;
        }

        /**
         * @param array<string, mixed> $post
         * @param array<string, string> $form
         *
         * @return array{ok: bool, error: string, message_key: string, form: array<string, string>}
         */
        private static function handleSave(array $post, int $userId, ?AP_DB $db, array $form): array
        {
            if (!self::nonceOk($post, self::NONCE_SAVE, $userId)) {
                return self::fail('Security check failed. Please try again.', $form);
            }

            $existing = AP_Analytics_Links::getBySlug((string) ($post['slug'] ?? ''), $db);
            $data = [
                'slug' => $post['slug'] ?? '',
                'destination' => $post['destination'] ?? '',
                'utm_source' => $post['utm_source'] ?? '',
                'utm_medium' => $post['utm_medium'] ?? '',
                'utm_campaign' => $post['utm_campaign'] ?? '',
                'utm_content' => $post['utm_content'] ?? '',
            ];
            if (array_key_exists('is_active', $post)) {
                $data['is_active'] = $post['is_active'];
            }

            $saved = AP_Analytics_Links::saveLink($data, $db);
            if (empty($saved['ok'])) {
                $message = (string) ($saved['error'] ?? '');
                if ($message === '') {
                    $message = 'Could not save the short link.';
                }

                return self::fail($message, $form);
            }

            return [
                'ok' => true,
                'error' => '',
                'message_key' => $existing === null ? 'link_created' : 'link_updated',
                'form' => [],
            ];
        }

        /**
         * @param array<string, mixed> $post
         *
         * @return array{ok: bool, error: string, message_key: string, form: array<string, string>}
         */
        private static function handleActive(array $post, int $userId, ?AP_DB $db, bool $active): array
        {
            $form = self::formFromPost($post);
            $slug = self::postedSlug($post);
            if ($slug === '') {
                return self::fail(self::slugError(), $form);
            }

            $nonceAction = ($active ? self::NONCE_ACTIVATE : self::NONCE_DEACTIVATE) . ':' . $slug;
            if (!self::nonceOk($post, $nonceAction, $userId)) {
                return self::fail('Security check failed. Please try again.', $form);
            }

            $link = AP_Analytics_Links::getBySlug($slug, $db);
            if ($link === null) {
                return self::fail('Short link not found.', $form);
            }

            $saved = AP_Analytics_Links::saveLink([
                'slug' => $link['slug'],
                'destination' => $link['destination'],
                'utm_source' => $link['utm_source'],
                'utm_medium' => $link['utm_medium'],
                'utm_campaign' => $link['utm_campaign'],
                'utm_content' => $link['utm_content'],
                'is_active' => $active ? '1' : '0',
            ], $db);
            if (empty($saved['ok'])) {
                $message = (string) ($saved['error'] ?? '');
                if ($message === '') {
                    $message = 'Could not save the short link.';
                }

                return self::fail($message, $form);
            }

            return [
                'ok' => true,
                'error' => '',
                'message_key' => $active ? 'link_activated' : 'link_deactivated',
                'form' => [],
            ];
        }

        /**
         * @param array<string, mixed> $post
         *
         * @return array{ok: bool, error: string, message_key: string, form: array<string, string>}
         */
        private static function handleDelete(array $post, int $userId, ?AP_DB $db): array
        {
            $form = self::formFromPost($post);
            $slug = self::postedSlug($post);
            if ($slug === '') {
                return self::fail(self::slugError(), $form);
            }
            if (!self::nonceOk($post, self::NONCE_DELETE . ':' . $slug, $userId)) {
                return self::fail('Security check failed. Please try again.', $form);
            }
            if (!AP_Analytics_Links::deleteLink($slug, $db)) {
                return self::fail('Short link not found.', $form);
            }

            return [
                'ok' => true,
                'error' => '',
                'message_key' => 'link_deleted',
                'form' => [],
            ];
        }

        /**
         * @param array<string, string> $form
         *
         * @return array{ok: bool, error: string, message_key: string, form: array<string, string>}
         */
        private static function fail(string $error, array $form): array
        {
            return [
                'ok' => false,
                'error' => $error,
                'message_key' => '',
                'form' => $form,
            ];
        }

        /**
         * @param array<string, mixed> $query
         * @param array<string, mixed> $form
         *
         * @return array<string, string>
         */
        private static function editorState(?AP_DB $db, array $query, array $form): array
        {
            $state = self::blankForm();
            if ($form !== []) {
                return array_merge($state, self::formFromPost($form));
            }

            $edit = trim((string) ($query['edit'] ?? ''));
            if ($edit === '' || !$db instanceof AP_DB || !class_exists('AP_Analytics_Links', false)) {
                return $state;
            }

            $link = AP_Analytics_Links::getBySlug($edit, $db);
            if ($link === null) {
                return $state;
            }

            return self::formFromLink($link);
        }

        /**
         * @param array<string, string> $editor
         */
        private static function renderEditor(array $editor, int $userId): string
        {
            $editing = ($editor['editing'] ?? '0') === '1';
            $heading = $editing ? 'Edit short link' : 'Create short link';
            $submit = $editing ? 'Save short link' : 'Create short link';
            $slugAttrs = $editing ? ' readonly' : '';
            $checked = self::isChecked($editor['is_active'] ?? '1') ? ' checked' : '';

            $html = '<section class="ap-metabox ap-analytics-link-editor"'
                . ' aria-labelledby="ap-analytics-link-editor-title">';
            $html .= '<h2 id="ap-analytics-link-editor-title" class="ap-metabox-title">'
                . self::escHtml($heading) . '</h2>';
            $html .= '<div class="ap-metabox-body">';
            $html .= '<form method="post" action="" class="ap-form ap-analytics-link-form">';
            $html .= self::nonceField(self::NONCE_SAVE, $userId);
            $html .= '<input type="hidden" name="' . self::escAttr(self::ACTION_FIELD) . '" value="save">';
            if ($editing) {
                $html .= '<input type="hidden" name="ap_link_editing" value="1">';
            }
            $html .= self::textField('slug', 'Slug', $editor['slug'] ?? '', $slugAttrs);
            $html .= self::textField('destination', 'Destination', $editor['destination'] ?? '', '');
            $html .= self::textField('utm_source', 'Source', $editor['utm_source'] ?? '', '');
            $html .= self::textField('utm_medium', 'Medium', $editor['utm_medium'] ?? '', '');
            $html .= self::textField('utm_campaign', 'Campaign', $editor['utm_campaign'] ?? '', '');
            $html .= self::textField('utm_content', 'Content', $editor['utm_content'] ?? '', '');
            $html .= '<p class="ap-field">';
            $html .= '<input type="hidden" name="is_active" value="0">';
            $html .= '<label><input type="checkbox" name="is_active" value="1"' . $checked . '> ';
            $html .= self::escHtml('Active') . '</label></p>';
            $html .= '<p class="ap-form-actions"><button type="submit" class="button button-primary">';
            $html .= self::escHtml($submit) . '</button></p>';
            $html .= '</form></div></section>';

            return $html;
        }

        /**
         * @param list<array<string, mixed>> $links
         */
        private static function renderTable(array $links, ?AP_DB $db, int $userId, ?int $now): string
        {
            $html = '<section class="ap-metabox ap-analytics-links" aria-labelledby="ap-analytics-links-title">';
            $html .= '<h2 id="ap-analytics-links-title" class="ap-metabox-title">Links</h2>';
            $html .= '<div class="ap-metabox-body">';
            if ($links === []) {
                $html .= '<p class="ap-muted ap-analytics-links-empty">No short links yet.</p>';
                $html .= '</div></section>';

                return $html;
            }

            $html .= '<div class="ap-table-scroll"><table class="ap-table ap-analytics-links-table">';
            $html .= '<thead><tr>';
            foreach (['Slug', 'Short URL', 'Destination', 'Tags', 'Active', 'Hits (30 days)', 'Actions'] as $label) {
                $class = ($label === 'Hits (30 days)') ? ' class="ap-num"' : '';
                $html .= '<th scope="col"' . $class . '>' . self::escHtml($label) . '</th>';
            }
            $html .= '</tr></thead><tbody>';
            foreach ($links as $link) {
                $html .= self::renderRow($link, $db, $userId, $now);
            }
            $html .= '</tbody></table></div></div></section>';

            return $html;
        }

        /**
         * @param array<string, mixed> $link
         */
        private static function renderRow(array $link, ?AP_DB $db, int $userId, ?int $now): string
        {
            $slug = (string) ($link['slug'] ?? '');
            $destination = (string) ($link['destination'] ?? '');
            $active = (int) ($link['is_active'] ?? 0) === 1;
            $hits = self::hitsInLast30Days($slug, $db, $now);
            $short = self::shortUrl($slug, $db);
            $editUrl = self::screenUrl(['edit' => $slug]);

            $html = '<tr>';
            $html .= '<td><code class="ap-analytics-link-slug">' . self::escHtml($slug) . '</code></td>';
            $html .= '<td><a class="ap-analytics-link-url" href="' . self::escUrl($short) . '">'
                . self::escHtml($short) . '</a></td>';
            $html .= '<td><code class="ap-analytics-link-destination">'
                . self::escHtml($destination) . '</code></td>';
            $html .= '<td class="ap-analytics-link-tags">' . self::escHtml(self::tagsLabel($link)) . '</td>';
            $html .= '<td class="ap-analytics-link-active">'
                . self::escHtml($active ? 'Active' : 'Inactive') . '</td>';
            $html .= '<td class="ap-num ap-analytics-link-hits">' . $hits . '</td>';
            $html .= '<td class="ap-analytics-link-actions">';
            $html .= '<a href="' . self::escUrl($editUrl) . '">Edit</a> ';
            $html .= self::renderFlagForm($slug, $active, $userId);
            $html .= ' ';
            $html .= self::renderDeleteForm($slug, $userId);
            $html .= '</td></tr>';

            return $html;
        }

        private static function renderFlagForm(string $slug, bool $active, int $userId): string
        {
            $action = $active ? 'deactivate' : 'activate';
            $nonce = ($active ? self::NONCE_DEACTIVATE : self::NONCE_ACTIVATE) . ':' . $slug;
            $label = $active ? 'Deactivate' : 'Activate';

            $html = '<form method="post" action="" class="ap-analytics-link-flag-form">';
            $html .= self::nonceField($nonce, $userId);
            $html .= '<input type="hidden" name="' . self::escAttr(self::ACTION_FIELD) . '" value="'
                . self::escAttr($action) . '">';
            $html .= '<input type="hidden" name="slug" value="' . self::escAttr($slug) . '">';
            $html .= '<button type="submit" class="button">' . self::escHtml($label) . '</button>';
            $html .= '</form>';

            return $html;
        }

        private static function renderDeleteForm(string $slug, int $userId): string
        {
            $html = '<form method="post" action="" class="ap-analytics-link-delete-form">';
            $html .= self::nonceField(self::NONCE_DELETE . ':' . $slug, $userId);
            $html .= '<input type="hidden" name="' . self::escAttr(self::ACTION_FIELD) . '" value="delete">';
            $html .= '<input type="hidden" name="slug" value="' . self::escAttr($slug) . '">';
            $html .= '<button type="submit" class="button">Delete</button>';
            $html .= '</form>';

            return $html;
        }

        private static function textField(string $name, string $label, string $value, string $extraAttrs): string
        {
            $id = 'ap-link-' . $name;
            $html = '<p class="ap-field">';
            $html .= '<label for="' . self::escAttr($id) . '">' . self::escHtml($label) . '</label> ';
            $html .= '<input type="text" name="' . self::escAttr($name) . '" id="' . self::escAttr($id) . '" value="'
                . self::escAttr($value) . '"' . $extraAttrs . '>';
            $html .= '</p>';

            return $html;
        }

        /**
         * @param array<string, mixed> $link
         */
        private static function tagsLabel(array $link): string
        {
            $parts = [];
            foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content'] as $key) {
                $value = trim((string) ($link[$key] ?? ''));
                $parts[] = $value !== '' ? $value : '—';
            }

            return implode(' / ', $parts);
        }

        /**
         * @return array<string, string>
         */
        private static function blankForm(): array
        {
            return [
                'slug' => '',
                'destination' => '',
                'utm_source' => '',
                'utm_medium' => '',
                'utm_campaign' => '',
                'utm_content' => '',
                'is_active' => '1',
                'editing' => '0',
            ];
        }

        /**
         * @param array<string, mixed> $post
         *
         * @return array<string, string>
         */
        private static function formFromPost(array $post): array
        {
            $form = self::blankForm();
            foreach (['slug', 'destination', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content'] as $key) {
                if (array_key_exists($key, $post)) {
                    $form[$key] = is_string($post[$key]) ? $post[$key] : '';
                }
            }
            if (array_key_exists('is_active', $post)) {
                $form['is_active'] = self::isChecked($post['is_active']) ? '1' : '0';
            }
            $editing = (string) ($post['ap_link_editing'] ?? '');
            if ($editing !== '1') {
                $editing = (string) ($post['editing'] ?? '');
            }
            if ($editing === '1') {
                $form['editing'] = '1';
            }

            return $form;
        }

        /**
         * @param array<string, mixed> $link
         *
         * @return array<string, string>
         */
        private static function formFromLink(array $link): array
        {
            return [
                'slug' => (string) ($link['slug'] ?? ''),
                'destination' => (string) ($link['destination'] ?? ''),
                'utm_source' => (string) ($link['utm_source'] ?? ''),
                'utm_medium' => (string) ($link['utm_medium'] ?? ''),
                'utm_campaign' => (string) ($link['utm_campaign'] ?? ''),
                'utm_content' => (string) ($link['utm_content'] ?? ''),
                'is_active' => (int) ($link['is_active'] ?? 0) === 1 ? '1' : '0',
                'editing' => '1',
            ];
        }

        /**
         * @param array<string, mixed> $post
         */
        private static function postedSlug(array $post): string
        {
            $slug = strtolower(trim((string) ($post['slug'] ?? '')));
            if (preg_match('/^[a-z0-9_-]{1,64}$/', $slug) !== 1) {
                return '';
            }

            return $slug;
        }

        /**
         * @param array<string, mixed> $post
         */
        private static function nonceOk(array $post, string $action, int $userId): bool
        {
            $nonce = (string) ($post['_ap_nonce'] ?? '');
            if ($nonce === '' || !function_exists('ap_check_nonce')) {
                return false;
            }

            return ap_check_nonce($nonce, $action, $userId > 0 ? $userId : null);
        }

        private static function userCanManage(int $userId, ?AP_DB $db): bool
        {
            if ($userId <= 0) {
                return false;
            }
            if (class_exists('AP_Admin', false)) {
                return AP_Admin::userCan($userId, self::CAPABILITY, null, $db);
            }
            if (class_exists('AP_Roles', false)) {
                return AP_Roles::userCan($userId, self::CAPABILITY, null, $db);
            }
            if (function_exists('ap_user_can')) {
                return ap_user_can($userId, self::CAPABILITY, null, $db);
            }

            return false;
        }

        private static function nonceField(string $action, int $userId): string
        {
            if (!function_exists('ap_nonce_field')) {
                return '';
            }

            return ap_nonce_field($action, '_ap_nonce', false, $userId > 0 ? $userId : null);
        }

        private static function analyticsUrl(): string
        {
            if (class_exists('AP_Admin', false)) {
                return AP_Admin::url('analytics.php');
            }

            return 'analytics.php';
        }

        /**
         * @param array<string, scalar|null> $query
         */
        private static function screenUrl(array $query = []): string
        {
            if (class_exists('AP_Admin', false)) {
                return AP_Admin::url('analytics-links.php', $query);
            }

            $url = 'analytics-links.php';
            if ($query !== []) {
                $url .= '?' . http_build_query($query);
            }

            return $url;
        }

        private static function isChecked(mixed $value): bool
        {
            if ($value === true || $value === 1 || $value === '1') {
                return true;
            }
            if (!is_string($value)) {
                return false;
            }

            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on', 'active'], true);
        }

        private static function slugError(): string
        {
            return 'Enter a slug using lowercase letters, digits, underscores, or hyphens (1-64 characters).';
        }

        private static function escHtml(string $text): string
        {
            if (function_exists('ap_esc_html')) {
                return ap_esc_html($text);
            }

            return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        private static function escAttr(string $text): string
        {
            if (function_exists('ap_esc_attr')) {
                return ap_esc_attr($text);
            }

            return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        private static function escUrl(string $url): string
        {
            if (function_exists('ap_esc_url')) {
                return ap_esc_url($url);
            }

            return htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    }
}

if (defined('AP_ANALYTICS_LINKS_LIBRARY') && AP_ANALYTICS_LINKS_LIBRARY) {
    return;
}

require_once __DIR__ . '/admin-bootstrap.php';

// Cap: manage_options (administrators only).
AP_Admin::requireCapability('manage_options');

$db = ap_db();
$userId = (int) ap_get_current_user_id();
AP_Admin::consumeQueryNotice();

$error = '';
$form = [];
if (AP_Admin_Analytics_Links::isMutationPost()) {
    $result = AP_Admin_Analytics_Links::handlePost($_POST, $userId, $db);
    if (!empty($result['ok'])) {
        AP_Admin::redirect(AP_Admin::url('analytics-links.php', [
            'message' => (string) ($result['message_key'] ?? 'link_updated'),
        ]));
    }
    $error = (string) ($result['error'] ?? '');
    if (isset($result['form']) && is_array($result['form'])) {
        $form = $result['form'];
    }
}

$flash = AP_Admin_Analytics_Links::flashMessage((string) ($_GET['message'] ?? ''));
if ($flash !== '') {
    AP_Admin::addNotice($flash, 'success');
}

$ap_admin_title = 'Short links';
$ap_admin_screen = 'analytics';
$ap_admin_body_class = 'ap-analytics-links';
require __DIR__ . '/admin-header.php';
echo AP_Admin_Analytics_Links::renderPage($db, $_GET, $form, $error, $userId); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in renderPage
require __DIR__ . '/admin-footer.php';
