<?php

/**
 * AgoraPress front-end template tags.
 *
 * Classic WordPress-inspired helpers for themes: title, content, permalink,
 * date, author, body class, and site identity. Prefer these in core themes;
 * the Classic WP Theme Compatibility Layer (Phase 4) will alias bare WP names.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

// -----------------------------------------------------------------------------
// Loop post resolution
// -----------------------------------------------------------------------------

/**
 * Current post in the loop / singular view, or null.
 */
function ap_get_post_in_loop(): ?AP_Post
{
    if (isset($GLOBALS['ap_post']) && $GLOBALS['ap_post'] instanceof AP_Post) {
        return $GLOBALS['ap_post'];
    }
    if (isset($GLOBALS['ap_query']) && $GLOBALS['ap_query'] instanceof AP_Query) {
        $q = $GLOBALS['ap_query'];
        if ($q->post instanceof AP_Post) {
            return $q->post;
        }
    }

    return null;
}

/**
 * Current post ID, or 0.
 */
function ap_get_the_ID(): int
{
    $post = ap_get_post_in_loop();

    return $post instanceof AP_Post ? (int) $post->ID : 0;
}

/**
 * Echo the current post ID.
 */
function ap_the_ID(): void
{
    echo (string) ap_get_the_ID();
}

// -----------------------------------------------------------------------------
// Title
// -----------------------------------------------------------------------------

/**
 * Title for a post or the current loop post (unescaped).
 */
function ap_get_the_title(AP_Post|int|null $post = null): string
{
    $obj = ap_resolve_template_post($post);

    return $obj instanceof AP_Post ? (string) $obj->post_title : '';
}

/**
 * Echo the post title (escaped for HTML by default).
 *
 * @param string               $before Markup before the title.
 * @param string               $after  Markup after the title.
 * @param AP_Post|int|null     $post   Optional post; null = current.
 */
function ap_the_title(string $before = '', string $after = '', AP_Post|int|null $post = null): void
{
    $title = ap_get_the_title($post);
    if ($title === '') {
        return;
    }
    echo $before . ap_esc_html($title) . $after;
}

// -----------------------------------------------------------------------------
// Content / excerpt
// -----------------------------------------------------------------------------

/**
 * Post content (raw from DB; themes should escape or trust filtered HTML later).
 */
function ap_get_the_content(AP_Post|int|null $post = null): string
{
    $obj = ap_resolve_template_post($post);
    if (!$obj instanceof AP_Post) {
        return '';
    }
    // AP-095: a locked post has no public body until its password is entered.
    if (AP_Post::passwordRequired($obj)) {
        return '';
    }

    return (string) $obj->post_content;
}

/**
 * Whether the current (or given) post is locked behind a password for this request.
 */
function ap_post_password_required(AP_Post|int|null $post = null): bool
{
    $obj = ap_resolve_template_post($post);

    return $obj instanceof AP_Post && AP_Post::passwordRequired($obj);
}

/**
 * Password form HTML for the current (or given) post (AP-095).
 */
function ap_get_the_password_form(AP_Post|int|null $post = null): string
{
    $obj = ap_resolve_template_post($post);
    if (!$obj instanceof AP_Post) {
        return '';
    }
    $error = isset($_GET['postpass_error']) && (string) $_GET['postpass_error'] === '1';

    return AP_Post::passwordForm($obj, $error);
}

/**
 * Echo post content.
 *
 * Runs the `ap_the_content` filter (core formats Markdown/BBCode/HTML via
 * {@see AP_Content_Format}, then expands shortcodes). When no filter is
 * available, falls back to the same pipeline directly.
 *
 * Does not load {@see ap_comments_template()}. Themes that want a comment
 * list and form call that helper themselves (Agora `single.php` does).
 */
