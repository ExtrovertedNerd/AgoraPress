<?php

/**
 * Article post type and URL helpers.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Article
{
    public const TYPE = 'article';
    public const ARCHIVE_SLUG = 'articles';

    public static function register(): void
    {
        if (class_exists(AP_Post::class)) {
            AP_Post::ensureBuiltins();
        }

        AP_Post::registerType(self::TYPE, [
            'label' => 'Articles',
            'public' => true,
            'hierarchical' => false,
            'has_archive' => true,
            'show_ui' => true,
            'capability_type' => 'post',
            'rewrite' => ['slug' => self::ARCHIVE_SLUG],
            'menu_position' => 21,
            'supports' => ['title', 'editor', 'author', 'excerpt', 'revisions', 'thumbnail', 'comments'],
        ]);
    }

    /**
     * Whether the Articles module is enabled (default on when the option is missing).
     */
    public static function isEnabled(?AP_DB $db = null): bool
    {
        if (class_exists('AP_Options', false) && method_exists('AP_Options', 'isModuleEnabled')) {
            return AP_Options::isModuleEnabled('articles', $db);
        }

        return true;
    }

    /**
     * Current URL base slug (default {@see ARCHIVE_SLUG}).
     */
    public static function archiveSlug(?AP_DB $db = null): string
    {
        if (class_exists('AP_Article_Settings', false)) {
            return AP_Article_Settings::base($db);
        }

        return self::ARCHIVE_SLUG;
    }

    public static function path(?string $slug = null, ?AP_DB $db = null): string
    {
        $base = self::archiveSlug($db);
        if (null === $slug || '' === $slug) {
            return '/' . $base . '/';
        }

        $clean = trim($slug, '/');
        return '/' . $base . '/' . $clean . '/';
    }

    public static function topicPath(string $topicSlug, ?AP_DB $db = null): string
    {
        $clean = trim($topicSlug, '/');
        if ('' === $clean) {
            return self::path(null, $db);
        }

        return '/' . self::archiveSlug($db) . '/topic/' . $clean . '/';
    }

    public static function permalink(AP_Post|int $post, ?AP_DB $db = null): string
    {
        if (is_int($post)) {
            $post = AP_Post::get($post, $db);
        }

        if (null === $post || self::TYPE !== $post->post_type) {
            return '';
        }

        $id = (int) $post->ID;
        $slug = '' !== $post->post_name ? $post->post_name : (string) $id;

        if (class_exists(AP_Rewrite::class, false)) {
            if (!AP_Rewrite::usingPermalinks($db)) {
                return AP_Rewrite::homeUrl('?post_type=' . self::TYPE . '&p=' . $id, $db);
            }

            return AP_Rewrite::homeUrl(self::path($slug, $db), $db);
        }

        return self::path($slug, $db);
    }

    public static function archiveUrl(?AP_DB $db = null): string
    {
        if (class_exists(AP_Rewrite::class, false)) {
            if (!AP_Rewrite::usingPermalinks($db)) {
                return AP_Rewrite::homeUrl('?post_type=' . self::TYPE, $db);
            }

            return AP_Rewrite::homeUrl(self::path(null, $db), $db);
        }

        return self::path(null, $db);
    }

    public static function topicUrl(string $topicSlug, ?AP_DB $db = null): string
    {
        $clean = trim($topicSlug, '/');
        if ('' === $clean) {
            return self::archiveUrl($db);
        }

        if (class_exists(AP_Rewrite::class, false)) {
            if (!AP_Rewrite::usingPermalinks($db)) {
                return AP_Rewrite::homeUrl('?post_type=' . self::TYPE . '&article_topic=' . rawurlencode($clean), $db);
            }

            return AP_Rewrite::homeUrl(self::topicPath($topicSlug, $db), $db);
        }

        return self::topicPath($topicSlug, $db);
    }

    /**
     * @return array<string, string>
     */
    public static function rewriteRules(?AP_DB $db = null): array
    {
        if (!self::isEnabled($db)) {
            return [];
        }

        // archiveSlug() is already limited to [a-z0-9-]; do not preg_quote (it escapes hyphens).
        $base = self::archiveSlug($db);

        return [
            $base . '/topic/([^/]+)/page/?([0-9]{1,})/?$' => 'post_type=article&article_topic=$matches[1]&paged=$matches[2]',
            $base . '/topic/([^/]+)/?$' => 'post_type=article&article_topic=$matches[1]',
            $base . '/page/?([0-9]{1,})/?$' => 'post_type=article&paged=$matches[1]',
            $base . '/?$' => 'post_type=article',
            $base . '/([^/]+)/?$' => 'post_type=article&name=$matches[1]',
        ];
    }
}
