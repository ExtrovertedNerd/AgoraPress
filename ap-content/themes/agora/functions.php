<?php

/**
 * Agora default theme — setup, template tags, color schemes, forum templates.
 *
 * Six pure-CSS schemes (3 light + 3 dark), selectable via the
 * `agora_color_scheme` option / Theme Options admin screen.
 * Optional `agora_visitor_color_preview` (default off) is a Theme Option
 * checkbox; visitor preview never writes the site scheme.
 * Blog + forum front-end templates share the same tokens and layout shell.
 *
 * @package Agora
 */

declare(strict_types=1);

/** Option name storing the active color scheme slug. */
const AGORA_COLOR_SCHEME_OPTION = 'agora_color_scheme';

/**
 * Option name: allow visitors to preview schemes (stored as '0'/'1').
 * Default off. Does not write {@see AGORA_COLOR_SCHEME_OPTION}.
 */
const AGORA_VISITOR_COLOR_PREVIEW_OPTION = 'agora_visitor_color_preview';

/** Default scheme (light marble). */
const AGORA_DEFAULT_COLOR_SCHEME = 'marble';

/** Query arg visitors use to preview a scheme (`?agora_scheme=obsidian`). */
const AGORA_COLOR_SCHEME_QUERY = 'agora_scheme';

/**
 * Cookie storing a visitor preview slug.
 * Path `/`, SameSite=Lax, not HttpOnly (JS enhancer may update it).
 */
const AGORA_COLOR_SCHEME_COOKIE = 'agora_scheme';

/** Preview cookie lifetime in seconds (30 days). */
const AGORA_COLOR_SCHEME_COOKIE_TTL = 2592000;

/** Stylesheet version (fallback when style.css header is unavailable). */
const AGORA_THEME_VERSION = '0.3.12';

/**
 * Register theme chrome: nav locations + modular sidebars (idempotent).
 *
 * Called at load and again from {@see agora_register_theme_hooks()} so locations
 * survive AP_Nav_Menu::reset() / mid-request hook resets in tests and admin.
 */
function agora_register_theme_chrome(): void
{
    // Theme menu locations (Primary + Footer) — fully controllable from Appearance → Menus.
    if (function_exists('ap_register_nav_menus')) {
        ap_register_nav_menus([
            'primary' => 'Primary',
            'footer' => 'Footer',
        ]);
    } elseif (class_exists('AP_Nav_Menu', false)) {
        AP_Nav_Menu::registerLocations([
            'primary' => 'Primary',
            'footer' => 'Footer',
        ]);
    }

    // Modular widget areas (Primary Sidebar + Footer).
    if (function_exists('ap_register_sidebar')) {
        ap_register_sidebar('sidebar-1', [
            'name' => 'Primary Sidebar',
            'description' => 'Widgets beside main content on blog and archive views.',
            'before_widget' => '<section id="%1$s" class="widget %2$s">',
            'after_widget' => '</section>',
            'before_title' => '<h2 class="widget-title">',
            'after_title' => '</h2>',
        ]);
        ap_register_sidebar('footer-1', [
            'name' => 'Footer',
            'description' => 'Widgets in the site footer.',
            'before_widget' => '<section id="%1$s" class="widget widget--footer %2$s">',
            'after_widget' => '</section>',
            'before_title' => '<h2 class="widget-title">',
            'after_title' => '</h2>',
        ]);
    } elseif (class_exists('AP_Widgets', false)) {
        AP_Widgets::registerSidebar('sidebar-1', [
            'name' => 'Primary Sidebar',
            'description' => 'Widgets beside main content on blog and archive views.',
        ]);
        AP_Widgets::registerSidebar('footer-1', [
            'name' => 'Footer',
            'description' => 'Widgets in the site footer.',
        ]);
    }
}

/**
 * Register Agora theme hooks (idempotent; safe after ap_reset_hooks in tests).
 */
function agora_register_theme_hooks(): void
{
    agora_register_theme_chrome();

    if (!function_exists('ap_add_action')) {
        return;
    }
    ap_add_action('ap_enqueue_scripts', 'agora_enqueue_assets');
    if (function_exists('ap_add_filter')) {
        ap_add_filter('ap_template_hierarchy', 'agora_forum_template_hierarchy', 10, 2);
        ap_add_filter('ap_body_class', 'agora_filter_body_class', 10, 2);
    }
}

// Front-end styles via the native enqueue API (parent style first when child).
agora_register_theme_hooks();
if (function_exists('ap_add_action')) {
    // Re-bind when AP_Theme::setup fires after_setup_theme (e.g. after hook reset).
    ap_add_action('ap_after_setup_theme', 'agora_register_theme_hooks');
}

/**
 * Enqueue Agora (or child-of-Agora) stylesheets.
 *
 * When a child theme is active, loads parent style.css then the child's
 * style.css with a dependency so cascade order is correct.
 */
function agora_enqueue_assets(): void
{
    if (!function_exists('ap_enqueue_style')) {
        return;
    }

    $ver = AGORA_THEME_VERSION;
    $headers = function_exists('ap_get_theme_headers') ? ap_get_theme_headers('agora') : null;
    if (is_array($headers) && !empty($headers['Version'])) {
        $ver = (string) $headers['Version'];
    }

    $templateUri = function_exists('ap_get_template_uri') ? ap_get_template_uri() : '';
    $styleCss = function_exists('ap_get_style_css_uri')
        ? ap_get_style_css_uri()
        : (function_exists('ap_get_stylesheet_uri') ? ap_get_stylesheet_uri() . '/style.css' : '');

    $isChild = function_exists('ap_is_child_theme') && ap_is_child_theme();
    if ($isChild && $templateUri !== '') {
        ap_enqueue_style('agora-parent', $templateUri . '/style.css', [], $ver);
        if ($styleCss !== '') {
            ap_enqueue_style('agora-style', $styleCss, ['agora-parent'], $ver);
        }
    } elseif ($styleCss !== '') {
        ap_enqueue_style('agora-style', $styleCss, [], $ver);
    }

    if (agora_is_article_view() && $templateUri !== '') {
        $deps = $styleCss !== '' ? ['agora-style'] : [];
        ap_enqueue_style('agora-article', $templateUri . '/article.css', $deps, $ver);
    }
}

/**
 * Whether the main query is an article single, archive, or topic archive.
 */
