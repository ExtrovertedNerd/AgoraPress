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
            'supports' => ['title', 'editor', 'author', 'excerpt', 'revisions', 'thumbnail'],
        ]);
    }

    public static function path(?string $slug = null): string
    {
        if (null === $slug || '' === $slug) {
            return '/' . self::ARCHIVE_SLUG . '/';
        }

        $clean = trim($slug, '/');
        return '/' . self::ARCHIVE_SLUG . '/' . $clean . '/';
    }

    public static function topicPath(string $topicSlug): string
    {
        $clean = trim($topicSlug, '/');
        if ('' === $clean) {
            return self::path();
        }

        return '/' . self::ARCHIVE_SLUG . '/topic/' . $clean . '/';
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

            return AP_Rewrite::homeUrl(self::path($slug), $db);
        }

        return self::path($slug);
    }

    public static function archiveUrl(?AP_DB $db = null): string
    {
        if (class_exists(AP_Rewrite::class, false)) {
            if (!AP_Rewrite::usingPermalinks($db)) {
                return AP_Rewrite::homeUrl('?post_type=' . self::TYPE, $db);
            }

            return AP_Rewrite::homeUrl(self::path(), $db);
        }

        return self::path();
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

            return AP_Rewrite::homeUrl(self::topicPath($topicSlug), $db);
        }

        return self::topicPath($topicSlug);
    }

    /**
     * @return array<string, string>
     */
    public static function rewriteRules(): array
    {
        return [
            'articles/topic/([^/]+)/page/?([0-9]{1,})/?$' => 'post_type=article&article_topic=$matches[1]&paged=$matches[2]',
            'articles/topic/([^/]+)/?$' => 'post_type=article&article_topic=$matches[1]',
            'articles/page/?([0-9]{1,})/?$' => 'post_type=article&paged=$matches[1]',
            'articles/?$' => 'post_type=article',
            'articles/([^/]+)/?$' => 'post_type=article&name=$matches[1]',
        ];
    }
}
