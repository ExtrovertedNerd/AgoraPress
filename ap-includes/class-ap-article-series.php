<?php

/**
 * Article series linking and navigation.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Article_Series
{
    public const META_SLUG = '_ap_article_series';
    public const META_ORDER = '_ap_article_series_order';

    private static function normalizeSlug(string $slug): string
    {
        $slug = trim(strtolower($slug));
        $slug = preg_replace('/[^a-z0-9-]+/', '-', $slug);
        return trim($slug, '-');
    }

    public static function set(int $postId, string $slug, int $order = 0, ?AP_DB $db = null): bool
    {
        if ($postId < 1) {
            return false;
        }

        $slug = self::normalizeSlug($slug);
        if ('' === $slug) {
            return self::clear($postId, $db);
        }

        $orderStr = (string) max(0, $order);
        $slugOk = AP_Post::updateMeta($postId, self::META_SLUG, $slug, $db);
        $orderOk = AP_Post::updateMeta($postId, self::META_ORDER, $orderStr, $db);

        return $slugOk && $orderOk;
    }

    public static function clear(int $postId, ?AP_DB $db = null): bool
    {
        if ($postId < 1) {
            return false;
        }

        $slugDel = AP_Post::deleteMeta($postId, self::META_SLUG, $db);
        $orderDel = AP_Post::deleteMeta($postId, self::META_ORDER, $db);

        return $slugDel && $orderDel;
    }

    public static function slug(int $postId, ?AP_DB $db = null): string
    {
        $val = AP_Post::getMeta($postId, self::META_SLUG, true, $db);
        return is_string($val) ? $val : '';
    }

    public static function order(int $postId, ?AP_DB $db = null): int
    {
        $val = AP_Post::getMeta($postId, self::META_ORDER, true, $db);
        if (null === $val || '' === $val) {
            return 0;
        }

        return is_numeric($val) ? (int) $val : 0;
    }

    /**
     * @return list<AP_Post>
     */
    public static function members(string $seriesSlug, ?AP_DB $db = null): array
    {
        $slug = self::normalizeSlug($seriesSlug);
        if ('' === $slug) {
            return [];
        }

        $query = new AP_Query([
            'post_type' => 'article',
            'post_status' => 'publish',
            'meta_key' => self::META_SLUG,
            'meta_value' => $slug,
            'posts_per_page' => 100,
        ], $db);

        $posts = $query->posts ?? [];

        usort($posts, static function (AP_Post $a, AP_Post $b) use ($db): int {
            $orderA = self::order($a->ID, $db);
            $orderB = self::order($b->ID, $db);
            if ($orderA !== $orderB) {
                return $orderA <=> $orderB;
            }
            if ($a->post_date !== $b->post_date) {
                return $a->post_date <=> $b->post_date;
            }
            return $a->ID <=> $b->ID;
        });

        return $posts;
    }

    /**
     * @return array{series: string, members: list<AP_Post>, previous: ?AP_Post, next: ?AP_Post}
     */
    public static function neighbors(int $postId, ?AP_DB $db = null): array
    {
        $series = self::slug($postId, $db);
        if ('' === $series) {
            return ['series' => '', 'members' => [], 'previous' => null, 'next' => null];
        }

        $members = self::members($series, $db);
        $prev = null;
        $next = null;

        for ($i = 0, $count = count($members); $i < $count; $i++) {
            if ($members[$i]->ID === $postId) {
                if ($i > 0) {
                    $prev = $members[$i - 1];
                }
                if ($i < $count - 1) {
                    $next = $members[$i + 1];
                }
                break;
            }
        }

        return ['series' => $series, 'members' => $members, 'previous' => $prev, 'next' => $next];
    }

    public static function navHtml(int $postId, ?AP_DB $db = null): string
    {
        $series = self::slug($postId, $db);
        if ('' === $series) {
            return '';
        }

        $nav = self::neighbors($postId, $db);
        $prev = $nav['previous'];
        $next = $nav['next'];

        $escSeries = htmlspecialchars($series, ENT_QUOTES, 'UTF-8');
        $html = '<nav class="ap-article-series" aria-label="Series"><p class="ap-article-series__name">' . $escSeries . '</p>';

        if (null !== $prev) {
            $href = class_exists(AP_Article::class) ? AP_Article::path($prev->post_name) : '/articles/' . $prev->post_name . '/';
            $escHref = htmlspecialchars($href, ENT_QUOTES, 'UTF-8');
            $escTitle = htmlspecialchars($prev->post_title, ENT_QUOTES, 'UTF-8');
            $html .= '<a class="ap-article-series__prev" href="' . $escHref . '">' . $escTitle . '</a>';
        }

        if (null !== $next) {
            $href = class_exists(AP_Article::class) ? AP_Article::path($next->post_name) : '/articles/' . $next->post_name . '/';
            $escHref = htmlspecialchars($href, ENT_QUOTES, 'UTF-8');
            $escTitle = htmlspecialchars($next->post_title, ENT_QUOTES, 'UTF-8');
            $html .= '<a class="ap-article-series__next" href="' . $escHref . '">' . $escTitle . '</a>';
        }

        $html .= '</nav>';

        return $html;
    }
}