function agora_is_article_view(): bool
{
    if (class_exists('AP_Article', false) && !AP_Article::isEnabled(function_exists('ap_db') ? ap_db() : null)) {
        return false;
    }
    if (!isset($GLOBALS['ap_query']) || !($GLOBALS['ap_query'] instanceof AP_Query)) {
        return false;
    }
    $q = $GLOBALS['ap_query'];
    if ($q->is_singular && isset($q->post) && $q->post instanceof AP_Post && $q->post->post_type === 'article') {
        return true;
    }
    $types = $q->get('post_type', '');
    $type = is_array($types) ? (string) ($types[0] ?? '') : (string) $types;
    if ($q->is_post_type_archive && $type === 'article') {
        return true;
    }
    $topic = trim((string) $q->get('article_topic', ''));
    if ($topic !== '' || ($q->is_tax && $type === 'article')) {
        return true;
    }

    return false;
}

/**
 * Catalog of the six built-in color schemes.
 *
 * Keys are stable slugs used in options, body classes, and CSS.
 *
 * @return array<string, array{label: string, mode: string, description: string}>
 */
function agora_get_color_schemes(): array
{
    return [
        'marble' => [
            'label' => 'Marble',
            'mode' => 'light',
            'description' => 'Cool stone white with indigo accents.',
        ],
        'parchment' => [
            'label' => 'Parchment',
            'mode' => 'light',
            'description' => 'Warm paper cream with terracotta links.',
        ],
        'cloud' => [
            'label' => 'Cloud',
            'mode' => 'light',
            'description' => 'Airy sky blue-gray with cyan accents.',
        ],
        'obsidian' => [
            'label' => 'Obsidian',
            'mode' => 'dark',
            'description' => 'Volcanic near-black with violet edges.',
        ],
        'midnight' => [
            'label' => 'Midnight',
            'mode' => 'dark',
            'description' => 'Deep navy night with electric blue.',
        ],
        'charcoal' => [
            'label' => 'Charcoal',
            'mode' => 'dark',
            'description' => 'Warm graphite with amber highlights.',
        ],
    ];
}

/**
 * Approximate swatch colors (bg, card, accent, fg) for each scheme.
 *
 * Shared by Appearance → Theme Options cards and the public visitor
 * preview control. Hex only; no images.
 *
 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
 */
function agora_get_color_scheme_swatches(): array
{
    return [
        'marble' => ['#f4f5f7', '#ffffff', '#2f5eb8', '#1c1f26'],
        'parchment' => ['#f6f0e4', '#fffaf0', '#9a4a2a', '#3a2f24'],
        'cloud' => ['#eef4f8', '#fbfcfe', '#0b7ea4', '#1a2a36'],
        'obsidian' => ['#0c0c10', '#14141c', '#b794f6', '#ece8f4'],
        'midnight' => ['#0a1220', '#0f1a2c', '#5ec8ff', '#e2eaf4'],
        'charcoal' => ['#1a1816', '#221f1c', '#e8b86d', '#f0ebe4'],
    ];
}

/**
 * Whether a slug is one of the six built-in schemes.
 */
function agora_is_valid_color_scheme(string $slug): bool
{
    return array_key_exists(agora_sanitize_color_scheme_raw($slug), agora_get_color_schemes());
}

/**
 * Normalize a scheme slug (lowercase a-z only); does not fall back.
 */
function agora_sanitize_color_scheme_raw(string $slug): string
{
    $slug = strtolower(trim($slug));
    $slug = preg_replace('/[^a-z0-9\-]/', '', $slug) ?? '';

    return $slug;
}

/**
 * Sanitize to a known scheme slug, defaulting to Marble when invalid.
 */
function agora_sanitize_color_scheme(string $slug): string
{
    $slug = agora_sanitize_color_scheme_raw($slug);
    $schemes = agora_get_color_schemes();
    if ($slug !== '' && isset($schemes[$slug])) {
        return $slug;
    }

    return AGORA_DEFAULT_COLOR_SCHEME;
}

/**
 * Return a known scheme slug, or null when the value is not one of the six.
 */
function agora_valid_color_scheme_or_null(mixed $value): ?string
{
    if (!is_string($value) && !is_int($value)) {
        return null;
    }
    $slug = agora_sanitize_color_scheme_raw((string) $value);
    if ($slug === '' || !agora_is_valid_color_scheme($slug)) {
        return null;
    }

    return $slug;
}

/**
 * Valid `?agora_scheme=` slug for this request, or null when missing/invalid.
 */
function agora_preview_scheme_from_query(): ?string
{
    if (!isset($_GET[AGORA_COLOR_SCHEME_QUERY])) {
        return null;
    }

    return agora_valid_color_scheme_or_null($_GET[AGORA_COLOR_SCHEME_QUERY]);
}

/**
 * Valid preview-cookie slug, or null when missing/invalid.
 */
function agora_preview_scheme_from_cookie(): ?string
{
    if (!isset($_COOKIE[AGORA_COLOR_SCHEME_COOKIE])) {
        return null;
    }

    return agora_valid_color_scheme_or_null($_COOKIE[AGORA_COLOR_SCHEME_COOKIE]);
}

/**
 * Refresh the visitor preview cookie (path `/`, SameSite=Lax, not HttpOnly).
 *
 * Never writes {@see AGORA_COLOR_SCHEME_OPTION}. Skips setcookie when headers
 * have already been sent or session test-mode is active.
 */
function agora_refresh_preview_color_scheme_cookie(string $slug): void
{
    $valid = agora_valid_color_scheme_or_null($slug);
    if ($valid === null) {
        return;
    }

    $_COOKIE[AGORA_COLOR_SCHEME_COOKIE] = $valid;

    if (class_exists('AP_Session', false) && AP_Session::isTestMode()) {
        return;
    }
    if (headers_sent()) {
        return;
    }

    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    setcookie(AGORA_COLOR_SCHEME_COOKIE, $valid, [
        'expires' => time() + AGORA_COLOR_SCHEME_COOKIE_TTL,
        'path' => '/',
        'secure' => $secure,
        'httponly' => false,
        'samesite' => 'Lax',
    ]);
}

/**
 * Site-saved color scheme (option `agora_color_scheme`, default marble).
 *
 * Ignores visitor query/cookie preview. Theme Options uses this so a preview
 * cannot appear selected as the site default.
 */