function ap_the_content(AP_Post|int|null $post = null): void
{
    if (ap_post_password_required($post)) {
        echo ap_get_the_password_form($post);

        return;
    }
    $content = ap_get_the_content($post);
    if ($content === '') {
        return;
    }

    if (function_exists('ap_apply_filters')) {
        $filtered = ap_apply_filters('ap_the_content', $content, $post);
        if (is_string($filtered)) {
            $content = $filtered;
        }
    } elseif (class_exists('AP_Content_Format', false)) {
        $content = AP_Content_Format::format($content, ['mode' => 'auto', 'context' => 'post']);
        if (class_exists('AP_Shortcode', false)) {
            $content = AP_Shortcode::doShortcode($content);
        }
    } elseif (class_exists('AP_Shortcode', false)) {
        $content = AP_Shortcode::formatContent($content);
    } else {
        $content = nl2br(ap_esc_html($content), false);
    }

    echo $content;
}

/**
 * Excerpt, or auto-trimmed content when empty.
 */
function ap_get_the_excerpt(AP_Post|int|null $post = null, int $words = 55): string
{
    $obj = ap_resolve_template_post($post);
    if (!$obj instanceof AP_Post) {
        return '';
    }

    if (AP_Post::passwordRequired($obj)) {
        return AP_Post::PASSWORD_PROTECTED_LABEL;
    }

    $excerpt = trim((string) $obj->post_excerpt);
    if ($excerpt !== '') {
        if (function_exists('ap_strip_spoilers')) {
            $excerpt = trim(ap_strip_spoilers($excerpt));
        }

        return $excerpt;
    }

    $text = (string) $obj->post_content;
    if (function_exists('ap_strip_spoilers')) {
        $text = ap_strip_spoilers($text);
    }
    $text = trim(ap_strip_all_tags($text));
    if ($text === '') {
        return '';
    }

    $parts = preg_split('/\s+/u', $text, $words + 1) ?: [];
    if (count($parts) > $words) {
        $parts = array_slice($parts, 0, $words);

        return implode(' ', $parts) . '…';
    }

    return implode(' ', $parts);
}

/**
 * Echo the excerpt (HTML-escaped).
 */
function ap_the_excerpt(AP_Post|int|null $post = null): void
{
    $excerpt = ap_get_the_excerpt($post);
    if ($excerpt === '') {
        return;
    }
    echo ap_esc_html($excerpt);
}

// -----------------------------------------------------------------------------
// Permalink
// -----------------------------------------------------------------------------

/**
 * Permalink for the current (or given) post.
 */
function ap_get_the_permalink(AP_Post|int|null $post = null, ?AP_DB $db = null): string
{
    $obj = ap_resolve_template_post($post);
    if (!$obj instanceof AP_Post) {
        return '';
    }
    if (function_exists('ap_get_permalink') && class_exists('AP_Rewrite', false)) {
        return ap_get_permalink($obj, $db);
    }

    return '?p=' . (int) $obj->ID;
}

/**
 * Echo the permalink (escaped URL).
 */
function ap_the_permalink(AP_Post|int|null $post = null, ?AP_DB $db = null): void
{
    $url = ap_get_the_permalink($post, $db);
    if ($url === '') {
        return;
    }
    echo ap_esc_url($url);
}

// -----------------------------------------------------------------------------
// Date / author
// -----------------------------------------------------------------------------

/**
 * Formatted post date.
 *
 * @param string $format PHP date format; empty uses site date_format option.
 */
function ap_get_the_date(string $format = '', AP_Post|int|null $post = null, ?AP_DB $db = null): string
{
    $obj = ap_resolve_template_post($post);
    if (!$obj instanceof AP_Post || $obj->post_date === '') {
        return '';
    }

    if ($format === '') {
        $format = class_exists('AP_Options', false)
            ? (string) AP_Options::get('date_format', 'Y-m-d', $db)
            : 'Y-m-d';
        if ($format === '') {
            $format = 'Y-m-d';
        }
    }

    $ts = strtotime((string) $obj->post_date);

    return $ts !== false ? date($format, $ts) : (string) $obj->post_date;
}

/**
 * Echo the post date (escaped).
 */
function ap_the_date(string $format = '', AP_Post|int|null $post = null, ?AP_DB $db = null): void
{
    $date = ap_get_the_date($format, $post, $db);
    if ($date === '') {
        return;
    }
    echo ap_esc_html($date);
}

/**
 * Display name of the post author.
 */
