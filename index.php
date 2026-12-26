<?php

/**
 * AgoraPress front controller.
 *
 * Loads the bootstrap. If the site is not installed (no ap-config.php),
 * bootstrap exits with a friendly 503 page. When installed, parses the
 * request path into query vars (pretty permalinks / rewrite rules), builds
 * the main AP_Query, and renders via the theme template hierarchy.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

// Absolute filesystem path to the AgoraPress root, with trailing slash.
if (!defined('AP_ABSPATH')) {
    define('AP_ABSPATH', __DIR__ . '/');
}

require AP_ABSPATH . 'ap-includes/bootstrap.php';

ap_bootstrap();

// AP-009: clickjacking and MIME-sniffing headers (filter: ap_security_headers).
// Sent before any early exit (REST, feeds, sitemap, redirects, comment errors).
if (class_exists('AP_Security_Guard', false)) {
    AP_Security_Guard::sendHeaders();
}

// Installed and core loaded — resolve the public request into the main query.
$apRewriteVars = [];
if (function_exists('ap_parse_request') && class_exists('AP_Rewrite', false)) {
    $apRewriteVars = ap_parse_request();
    // Short links /go/<slug> log and redirect before REST, feeds, and the theme.
    if (class_exists('AP_Analytics_Links', false)) {
        AP_Analytics_Links::maybeHandleRequest();
    }
    // REST API short-circuits before feeds / theme.
    if (
        class_exists('AP_Rest', false)
        && AP_Rest::isRestRequest($apRewriteVars)
    ) {
        try {
            AP_Rest::serve($apRewriteVars);
        } catch (Throwable) {
            if (!headers_sent()) {
                http_response_code(503);
                header('Content-Type: application/json; charset=utf-8');
            }
            echo '{"code":"rest_unavailable","message":"REST API temporarily unavailable.","data":{"status":503}}';
            exit(0);
        }
    }
    // Syndication feeds (RSS/Atom) short-circuit before the theme.
    if (
        class_exists('AP_Feed', false)
        && AP_Feed::isFeedRequest($apRewriteVars)
    ) {
        try {
            AP_Feed::serve($apRewriteVars);
        } catch (Throwable) {
            if (!headers_sent()) {
                http_response_code(503);
                header('Content-Type: text/plain; charset=utf-8');
            }
            echo 'Feed temporarily unavailable.';
            exit(0);
        }
    }
    // XML sitemaps + robots.txt short-circuit before the theme.
    if (
        class_exists('AP_Sitemap', false)
        && (
            AP_Sitemap::isSitemapRequest($apRewriteVars)
            || AP_Sitemap::isRobotsRequest($apRewriteVars)
        )
    ) {
        try {
            AP_Sitemap::serve($apRewriteVars);
        } catch (Throwable) {
            if (!headers_sent()) {
                http_response_code(503);
                header('Content-Type: text/plain; charset=utf-8');
            }
            echo 'Sitemap temporarily unavailable.';
            exit(0);
        }
    }
    // One-click topic-notify unsubscribe (HMAC token; no session).
    if (class_exists('AP_Forum_Notify', false)) {
        try {
            $apForumUnsubRedirect = AP_Forum_Notify::maybeHandleSignedUnsubscribe();
            if (is_string($apForumUnsubRedirect) && $apForumUnsubRedirect !== '') {
                if (!headers_sent()) {
                    header('Location: ' . $apForumUnsubRedirect, true, 302);
                }
                exit(0);
            }
        } catch (Throwable) {
            // Fall through to normal render.
        }
    }
    // Forum create-topic / reply forms (POST → redirect before render).
    if (class_exists('AP_Forum_Front', false) && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        try {
            $apForumRedirect = AP_Forum_Front::handlePost();
            if (is_string($apForumRedirect) && $apForumRedirect !== '') {
                if (!headers_sent()) {
                    header('Location: ' . $apForumRedirect, true, 302);
                }
                exit(0);
            }
        } catch (Throwable) {
            // Fall through to normal render with an error notice if set.
        }
    }
    // Post password form (AP-095): POST → set unlock cookie → redirect before render.
    if (function_exists('ap_handle_post_password_form_post') && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        try {
            $apPostPassRedirect = ap_handle_post_password_form_post();
            if ($apPostPassRedirect !== '') {
                if (!headers_sent()) {
                    header('Location: ' . $apPostPassRedirect, true, 303);
                }
                exit(0);
            }
        } catch (Throwable) {
            // Fall through to normal render (the post stays locked).
        }
    }
    // Blog comment form (POST → redirect before render).
    if (function_exists('ap_handle_comment_form_post') && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        try {
            $apCommentRedirect = ap_handle_comment_form_post();
            if (is_string($apCommentRedirect) && $apCommentRedirect !== '') {
                if (!headers_sent()) {
                    header('Location: ' . $apCommentRedirect, true, 302);
                }
                exit(0);
            }
        } catch (Throwable $apCommentEx) {
            // Prefer a redirect with an error token over a silent fall-through
            // (logged-in posts previously threw on AP_User::get and looked like a no-op).
            if (isset($_POST['ap_comment_action']) && (string) $_POST['ap_comment_action'] === 'ap_comment_post') {
                $postId = (int) ($_POST['comment_post_ID'] ?? $_POST['post_ID'] ?? 0);
                $failUrl = '';
                if ($postId > 0 && function_exists('ap_get_permalink') && class_exists('AP_Post', false)) {
                    try {
                        $failPost = AP_Post::get($postId);
                        if ($failPost !== null) {
                            $failUrl = ap_get_permalink($failPost);
                        }
                    } catch (Throwable) {
                        $failUrl = '';
                    }
                }
                if ($failUrl === '' && function_exists('ap_home_url')) {
                    $failUrl = ap_home_url('/');
                }
                if ($failUrl !== '' && !headers_sent()) {
                    $sep = str_contains($failUrl, '?') ? '&' : '?';
                    header('Location: ' . $failUrl . $sep . 'comment_error=server#respond', true, 302);
                    exit(0);
                }
            }
            unset($apCommentEx);
            // Fall through to normal render when we cannot redirect.
        }
    }
    if (function_exists('ap_set_query') && class_exists('AP_Query', false)) {
        try {
            $apMainQuery = AP_Rewrite::queryFromVars($apRewriteVars);
            // Enrich forum query vars (names, caps) + side effects (views, online).
            if (class_exists('AP_Forum_Front', false) && AP_Forum_Front::isForumRequest($apMainQuery)) {
                AP_Forum_Front::applyToQuery($apMainQuery);
            }
            ap_set_query($apMainQuery);
            // Never page-cache a preview, a non-public post (AP-011, AP-012)
            // or a password-protected post (AP-095).
            $apMainPost = $apMainQuery->post;
            if (
                class_exists('AP_Page_Cache', false)
                && AP_Page_Cache::mainPostIsUncacheable(
                    $apMainPost instanceof AP_Post ? $apMainPost : null,
                    (bool) $apMainQuery->is_preview
                )
            ) {
                AP_Page_Cache::skipRequest();
                if (function_exists('ap_nocache_headers')) {
                    ap_nocache_headers();
                }
            }
            unset($apMainPost);
        } catch (Throwable) {
            // DB may be unavailable in partial installs; empty main query (no SQL).
            if (!isset($GLOBALS['ap_query']) || !$GLOBALS['ap_query'] instanceof AP_Query) {
                ap_set_query(new AP_Query());
            }
        }
    }
}

// Front-end template loader + classic hierarchy.
if (class_exists('AP_Theme', false)) {
    try {
        if (function_exists('ap_template_loader')) {
            ap_template_loader();
        } else {
            AP_Theme::render();
        }
    } catch (Throwable) {
        // Partial install / DB down: avoid fatal on public front controller.
        if (!headers_sent()) {
            http_response_code(503);
            header('Content-Type: text/html; charset=utf-8');
        }
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>AgoraPress</title></head>'
            . '<body><p>AgoraPress is temporarily unable to display this page.</p></body></html>';
    }
}