function agora_get_stored_color_scheme(?AP_DB $db = null): string
{
    $raw = agora_read_option(AGORA_COLOR_SCHEME_OPTION, AGORA_DEFAULT_COLOR_SCHEME, $db);

    return agora_sanitize_color_scheme($raw);
}

/**
 * Active color scheme slug for this request.
 *
 * Resolve order when visitor preview is enabled:
 * 1. valid `?agora_scheme=` (refreshes the preview cookie)
 * 2. valid preview cookie
 * 3. site option `agora_color_scheme`
 * 4. `marble`
 *
 * Preview never writes the site option. {@see agora_filter_color_scheme()}
 * then runs the `agora_color_scheme` filter on that resolved slug so a plugin
 * can inject a preview without a theme fork.
 */
function agora_get_color_scheme(?AP_DB $db = null): string
{
    $slug = null;
    if (agora_visitor_color_preview_enabled($db)) {
        $fromQuery = agora_preview_scheme_from_query();
        if ($fromQuery !== null) {
            agora_refresh_preview_color_scheme_cookie($fromQuery);
            $slug = $fromQuery;
        } else {
            $slug = agora_preview_scheme_from_cookie();
        }
    }
    if ($slug === null) {
        $slug = agora_get_stored_color_scheme($db);
    }

    return agora_filter_color_scheme((string) $slug, $db);
}

/**
 * Apply the `agora_color_scheme` filter to an already-resolved slug.
 *
 * Invalid or non-scheme returns keep $slug (same as an invalid query/cookie).
 * Never writes {@see AGORA_COLOR_SCHEME_OPTION}.
 */
function agora_filter_color_scheme(string $slug, ?AP_DB $db = null): string
{
    $slug = agora_sanitize_color_scheme($slug);
    if (!function_exists('ap_apply_filters')) {
        return $slug;
    }

    $filtered = ap_apply_filters('agora_color_scheme', $slug, $db);
    $valid = agora_valid_color_scheme_or_null($filtered);
    if ($valid === null) {
        return $slug;
    }

    return $valid;
}

/**
 * Persist the active color scheme. Returns false for unknown slugs.
 */
function agora_set_color_scheme(string $slug, ?AP_DB $db = null): bool
{
    $slug = agora_sanitize_color_scheme_raw($slug);
    if (!agora_is_valid_color_scheme($slug)) {
        return false;
    }

    return agora_write_option(AGORA_COLOR_SCHEME_OPTION, $slug, $db);
}

/**
 * Whether a stored / posted value means the visitor preview is on.
 */
function agora_sanitize_visitor_color_preview(mixed $value): bool
{
    if ($value === true || $value === 1 || $value === '1') {
        return true;
    }
    if (!is_string($value)) {
        return false;
    }

    $raw = strtolower(trim($value));

    return $raw === '1' || $raw === 'true' || $raw === 'yes' || $raw === 'on';
}

/**
 * Whether visitors may preview color schemes (Theme Option, default off).
 */
function agora_visitor_color_preview_enabled(?AP_DB $db = null): bool
{
    $raw = agora_read_option(AGORA_VISITOR_COLOR_PREVIEW_OPTION, '0', $db);

    return agora_sanitize_visitor_color_preview($raw);
}

/**
 * Persist the visitor color-scheme preview flag ('1' on, '0' off).
 */
function agora_set_visitor_color_preview(bool $enabled, ?AP_DB $db = null): bool
{
    return agora_write_option(AGORA_VISITOR_COLOR_PREVIEW_OPTION, $enabled ? '1' : '0', $db);
}

/**
 * Whether the public six-swatch preview control should render.
 *
 * Requires the Theme Option to be on and {@see agora_get_color_schemes()}
 * to exist (stock Agora or a child that still loads those helpers).
 * Gated on that option only — not on the request host.
 */
function agora_visitor_color_preview_control_enabled(?AP_DB $db = null): bool
{
    return agora_visitor_color_preview_enabled($db)
        && function_exists('agora_get_color_schemes');
}

/**
 * Path of the current request for preview GET links (no host, no query).
 *
 * Empty when REQUEST_URI is missing so the href can be query-only and keep
 * the browser on the current page. Absolute or protocol-relative URIs keep
 * only the path. Never includes a hostname. Does not read the request host.
 */
function agora_visitor_color_preview_request_path(): string
{
    $uri = str_replace(["\0", "\r", "\n"], '', (string) ($_SERVER['REQUEST_URI'] ?? ''));
    if ($uri === '') {
        return '';
    }

    $parsed = parse_url($uri);
    if (!is_array($parsed)) {
        return '';
    }
    $path = (string) ($parsed['path'] ?? '');
    if ($path === '' || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
        return '';
    }

    return $path;
}

/**
 * No-JS GET URL that previews $slug (`?agora_scheme={slug}`).
 *
 * Keeps the current path and other query args. Invalid slugs return ''.
 * Host-relative only (path + query, or query-only). Never writes
 * {@see AGORA_COLOR_SCHEME_OPTION}.
 */
function agora_visitor_color_preview_url(string $slug): string
{
    $valid = agora_valid_color_scheme_or_null($slug);
    if ($valid === null) {
        return '';
    }

    $query = [];
    foreach ($_GET as $key => $value) {
        if (!is_string($key) || $key === '' || $key === AGORA_COLOR_SCHEME_QUERY) {
            continue;
        }
        if (is_scalar($value)) {
            $query[$key] = (string) $value;
        }
    }
    $query[AGORA_COLOR_SCHEME_QUERY] = $valid;
    $qs = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    $path = agora_visitor_color_preview_request_path();
    $url = $path . '?' . $qs;
    if (str_contains($url, '://') || str_starts_with($url, '//')) {
        return '?' . $qs;
    }

    return $url;
}

/**
 * Markup for the compact six-swatch visitor preview control, or empty.
 *
 * No-JS fallback is a GET link per swatch. A valid click refreshes the
 * preview cookie (path `/`, SameSite=Lax) via {@see agora_get_color_scheme()}.
 */