function ap_get_the_author(AP_Post|int|null $post = null, ?AP_DB $db = null): string
{
    $obj = ap_resolve_template_post($post);
    if (!$obj instanceof AP_Post || $obj->post_author < 1) {
        return '';
    }

    if (function_exists('ap_get_user_by')) {
        $user = ap_get_user_by('id', $obj->post_author, $db);
        if ($user instanceof AP_User) {
            $name = $user->display_name !== '' ? $user->display_name : $user->user_login;

            return (string) $name;
        }
    }

    return '';
}

/**
 * Echo the author display name (escaped).
 */
function ap_the_author(AP_Post|int|null $post = null, ?AP_DB $db = null): void
{
    $name = ap_get_the_author($post, $db);
    if ($name === '') {
        return;
    }
    echo ap_esc_html($name);
}

/**
 * Avatar HTML for the post author (empty when avatars disabled or no author).
 *
 * @param array<string, mixed> $args Passed to {@see ap_get_avatar()}.
 */
function ap_get_the_author_avatar(
    int $size = 96,
    AP_Post|int|null $post = null,
    array $args = [],
    ?AP_DB $db = null
): string {
    $obj = ap_resolve_template_post($post);
    if (!$obj instanceof AP_Post || $obj->post_author < 1) {
        return '';
    }
    if (!function_exists('ap_get_avatar')) {
        return '';
    }

    return ap_get_avatar($obj->post_author, $size, '', '', $args, $db);
}

/**
 * Echo the post author avatar.
 *
 * @param array<string, mixed> $args
 */
function ap_the_author_avatar(
    int $size = 96,
    AP_Post|int|null $post = null,
    array $args = [],
    ?AP_DB $db = null
): void {
    echo ap_get_the_author_avatar($size, $post, $args, $db);
}

// -----------------------------------------------------------------------------
// Categories
// -----------------------------------------------------------------------------

/**
 * Category terms assigned to a post (or the current loop post).
 *
 * Terms whose name is empty after trim are omitted so display helpers
 * do not print a "Posted in , ," line.
 *
 * @return list<object>
 */
function ap_get_the_category(AP_Post|int|null $post = null, ?AP_DB $db = null): array
{
    $obj = ap_resolve_template_post($post);
    if (!$obj instanceof AP_Post || (int) $obj->ID < 1) {
        return [];
    }
    if (!class_exists('AP_Taxonomy', false)) {
        return [];
    }

    $id = (int) $obj->ID;
    $terms = function_exists('ap_get_post_categories')
        ? ap_get_post_categories($id, ['fields' => 'all'], $db)
        : AP_Taxonomy::getObjectTerms($id, 'category', ['fields' => 'all'], $db);

    $out = [];
    foreach ($terms as $term) {
        if (!is_object($term)) {
            continue;
        }
        $name = isset($term->name) ? trim((string) $term->name) : '';
        if ($name === '') {
            continue;
        }
        $out[] = $term;
    }

    return $out;
}

/**
 * Archive URL for a category term (empty when the term has no locator).
 */
function ap_get_the_category_link(object $term, ?AP_DB $db = null): string
{
    if (function_exists('ap_get_term_link') && class_exists('AP_Rewrite', false)) {
        try {
            $url = (string) ap_get_term_link($term, 'category', $db);
            if ($url !== '') {
                return $url;
            }
        } catch (Throwable) {
            // Fall through to query-string locators.
        }
    }

    $id = isset($term->term_id) ? (int) $term->term_id : 0;
    if ($id > 0) {
        return '?cat=' . $id;
    }
    $slug = isset($term->slug) ? (string) $term->slug : '';
    if ($slug !== '') {
        return '?category_name=' . rawurlencode($slug);
    }

    return '';
}

/**
 * HTML list of linked category names for a post (or the current loop post).
 *
 * Names are escaped. Terms with an empty name are omitted. When no named
 * terms remain, the result is empty so callers can omit the whole line.
 * When $separator is empty, returns a `<ul>` list; otherwise the links are
 * joined with $separator.
 */