function agora_get_visitor_color_preview_html(?AP_DB $db = null): string
{
    if (!agora_visitor_color_preview_control_enabled($db)) {
        return '';
    }

    $schemes = agora_get_color_schemes();
    if ($schemes === []) {
        return '';
    }

    $swatches = agora_get_color_scheme_swatches();
    $active = agora_get_color_scheme($db);
    $html = '<nav class="agora-scheme-preview" aria-label="Preview color scheme">';
    $html .= '<ul class="agora-scheme-preview__list">';
    $index = 0;
    foreach ($schemes as $slug => $meta) {
        if ($index === 3) {
            $html .= '<li class="agora-scheme-preview__sep" aria-hidden="true"></li>';
        }
        $index++;
        $label = (string) ($meta['label'] ?? $slug);
        $url = agora_visitor_color_preview_url((string) $slug);
        if ($url === '') {
            continue;
        }
        $colors = $swatches[$slug] ?? ['#ccc', '#fff', '#06c', '#111'];
        $isCurrent = $slug === $active;
        $class = 'agora-scheme-preview__swatch agora-scheme-preview__swatch--' . $slug;
        if ($isCurrent) {
            $class .= ' is-current';
        }
        $style = '--s0: ' . $colors[0]
            . '; --s1: ' . $colors[1]
            . '; --s2: ' . $colors[2]
            . '; --s3: ' . $colors[3]
            . ';';
        $html .= '<li class="agora-scheme-preview__item">';
        $html .= '<a class="' . agora_esc_attr($class) . '"'
            . ' href="' . agora_esc_url($url) . '"'
            . ' title="' . agora_esc_attr($label) . '"'
            . ' aria-label="' . agora_esc_attr('Preview ' . $label) . '"';
        if ($isCurrent) {
            $html .= ' aria-current="true"';
        }
        $html .= ' style="' . agora_esc_attr($style) . '">';
        $html .= '<span class="screen-reader-text">' . agora_esc($label) . '</span>';
        $html .= '</a></li>';
    }
    $html .= '</ul></nav>';

    return $html;
}

/**
 * Print the visitor color-scheme preview control (no-op when the option is off).
 */
function agora_the_visitor_color_preview(?AP_DB $db = null): void
{
    $html = agora_get_visitor_color_preview_html($db);
    if ($html === '') {
        return;
    }
    echo $html;
}

/**
 * light|dark for the given (or active) scheme.
 */
function agora_get_color_scheme_mode(?string $slug = null, ?AP_DB $db = null): string
{
    $slug = $slug !== null ? agora_sanitize_color_scheme($slug) : agora_get_color_scheme($db);
    $schemes = agora_get_color_schemes();

    return (string) ($schemes[$slug]['mode'] ?? 'light');
}

/**
 * Space-separated body classes for the active scheme.
 *
 * Always includes `agora-theme` and `agora-scheme-{slug}` plus `agora-mode-light|dark`.
 * Forum views also get `agora-forum` and a view-specific class.
 */
function agora_body_class(?AP_DB $db = null): string
{
    $scheme = agora_get_color_scheme($db);
    $mode = agora_get_color_scheme_mode($scheme, $db);
    $classes = [
        'agora-theme',
        'agora-scheme-' . $scheme,
        'agora-mode-' . $mode,
    ];

    $forumView = agora_get_forum_view();
    if ($forumView !== '') {
        $classes[] = 'agora-forum';
        $classes[] = 'agora-forum--' . $forumView;
        $classes[] = 'layout-wide';
    }

    return implode(' ', $classes);
}

/**
 * Append forum / layout classes onto core body classes (idempotent).
 *
 * @param list<string>  $classes
 * @param AP_Query|null $query
 *
 * @return list<string>
 */
function agora_filter_body_class(array $classes, $query = null): array
{
    $forumView = agora_get_forum_view($query instanceof AP_Query ? $query : null);
    if ($forumView === '') {
        return $classes;
    }

    $add = ['agora-forum', 'agora-forum--' . $forumView, 'layout-wide'];
    $seen = array_fill_keys($classes, true);
    foreach ($add as $c) {
        if (!isset($seen[$c])) {
            $classes[] = $c;
            $seen[$c] = true;
        }
    }

    return $classes;
}

/**
 * Home URL for theme templates (safe when rewrite is not loaded).
 */
function agora_home_url(string $path = '/'): string
{
    if (function_exists('ap_home_url') && class_exists('AP_Rewrite', false)) {
        return ap_home_url($path);
    }

    // Minimal fallback for isolated tests / early boot.
    $base = '/';
    if (isset($GLOBALS['apdb']) && $GLOBALS['apdb'] instanceof AP_DB) {
        try {
            $val = $GLOBALS['apdb']->getVar(
                'SELECT option_value FROM ' . $GLOBALS['apdb']->quoteIdentifier($GLOBALS['apdb']->table('options'))
                . ' WHERE option_name = ? LIMIT 1',
                ['home']
            );
            if (is_string($val) && $val !== '') {
                $base = rtrim($val, '/');
            }
        } catch (Throwable) {
            // keep default
        }
    }
    if ($path === '' || $path === '/') {
        return $base === '/' ? '/' : $base . '/';
    }
    if ($path[0] !== '/') {
        $path = '/' . $path;
    }

    return ($base === '/' ? '' : $base) . $path;
}

// -----------------------------------------------------------------------------
// Forum view resolution + template hierarchy
// -----------------------------------------------------------------------------

/**
 * Active forum front-end view for the current (or given) query.
 *
 * Recognized values: index | forum | topic | search (empty when not a forum request).
 * Driven by query vars set by the rewrite layer + {@see AP_Forum_Front}:
 * - ap_forum_view: explicit view slug (index|forum|topic|search)
 * - topic_id: implies topic
 * - forum_id: implies forum
 * - ap_forum: non-empty implies index
 */
function agora_get_forum_view(?AP_Query $query = null): string
{
    $q = $query;
    if (!$q instanceof AP_Query && isset($GLOBALS['ap_query']) && $GLOBALS['ap_query'] instanceof AP_Query) {
        $q = $GLOBALS['ap_query'];
    }

    $view = '';
    if ($q instanceof AP_Query) {
        // Direct URL the viewer cannot `view_forum`: generic 404, no forum chrome.
        if (!empty($q->get('ap_forum_cannot_view', false))) {
            return '';
        }
        $view = strtolower(trim((string) $q->get('ap_forum_view', '')));
        if ($view === '' && (int) $q->get('topic_id', 0) > 0) {
            $view = 'topic';
        } elseif ($view === '' && (int) $q->get('forum_id', 0) > 0) {
            $view = 'forum';
        } elseif ($view === '') {
            $flag = $q->get('ap_forum', null);
            if ($flag !== null && $flag !== '' && $flag !== false && $flag !== 0 && $flag !== '0') {
                $view = 'index';
            }
        }
    }

    // Allow templates / tests to set a request-level override without a query object.
    if ($view === '' && isset($GLOBALS['agora_forum_view']) && is_string($GLOBALS['agora_forum_view'])) {
        $view = strtolower(trim($GLOBALS['agora_forum_view']));
    }

    $view = preg_replace('/[^a-z0-9\-]/', '', $view) ?? '';
    if (!in_array($view, ['index', 'forum', 'topic', 'search'], true)) {
        return '';
    }

    return $view;
}

/**
 * Prepend Agora forum templates when the request is a forum view.
 *
 * @param list<string>  $templates
 * @param AP_Query|null $query
 *
 * @return list<string>
 */
function agora_forum_template_hierarchy(array $templates, $query = null): array
{
    $view = agora_get_forum_view($query instanceof AP_Query ? $query : null);
    if ($view === '') {
        return $templates;
    }

    $prefix = match ($view) {
        'topic' => ['topic.php', 'forum-topic.php', 'single-topic.php'],
        'forum' => ['forum-view.php', 'single-forum.php'],
        'search' => ['forum-search.php', 'search-forum.php', 'forum.php'],
        default => ['forum.php', 'forums.php'],
    };

    $merged = array_merge($prefix, $templates);
    $unique = [];
    $seen = [];
    foreach ($merged as $t) {
        $t = str_replace('\\', '/', (string) $t);
        $t = ltrim($t, '/');
        if ($t === '' || isset($seen[$t]) || str_contains($t, '..')) {
            continue;
        }
        $seen[$t] = true;
        $unique[] = $t;
    }

    return $unique;
}

/**
 * Forum index categories/forums for templates (filterable).
 *
 * Each category: ['name' => string, 'forums' => list of forum rows].
 * Forum row: name, description, url, topics, posts, last_post (optional).
 * Loads live data from {@see AP_Forum} when the forum module is available.
 *
 * @return list<array{name: string, forums: list<array<string, mixed>>}>
 */
function agora_get_forum_index_data(): array
{
    $data = [];
    if (function_exists('ap_get_forum_index_data')) {
        try {
            $data = ap_get_forum_index_data();
        } catch (Throwable) {
            $data = [];
        }
    } elseif (class_exists('AP_Forum', false)) {
        try {
            $data = AP_Forum::getIndexData();
        } catch (Throwable) {
            $data = [];
        }
    }
    if (function_exists('ap_apply_filters')) {
        $filtered = ap_apply_filters('agora_forum_index_data', $data);
        if (is_array($filtered)) {
            $data = $filtered;
        }
    }

    return array_values($data);
}

/**
 * Topics for a single forum view (filterable).
 *
 * @return list<array<string, mixed>>
 */
function agora_get_forum_topics_data(int $forumId = 0): array
{
    $data = [];
    if ($forumId > 0) {
        $page = 1;
        if (isset($GLOBALS['ap_query']) && $GLOBALS['ap_query'] instanceof AP_Query) {
            $page = max(1, (int) $GLOBALS['ap_query']->get('paged', 1));
        }
        $args = ['per_page' => 20, 'page' => $page];
        if (function_exists('ap_get_forum_topics_data')) {
            try {
                $data = ap_get_forum_topics_data($forumId, $args);
            } catch (Throwable) {
                $data = [];
            }
        } elseif (class_exists('AP_Forum', false)) {
            try {
                $data = AP_Forum::getTopicsDisplayData($forumId, $args);
            } catch (Throwable) {
                $data = [];
            }
        }
    }
    if (function_exists('ap_apply_filters')) {
        $filtered = ap_apply_filters('agora_forum_topics_data', $data, $forumId);
        if (is_array($filtered)) {
            $data = $filtered;
        }
    }

    return array_values($data);
}

/**
 * Posts for a topic view (filterable).
 *
 * @return list<array<string, mixed>>
 */
function agora_get_topic_posts_data(int $topicId = 0): array
{
    $data = [];
    if ($topicId > 0) {
        $page = 1;
        if (isset($GLOBALS['ap_query']) && $GLOBALS['ap_query'] instanceof AP_Query) {
            $page = max(1, (int) $GLOBALS['ap_query']->get('paged', 1));
        }
        $args = ['per_page' => 20, 'page' => $page];
        if (function_exists('ap_get_topic_posts_data')) {
            try {
                $data = ap_get_topic_posts_data($topicId, $args);
            } catch (Throwable) {
                $data = [];
            }
        } elseif (class_exists('AP_Forum', false)) {
            try {
                $data = AP_Forum::getPostsDisplayData($topicId, $args);
            } catch (Throwable) {
                $data = [];
            }
        }
    }
    if (function_exists('ap_apply_filters')) {
        $filtered = ap_apply_filters('agora_topic_posts_data', $data, $topicId);
        if (is_array($filtered)) {
            $data = $filtered;
        }
    }

    return array_values($data);
}

/**
 * Forum flash notice for templates (wrapper around core helper).
 *
 * @return array{type: string, message: string}|null
 */
function agora_get_forum_notice(): ?array
{
    if (function_exists('ap_get_forum_notice')) {
        return ap_get_forum_notice();
    }
    if (class_exists('AP_Forum_Front', false)) {
        return AP_Forum_Front::getNotice();
    }

    return null;
}

/**
 * Forum search results for the current request (filterable).
 *
 * @return array{query: string, total: int, results: list<array<string, mixed>>}
 */