function ap_get_the_category_list(
    string $separator = ', ',
    AP_Post|int|null $post = null,
    ?AP_DB $db = null
): string {
    $cats = ap_get_the_category($post, $db);
    if ($cats === []) {
        return '';
    }

    $items = [];
    foreach ($cats as $term) {
        $name = trim((string) ($term->name ?? ''));
        if ($name === '') {
            continue;
        }
        $name = ap_esc_html($name);
        $url = ap_get_the_category_link($term, $db);
        if ($url !== '') {
            $items[] = '<a href="' . ap_esc_url($url) . '" rel="tag">' . $name . '</a>';
        } else {
            $items[] = '<span>' . $name . '</span>';
        }
    }
    if ($items === []) {
        return '';
    }

    if ($separator === '') {
        return '<ul class="ap-post-categories"><li>' . implode('</li><li>', $items) . '</li></ul>';
    }

    $html = implode($separator, $items);

    return trim($html);
}

/**
 * Echo linked category names for a post (or the current loop post).
 */
function ap_the_category(
    string $separator = ', ',
    AP_Post|int|null $post = null,
    ?AP_DB $db = null
): void {
    echo ap_get_the_category_list($separator, $post, $db);
}

// -----------------------------------------------------------------------------
// Site identity
// -----------------------------------------------------------------------------

/**
 * Site title (blogname).
 */
function ap_get_bloginfo(string $show = 'name', ?AP_DB $db = null): string
{
    return match ($show) {
        'name', 'blogname', 'title' => (string) (
            class_exists('AP_Options', false)
                ? AP_Options::get('blogname', 'AgoraPress', $db)
                : 'AgoraPress'
        ),
        'description', 'blogdescription' => (string) (
            class_exists('AP_Options', false)
                ? AP_Options::get('blogdescription', '', $db)
                : ''
        ),
        'url', 'home', 'siteurl' => function_exists('ap_home_url')
            ? ap_home_url('/', $db)
            : '/',
        'charset' => 'UTF-8',
        'language', 'html_lang' => function_exists('ap_get_html_lang')
            ? ap_get_html_lang()
            : (class_exists('AP_L10n', false) ? AP_L10n::localeToHtmlLang() : 'en'),
        'text_direction' => function_exists('ap_get_text_direction')
            ? ap_get_text_direction()
            : (class_exists('AP_L10n', false) ? AP_L10n::textDirection() : 'ltr'),
        'version' => defined('AP_VERSION') ? (string) AP_VERSION : '',
        'rss2_url' => class_exists('AP_Rewrite', false)
            ? AP_Rewrite::getFeedLink('rss2', $db)
            : (function_exists('ap_home_url') ? ap_home_url('/?feed=rss2', $db) : '/?feed=rss2'),
        'atom_url' => class_exists('AP_Rewrite', false)
            ? AP_Rewrite::getFeedLink('atom', $db)
            : (function_exists('ap_home_url') ? ap_home_url('/?feed=atom', $db) : '/?feed=atom'),
        default => '',
    };
}

/**
 * Echo bloginfo (escaped for HTML text, or URL when appropriate).
 */
function ap_bloginfo(string $show = 'name', ?AP_DB $db = null): void
{
    $value = ap_get_bloginfo($show, $db);
    if ($value === '') {
        return;
    }
    if (in_array($show, ['url', 'home', 'siteurl', 'rss2_url', 'atom_url'], true)) {
        echo ap_esc_url($value);

        return;
    }
    echo ap_esc_html($value);
}

// -----------------------------------------------------------------------------
// Body class / conditionals (main query)
// -----------------------------------------------------------------------------

/**
 * Body class list for the main query (not escaped).
 *
 * @return list<string>
 */