function agora_get_forum_search_data(): array
{
    $data = [
        'query' => '',
        'total' => 0,
        'results' => [],
    ];
    $q = isset($GLOBALS['ap_query']) && $GLOBALS['ap_query'] instanceof AP_Query
        ? $GLOBALS['ap_query']
        : null;
    if ($q instanceof AP_Query) {
        if (!empty($q->get('ap_forum_cannot_view', false))) {
            return [
                'query' => '',
                'total' => 0,
                'results' => [],
            ];
        }
        $data['query'] = trim((string) $q->get('forum_s', ''));
        if ($data['query'] === '') {
            $data['query'] = trim((string) $q->get('s', ''));
        }
        $data['total'] = (int) $q->get('forum_search_total', 0);
        $results = $q->get('forum_search_results', []);
        $data['results'] = is_array($results) ? array_values($results) : [];
    }
    $alreadyRan = $q instanceof AP_Query && (
        (string) $q->get('ap_forum_view', '') === 'search'
        || !empty($q->get('forum_search_ready', false))
    );
    if (!$alreadyRan && $data['results'] === [] && $data['query'] !== '' && function_exists('ap_forum_search')) {
        try {
            $page = $q instanceof AP_Query ? max(1, (int) $q->get('paged', 1)) : 1;
            $userId = function_exists('ap_get_current_user_id')
                ? (int) ap_get_current_user_id()
                : 0;
            $search = ap_forum_search($data['query'], [
                'type' => 'all',
                'per_page' => 20,
                'page' => $page,
                'check_permissions' => true,
                'user_id' => $userId,
            ]);
            $data['total'] = (int) ($search['total'] ?? 0);
            $data['results'] = is_array($search['results'] ?? null) ? array_values($search['results']) : [];
        } catch (Throwable) {
            // keep empty
        }
    }
    if (function_exists('ap_apply_filters')) {
        $filtered = ap_apply_filters('agora_forum_search_data', $data);
        if (is_array($filtered)) {
            $data = $filtered;
        }
    }

    return [
        'query' => (string) ($data['query'] ?? ''),
        'total' => (int) ($data['total'] ?? 0),
        'results' => is_array($data['results'] ?? null) ? array_values($data['results']) : [],
    ];
}

/**
 * Forum search form action URL.
 */
function agora_forum_search_url(string $query = ''): string
{
    if (function_exists('ap_forum_search_url')) {
        return ap_forum_search_url($query);
    }
    if (class_exists('AP_Forum', false)) {
        return AP_Forum::searchUrl($query);
    }

    return function_exists('agora_home_url')
        ? agora_home_url('/forums/search/')
        : '/forums/search/';
}

/**
 * Escape helper used by theme templates.
 */
function agora_esc(string $text): string
{
    return function_exists('ap_esc_html')
        ? ap_esc_html($text)
        : htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Attribute escape helper.
 */
function agora_esc_attr(string $text): string
{
    return function_exists('ap_esc_attr')
        ? ap_esc_attr($text)
        : htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * URL escape helper.
 */
function agora_esc_url(string $url): string
{
    return function_exists('ap_esc_url')
        ? ap_esc_url($url)
        : htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Print a simple pagination nav when max_num_pages > 1.
 */
function agora_the_posts_pagination(?AP_Query $query = null): void
{
    $q = $query;
    if (!$q instanceof AP_Query && isset($GLOBALS['ap_query']) && $GLOBALS['ap_query'] instanceof AP_Query) {
        $q = $GLOBALS['ap_query'];
    }
    if (!$q instanceof AP_Query || $q->max_num_pages < 2) {
        return;
    }

    $current = max(1, (int) $q->get('paged', 1));
    $total = (int) $q->max_num_pages;
    $home = agora_home_url('/');

    echo '<nav class="ap-pagination" aria-label="Posts pagination">';

    // Previous
    if ($current > 1) {
        $prev = $current - 1;
        $url = $prev <= 1 ? $home : rtrim($home, '/') . '/page/' . $prev . '/';
        echo '<a href="' . agora_esc_url($url) . '" rel="prev">Previous</a>';
    } else {
        echo '<span class="disabled" aria-disabled="true">Previous</span>';
    }

    $start = max(1, $current - 2);
    $end = min($total, $current + 2);
    for ($i = $start; $i <= $end; $i++) {
        if ($i === $current) {
            echo '<span class="current" aria-current="page">' . $i . '</span>';
            continue;
        }
        $url = $i <= 1 ? $home : rtrim($home, '/') . '/page/' . $i . '/';
        echo '<a href="' . agora_esc_url($url) . '">' . $i . '</a>';
    }

    if ($current < $total) {
        $url = rtrim($home, '/') . '/page/' . ($current + 1) . '/';
        echo '<a href="' . agora_esc_url($url) . '" rel="next">Next</a>';
    } else {
        echo '<span class="disabled" aria-disabled="true">Next</span>';
    }

    echo '</nav>';
}

/**
 * Linked category names for the current post, or empty when none remain.
 *
 * Empty-name terms are skipped by ap_get_the_category_list().
 */
function agora_get_the_category_list(): string
{
    if (!function_exists('ap_get_the_category_list')) {
        return '';
    }

    // Empty / whitespace-only lists omit the whole "Posted in" line.
    return trim(ap_get_the_category_list(', '));
}

/**
 * Print entry meta (author, date, and categories) for the current post.
 *
 * The "Posted in" category span is omitted when no named categories remain.
 */
function agora_the_entry_meta(): void
{
    $date = function_exists('agora_the_date') ? agora_the_date() : '';
    $author = function_exists('ap_get_the_author') ? ap_get_the_author() : '';
    $categories = agora_get_the_category_list();
    if ($date === '' && $author === '' && $categories === '') {
        return;
    }

    echo '<p class="ap-entry__meta">';
    if ($author !== '') {
        echo '<span class="ap-meta-author">' . agora_esc($author) . '</span>';
    }
    if ($date !== '') {
        $cls = $author !== '' ? ' class="ap-meta-sep"' : '';
        echo '<time' . $cls . ' datetime="' . agora_esc_attr($date) . '">'
            . agora_esc($date) . '</time>';
    }
    if ($categories !== '') {
        $cls = ($author !== '' || $date !== '') ? ' ap-meta-sep' : '';
        echo '<span class="ap-meta-categories' . $cls . '">'
            . '<span class="screen-reader-text">Posted in </span>'
            . $categories
            . '</span>';
    }
    echo '</p>';
}

/**
 * Print a post-footer "Posted in" category list (single posts).
 *
 * Omits the footer when no named categories remain.
 */
function agora_the_entry_footer(): void
{
    $categories = agora_get_the_category_list();
    if ($categories === '') {
        return;
    }

    echo '<footer class="ap-entry__footer">';
    echo '<span class="ap-entry__footer-label">Posted in</span> ';
    echo $categories;
    echo '</footer>';
}

/**
 * Site title from options (blogname), with a safe default.
 */
function agora_site_name(?AP_DB $db = null): string
{
    $name = agora_read_option('blogname', '', $db);

    return $name !== '' ? $name : 'AgoraPress';
}

/**
 * Build an ap-admin URL without requiring the admin shell class.
 */
function agora_admin_path_url(string $file, array $query = [], ?AP_DB $db = null): string
{
    $file = ltrim($file, '/');
    $url = '';

    if (class_exists('AP_Admin', false) && method_exists('AP_Admin', 'url')) {
        try {
            $url = (string) AP_Admin::url($file, $query);
        } catch (Throwable) {
            $url = '';
        }
    }

    if ($url === '') {
        if (function_exists('ap_site_url')) {
            try {
                $url = (string) ap_site_url('ap-admin/' . $file, $db);
            } catch (Throwable) {
                $url = '';
            }
        }
    }

    if ($url === '' && class_exists('AP_Rewrite', false) && method_exists('AP_Rewrite', 'siteUrl')) {
        try {
            $url = (string) AP_Rewrite::siteUrl('ap-admin/' . $file, $db);
        } catch (Throwable) {
            $url = '';
        }
    }

    if ($url === '') {
        $site = agora_read_option('siteurl', '', $db);
        if ($site === '') {
            $site = agora_read_option('home', '', $db);
        }
        $url = $site !== ''
            ? rtrim($site, '/') . '/ap-admin/' . $file
            : '/ap-admin/' . $file;
    }

    // Append query when built without AP_Admin::url (which already merges $query).
    if ($query !== [] && !str_contains($url, '?')) {
        $qs = http_build_query($query);
        if ($qs !== '') {
            $url .= '?' . $qs;
        }
    }

    return $url;
}

/**
 * Whether the current visitor is logged in (theme helper).
 */
function agora_is_user_logged_in(?AP_DB $db = null): bool
{
    if (function_exists('ap_is_user_logged_in') && class_exists('AP_Session', false)) {
        try {
            return ap_is_user_logged_in($db);
        } catch (Throwable) {
            return false;
        }
    }
    if (function_exists('ap_get_current_user_id') && class_exists('AP_Session', false)) {
        try {
            return ap_get_current_user_id($db) > 0;
        } catch (Throwable) {
            return false;
        }
    }

    return false;
}

/**
 * Whether public registration is open for the guest Register link.
 */
function agora_users_can_register(?AP_DB $db = null): bool
{
    if (function_exists('ap_users_can_register')) {
        try {
            return ap_users_can_register($db);
        } catch (Throwable) {
            // fall through
        }
    }
    if (class_exists('AP_Registration', false) && method_exists('AP_Registration', 'usersCanRegister')) {
        try {
            return (bool) AP_Registration::usersCanRegister($db);
        } catch (Throwable) {
            // fall through
        }
    }

    $raw = agora_read_option('users_can_register', '0', $db);

    return $raw === '1' || $raw === 'true' || $raw === 'yes' || $raw === 'on';
}

/**
 * Guest login / register URLs for the header (null when logged in).
 *
 * Register is only included when settings allow public registration.
 *
 * @return array{
 *     login_url: string,
 *     register_url: string,
 *     can_register: bool
 * }|null
 */
function agora_get_guest_auth_links(?AP_DB $db = null): ?array
{
    if (agora_is_user_logged_in($db)) {
        return null;
    }

    $loginUrl = '';
    if (class_exists('AP_Registration', false) && method_exists('AP_Registration', 'loginActionUrl')) {
        try {
            $loginUrl = (string) AP_Registration::loginActionUrl('login', [], $db);
        } catch (Throwable) {
            $loginUrl = '';
        }
    }
    if ($loginUrl === '') {
        $loginUrl = agora_admin_path_url('login.php', [], $db);
    }

    $canRegister = agora_users_can_register($db);
    $registerUrl = '';
    if ($canRegister) {
        if (class_exists('AP_Registration', false) && method_exists('AP_Registration', 'loginActionUrl')) {
            try {
                $registerUrl = (string) AP_Registration::loginActionUrl('register', [], $db);
            } catch (Throwable) {
                $registerUrl = '';
            }
        }
        if ($registerUrl === '') {
            $registerUrl = agora_admin_path_url('login.php', ['action' => 'register'], $db);
        }
    }

    $data = [
        'login_url' => $loginUrl,
        'register_url' => $canRegister ? $registerUrl : '',
        'can_register' => $canRegister && $registerUrl !== '',
    ];

    if (function_exists('ap_apply_filters')) {
        $filtered = ap_apply_filters('agora_guest_auth_links', $data, $db);
        if (is_array($filtered)) {
            $can = !empty($filtered['can_register']);
            $reg = (string) ($filtered['register_url'] ?? '');
            $data = [
                'login_url' => (string) ($filtered['login_url'] ?? $data['login_url']),
                'register_url' => $can ? $reg : '',
                'can_register' => $can && $reg !== '',
            ];
        }
    }

    if ($data['login_url'] === '' && !$data['can_register']) {
        return null;
    }

    return $data;
}

/**
 * Logged-in account indicator data for the header, or null for guests.
 *
 * @return array{
 *     display_name: string,
 *     welcome: string,
 *     profile_url: string,
 *     logout_url: string
 * }|null
 */
function agora_get_account_indicator(?AP_DB $db = null): ?array
{
    if (!agora_is_user_logged_in($db)) {
        return null;
    }

    $user = null;
    if (function_exists('ap_get_current_user')) {
        try {
            $user = ap_get_current_user($db);
        } catch (Throwable) {
            $user = null;
        }
    }

    if (!$user instanceof AP_User) {
        return null;
    }

    $displayName = trim((string) $user->display_name);
    if ($displayName === '') {
        $displayName = trim((string) $user->user_login);
    }
    if ($displayName === '') {
        $displayName = 'Member';
    }

    $profileUrl = agora_admin_path_url('profile.php', [], $db);
    $logoutBase = agora_admin_path_url('login.php', ['action' => 'logout'], $db);
    $logoutUrl = $logoutBase;
    if (function_exists('ap_nonce_url')) {
        try {
            $logoutUrl = ap_nonce_url($logoutBase, 'log-out', '_ap_nonce', (int) $user->ID);
        } catch (Throwable) {
            $logoutUrl = $logoutBase;
        }
    }

    $data = [
        'display_name' => $displayName,
        'welcome' => 'Welcome, ' . $displayName,
        'profile_url' => $profileUrl,
        'logout_url' => $logoutUrl,
    ];

    if (function_exists('ap_apply_filters')) {
        $filtered = ap_apply_filters('agora_account_indicator', $data, $user, $db);
        if (is_array($filtered)) {
            $data = [
                'display_name' => (string) ($filtered['display_name'] ?? $data['display_name']),
                'welcome' => (string) ($filtered['welcome'] ?? $data['welcome']),
                'profile_url' => (string) ($filtered['profile_url'] ?? $data['profile_url']),
                'logout_url' => (string) ($filtered['logout_url'] ?? $data['logout_url']),
            ];
        }
    }

    return $data;
}

/**
 * Print the header account area: welcome/log out when logged in, or
 * Log in (+ Register when public registration is open) for guests.
 */
function agora_the_account_indicator(?AP_DB $db = null): void
{
    $info = agora_get_account_indicator($db);
    if ($info !== null) {
        $name = (string) ($info['display_name'] ?? '');
        $profileUrl = (string) ($info['profile_url'] ?? '');
        $logoutUrl = (string) ($info['logout_url'] ?? '');

        echo '<div class="site-account site-account--user" role="navigation" aria-label="Account">';
        echo '<span class="site-account__welcome">Welcome, ';
        if ($profileUrl !== '' && $name !== '') {
            echo '<a class="site-account__name" href="' . agora_esc_url($profileUrl) . '">'
                . agora_esc($name) . '</a>';
        } else {
            echo agora_esc($name !== '' ? $name : 'Member');
        }
        echo '</span>';

        if ($logoutUrl !== '') {
            echo '<a class="site-account__logout" href="' . agora_esc_url($logoutUrl) . '">Log out</a>';
        }
        echo '</div>';

        return;
    }

    $guest = agora_get_guest_auth_links($db);
    if ($guest === null) {
        return;
    }

    $loginUrl = (string) ($guest['login_url'] ?? '');
    $registerUrl = (string) ($guest['register_url'] ?? '');
    $canRegister = !empty($guest['can_register']) && $registerUrl !== '';

    if ($loginUrl === '' && !$canRegister) {
        return;
    }

    echo '<div class="site-account site-account--guest" role="navigation" aria-label="Account">';
    if ($loginUrl !== '') {
        echo '<a class="site-account__login" href="' . agora_esc_url($loginUrl) . '">Log in</a>';
    }
    if ($canRegister) {
        if ($loginUrl !== '') {
            echo '<span class="site-account__sep" aria-hidden="true">·</span>';
        }
        echo '<a class="site-account__register" href="' . agora_esc_url($registerUrl) . '">Register</a>';
    }
    echo '</div>';
}

/**
 * Site tagline (blogdescription).
 */
function agora_site_description(?AP_DB $db = null): string
{
    return agora_read_option('blogdescription', '', $db);
}

/**
 * Escape and print the current post title.
 */
function agora_the_title(): void
{
    if (function_exists('ap_the_title')) {
        ap_the_title();

        return;
    }
    global $ap_post;
    $title = $ap_post instanceof AP_Post ? (string) $ap_post->post_title : '';
    echo function_exists('ap_esc_html') ? ap_esc_html($title) : htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Print the current post content (formatted HTML / legacy markup → safe display).
 */
function agora_the_content(): void
{
    if (function_exists('ap_the_content')) {
        ap_the_content();

        return;
    }
    global $ap_post;
    $content = $ap_post instanceof AP_Post ? (string) $ap_post->post_content : '';
    // Fallback when core template tags are unavailable.
    if (function_exists('ap_format_content')) {
        echo ap_format_content($content, ['mode' => 'auto', 'context' => 'post']);

        return;
    }
    $escaped = function_exists('ap_esc_html')
        ? ap_esc_html($content)
        : htmlspecialchars($content, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    echo nl2br($escaped, false);
}

/**
 * Permalink for the current post in the loop.
 */
function agora_the_permalink(): string
{
    if (function_exists('ap_get_the_permalink')) {
        return ap_get_the_permalink();
    }
    global $ap_post;
    if (!$ap_post instanceof AP_Post) {
        return '';
    }
    if (function_exists('ap_get_permalink') && class_exists('AP_Rewrite', false)) {
        return ap_get_permalink($ap_post);
    }

    return '?p=' . (int) $ap_post->ID;
}

/**
 * Formatted post date for the current post.
 */
function agora_the_date(): string
{
    if (function_exists('ap_get_the_date')) {
        return ap_get_the_date();
    }
    global $ap_post;
    if (!$ap_post instanceof AP_Post || $ap_post->post_date === '') {
        return '';
    }

    $ts = strtotime((string) $ap_post->post_date);

    return $ts !== false ? date('Y-m-d', $ts) : (string) $ap_post->post_date;
}

/**
 * Read a string option value (theme-local helper; Options API lands later).
 */
function agora_read_option(string $name, string $default = '', ?AP_DB $db = null): string
{
    try {
        if ($db === null && function_exists('ap_db')) {
            $db = ap_db();
        }
        if (!$db instanceof AP_DB) {
            return $default;
        }
        $val = $db->getVar(
            'SELECT option_value FROM ' . $db->quoteIdentifier($db->table('options'))
            . ' WHERE option_name = ? LIMIT 1',
            [$name]
        );
        if ($val === null || $val === '') {
            return $default;
        }

        return (string) $val;
    } catch (Throwable) {
        return $default;
    }
}

/**
 * Insert or update a string option.
 */
function agora_write_option(string $name, string $value, ?AP_DB $db = null): bool
{
    try {
        if ($db === null && function_exists('ap_db')) {
            $db = ap_db();
        }
        if (!$db instanceof AP_DB) {
            return false;
        }
        $existing = $db->getVar(
            'SELECT option_id FROM ' . $db->quoteIdentifier($db->table('options'))
            . ' WHERE option_name = ? LIMIT 1',
            [$name]
        );
        if ($existing !== null) {
            return $db->update(
                'options',
                ['option_value' => $value],
                ['option_name' => $name]
            ) !== false;
        }

        return $db->insert('options', [
            'option_name' => $name,
            'option_value' => $value,
            'autoload' => 'yes',
        ]) !== false;
    } catch (Throwable) {
        return false;
    }
}