function ap_get_body_class(string|array $extra = [], ?AP_Query $query = null): array
{
    $classes = ['agorapress'];

    // Text direction class for RTL/LTR styling hooks.
    if (function_exists('ap_is_rtl') && ap_is_rtl()) {
        $classes[] = 'rtl';
    } else {
        $classes[] = 'ltr';
    }

    $q = $query;
    if (!$q instanceof AP_Query && isset($GLOBALS['ap_query']) && $GLOBALS['ap_query'] instanceof AP_Query) {
        $q = $GLOBALS['ap_query'];
    }

    if ($q instanceof AP_Query) {
        if (!empty($q->is_front_page)) {
            $classes[] = 'home';
            $classes[] = 'front-page';
        }
        if (!empty($q->is_home)) {
            $classes[] = 'blog';
        }
        if ($q->is_singular) {
            $classes[] = 'singular';
        }
        if ($q->is_single) {
            $classes[] = 'single';
            $post = $q->post;
            if ($post instanceof AP_Post) {
                $classes[] = 'single-' . ap_sanitize_html_class($post->post_type);
                $classes[] = 'postid-' . (int) $post->ID;
            }
        }
        if ($q->is_page) {
            $classes[] = 'page';
            $post = $q->post;
            if ($post instanceof AP_Post) {
                $classes[] = 'page-id-' . (int) $post->ID;
            }
        }
        if ($q->is_archive) {
            $classes[] = 'archive';
        }
        if ($q->is_search) {
            $classes[] = 'search';
        }
        if ($q->is_404) {
            $classes[] = 'error404';
        }
        if ($q->is_category) {
            $classes[] = 'category';
        }
        if ($q->is_tag) {
            $classes[] = 'tag';
        }
        if ($q->is_author) {
            $classes[] = 'author';
        }
        if ($q->is_date) {
            $classes[] = 'date';
        }
    }

    if (is_string($extra) && $extra !== '') {
        $extra = preg_split('/\s+/', $extra) ?: [];
    }
    if (is_array($extra)) {
        foreach ($extra as $c) {
            if (is_string($c) && $c !== '') {
                $classes[] = $c;
            }
        }
    }

    // De-dupe while preserving order.
    $out = [];
    $seen = [];
    foreach ($classes as $c) {
        $c = ap_sanitize_html_class((string) $c);
        if ($c === '' || isset($seen[$c])) {
            continue;
        }
        $seen[$c] = true;
        $out[] = $c;
    }

    if (function_exists('ap_apply_filters')) {
        $filtered = ap_apply_filters('ap_body_class', $out, $q);
        if (is_array($filtered)) {
            $out = [];
            foreach ($filtered as $c) {
                if (is_string($c) && $c !== '') {
                    $out[] = ap_sanitize_html_class($c);
                }
            }
        }
    }

    return array_values(array_filter($out, static fn (string $c): bool => $c !== ''));
}

/**
 * Echo space-separated body classes (attribute-safe).
 *
 * @param string|list<string> $extra
 */
function ap_body_class(string|array $extra = [], ?AP_Query $query = null): void
{
    echo ap_esc_attr(implode(' ', ap_get_body_class($extra, $query)));
}

/**
 * Sanitize a single HTML class token.
 *
 * @see AP_Formatting::sanitizeHtmlClass()
 */
function ap_sanitize_html_class(string $class): string
{
    if (class_exists('AP_Formatting', false)) {
        return AP_Formatting::sanitizeHtmlClass($class);
    }

    $class = strtolower(trim($class));
    $class = preg_replace('/[^a-z0-9_\-]/', '', $class) ?? '';

    return $class;
}

// -----------------------------------------------------------------------------
// Comments template
// -----------------------------------------------------------------------------

/**
 * Absolute path to the core comments.php fallback.
 *
 * Used when the active theme does not ship comments.php.
 */
function ap_comments_compat_file(): string
{
    return __DIR__ . '/theme-compat/comments.php';
}

/**
 * Locate comments.php: explicit $file if readable, else theme (child then parent),
 * else the core fallback.
 *
 * @param string|null $file Absolute path or theme-relative PHP file. Null/empty
 *                          skips the explicit-file step.
 */
function ap_locate_comments_template(?string $file = null, ?AP_DB $db = null): string
{
    $raw = $file !== null ? trim($file) : '';
    if ($raw !== '' && ap_comments_template_is_readable_php($raw)) {
        return $raw;
    }

    $candidates = [];
    if ($raw !== '') {
        $relative = ap_comments_template_theme_relative($raw);
        if ($relative !== '') {
            $candidates[] = $relative;
        }
    }
    $candidates[] = 'comments.php';
    $candidates = array_values(array_unique($candidates));

    $located = '';
    if (function_exists('ap_locate_template')) {
        $located = ap_locate_template($candidates, false, true, [], $db);
    } elseif (class_exists('AP_Theme', false)) {
        $located = AP_Theme::locateTemplate($candidates, false, true, [], $db);
    }
    if (is_string($located) && $located !== '' && is_readable($located)) {
        return $located;
    }

    $fallback = ap_comments_compat_file();
    if (is_file($fallback) && is_readable($fallback)) {
        return $fallback;
    }

    return '';
}

/**
 * Load the comments template (theme comments.php, or the core fallback).
 *
 * Prints nothing when not applicable: not a singular view, 404, feed, Blog
 * module off, post type does not support comments, or comments closed with
 * no approved comments to list. Pass a readable file to use that template
 * instead of the theme stack.
 */
function ap_comments_template(?string $file = null): void
{
    if (!ap_comments_template_is_applicable()) {
        return;
    }

    $path = ap_locate_comments_template($file);
    if ($path === '') {
        return;
    }

    if (class_exists('AP_Theme', false)) {
        AP_Theme::loadTemplate($path, false, []);

        return;
    }

    require $path;
}

/**
 * Whether {@see ap_comments_template()} should print markup.
 *
 * @internal
 */
function ap_comments_template_is_applicable(?AP_DB $db = null): bool
{
    if (function_exists('ap_is_module_enabled') && !ap_is_module_enabled('blog', $db)) {
        return false;
    }

    if (!isset($GLOBALS['ap_query']) || !$GLOBALS['ap_query'] instanceof AP_Query) {
        return false;
    }

    $query = $GLOBALS['ap_query'];
    if (empty($query->is_singular) || !empty($query->is_404) || !empty($query->is_feed)) {
        return false;
    }

    $post = $query->post instanceof AP_Post ? $query->post : ap_get_post_in_loop();
    if (!$post instanceof AP_Post) {
        return false;
    }
    // AP-095: no comment list or form until the post password is entered.
    if (AP_Post::passwordRequired($post)) {
        return false;
    }

    $type = (string) $post->post_type;
    if (
        function_exists('ap_post_type_supports')
        && class_exists('AP_Post', false)
        && AP_Post::typeExists($type)
        && !ap_post_type_supports($type, 'comments')
    ) {
        return false;
    }

    if ($post->comment_status === 'open') {
        return true;
    }

    return ap_comments_template_has_approved_list($post, $db);
}

/**
 * Whether a closed post still has an approved comment list to show.
 *
 * @internal
 */
function ap_comments_template_has_approved_list(AP_Post $post, ?AP_DB $db = null): bool
{
    if ((int) $post->comment_count > 0) {
        return true;
    }
    if (!class_exists('AP_Comment', false) || (int) $post->ID < 1) {
        return false;
    }

    return AP_Comment::getByPost((int) $post->ID, [], $db) !== [];
}

/**
 * Whether $path is a readable .php file with no parent-directory segments.
 *
 * @internal
 */
function ap_comments_template_is_readable_php(string $path): bool
{
    if ($path === '' || str_contains(str_replace('\\', '/', $path), '..')) {
        return false;
    }
    if (!str_ends_with(strtolower($path), '.php')) {
        return false;
    }

    return is_file($path) && is_readable($path);
}

/**
 * Theme-relative template path, or empty when the value is unsafe.
 *
 * @internal
 */
function ap_comments_template_theme_relative(string $file): string
{
    $relative = ltrim(str_replace('\\', '/', $file), '/');
    if ($relative === '' || str_contains($relative, '..')) {
        return '';
    }
    if (!str_ends_with(strtolower($relative), '.php')) {
        return '';
    }

    return $relative;
}

// -----------------------------------------------------------------------------
// Internals
// -----------------------------------------------------------------------------

/**
 * @internal
 */
function ap_resolve_template_post(AP_Post|int|null $post): ?AP_Post
{
    if ($post instanceof AP_Post) {
        return $post;
    }
    if (is_int($post) && $post > 0 && function_exists('ap_get_post')) {
        return ap_get_post($post);
    }

    return ap_get_post_in_loop();
}
