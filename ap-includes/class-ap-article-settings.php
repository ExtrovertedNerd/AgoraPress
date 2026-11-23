<?php

/**
 * Articles module behavior settings (ACP Settings > Articles).
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Article_Settings
{
    public const OPTION_BASE = 'article_base';

    public const OPTION_PER_PAGE = 'article_per_page';

    public const OPTION_TOC = 'article_toc';

    public const OPTION_TOC_MIN = 'article_toc_min_headings';

    public const OPTION_TOC_MAX_DEPTH = 'article_toc_max_depth';

    public const OPTION_SHOW_HISTORY = 'article_show_history';

    public const OPTION_SHOW_SERIES = 'article_show_series';

    public const OPTION_SHOW_BYLINE = 'article_show_byline';

    public const OPTION_DEFAULT_COMMENT = 'article_default_comment_status';

    public const DEFAULT_BASE = 'articles';

    /**
     * URL base slug (default "articles").
     */
    public static function base(?AP_DB $db = null): string
    {
        $raw = class_exists('AP_Options', false)
            ? (string) AP_Options::get(self::OPTION_BASE, self::DEFAULT_BASE, $db)
            : self::DEFAULT_BASE;

        return self::sanitizeBase($raw);
    }

    /**
     * Articles per archive page. Default is the blog posts-per-page setting.
     */
    public static function perPage(?AP_DB $db = null): int
    {
        $raw = 0;
        if (class_exists('AP_Options', false)) {
            $raw = (int) AP_Options::get(self::OPTION_PER_PAGE, 0, $db);
        }
        if ($raw > 0) {
            return max(1, min(100, $raw));
        }
        if (class_exists('AP_Options', false) && method_exists('AP_Options', 'postsPerPage')) {
            return AP_Options::postsPerPage($db);
        }

        return 10;
    }

    public static function tocEnabled(?AP_DB $db = null): bool
    {
        return self::flag(self::OPTION_TOC, '1', $db);
    }

    public static function tocMinHeadings(?AP_DB $db = null): int
    {
        $n = 3;
        if (class_exists('AP_Options', false)) {
            $n = (int) AP_Options::get(self::OPTION_TOC_MIN, 3, $db);
        }

        return max(1, min(50, $n));
    }

    /**
     * Maximum heading level included in the TOC (2-4). Default 3 (h3).
     */
    public static function tocMaxDepth(?AP_DB $db = null): int
    {
        $n = 3;
        if (class_exists('AP_Options', false)) {
            $n = (int) AP_Options::get(self::OPTION_TOC_MAX_DEPTH, 3, $db);
        }

        return max(2, min(4, $n));
    }

    public static function showHistory(?AP_DB $db = null): bool
    {
        return self::flag(self::OPTION_SHOW_HISTORY, '1', $db);
    }

    public static function showSeries(?AP_DB $db = null): bool
    {
        return self::flag(self::OPTION_SHOW_SERIES, '1', $db);
    }

    public static function showByline(?AP_DB $db = null): bool
    {
        return self::flag(self::OPTION_SHOW_BYLINE, '1', $db);
    }

    /**
     * Default comment_status for new articles. Falls back to the blog
     * discussion default, then "open".
     */
    public static function defaultCommentStatus(?AP_DB $db = null): string
    {
        $raw = '';
        if (class_exists('AP_Options', false)) {
            $raw = strtolower(trim((string) AP_Options::get(self::OPTION_DEFAULT_COMMENT, '', $db)));
        }
        if ($raw === 'open' || $raw === 'closed') {
            return $raw;
        }
        $blog = 'open';
        if (class_exists('AP_Options', false)) {
            $blog = strtolower(trim((string) AP_Options::get('default_comment_status', 'open', $db)));
        }

        return $blog === 'closed' ? 'closed' : 'open';
    }

    /**
     * Persist Settings > Articles. Checkbox keys omitted from the form are off.
     *
     * @param array<string, mixed> $input
     */
    public static function update(array $input, ?AP_DB $db = null): bool
    {
        if (!class_exists('AP_Options', false)) {
            return false;
        }

        $ok = true;
        $ok = AP_Options::update(self::OPTION_BASE, self::sanitizeBase((string) ($input[self::OPTION_BASE] ?? '')), $db) && $ok;

        $perPage = (int) ($input[self::OPTION_PER_PAGE] ?? 0);
        $perPage = $perPage > 0 ? max(1, min(100, $perPage)) : 0;
        $ok = AP_Options::update(self::OPTION_PER_PAGE, (string) $perPage, $db) && $ok;

        $ok = AP_Options::update(self::OPTION_TOC, self::checkboxOn($input, self::OPTION_TOC) ? '1' : '0', $db) && $ok;
        $min = max(1, min(50, (int) ($input[self::OPTION_TOC_MIN] ?? 3)));
        $ok = AP_Options::update(self::OPTION_TOC_MIN, (string) $min, $db) && $ok;
        $depth = max(2, min(4, (int) ($input[self::OPTION_TOC_MAX_DEPTH] ?? 3)));
        $ok = AP_Options::update(self::OPTION_TOC_MAX_DEPTH, (string) $depth, $db) && $ok;

        $ok = AP_Options::update(self::OPTION_SHOW_HISTORY, self::checkboxOn($input, self::OPTION_SHOW_HISTORY) ? '1' : '0', $db) && $ok;
        $ok = AP_Options::update(self::OPTION_SHOW_SERIES, self::checkboxOn($input, self::OPTION_SHOW_SERIES) ? '1' : '0', $db) && $ok;
        $ok = AP_Options::update(self::OPTION_SHOW_BYLINE, self::checkboxOn($input, self::OPTION_SHOW_BYLINE) ? '1' : '0', $db) && $ok;

        $comment = strtolower(trim((string) ($input[self::OPTION_DEFAULT_COMMENT] ?? '')));
        if ($comment !== 'open' && $comment !== 'closed') {
            $comment = self::defaultCommentStatus($db);
        }
        $ok = AP_Options::update(self::OPTION_DEFAULT_COMMENT, $comment, $db) && $ok;

        if ($ok && class_exists('AP_Rewrite', false) && method_exists('AP_Rewrite', 'flushRules')) {
            AP_Rewrite::flushRules($db);
        }

        return $ok;
    }

    public static function sanitizeBase(string $raw): string
    {
        $slug = strtolower(trim($raw));
        $slug = (string) preg_replace('/[^a-z0-9-]+/', '-', $slug);
        $slug = trim($slug, '-');
        $reserved = [
            '', 'admin', 'ap-admin', 'wp-admin', 'sitemap', 'robots', 'rest',
            'forums', 'forum', 'blog', 'page', 'pages', 'category', 'tag',
            'author', 'search', 'feed',
        ];
        if (in_array($slug, $reserved, true) || strlen($slug) > 64) {
            return self::DEFAULT_BASE;
        }

        return $slug;
    }

    private static function flag(string $option, string $default, ?AP_DB $db): bool
    {
        if (!class_exists('AP_Options', false)) {
            return !in_array($default, ['0', 'false', 'no', 'off', ''], true);
        }
        $raw = strtolower(trim((string) AP_Options::get($option, $default, $db)));

        return !in_array($raw, ['0', 'false', 'no', 'off', ''], true);
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function checkboxOn(array $input, string $key): bool
    {
        if (!array_key_exists($key, $input)) {
            return false;
        }
        $raw = $input[$key];

        return $raw === true || $raw === 1 || $raw === '1' || $raw === 'on' || $raw === 'yes';
    }
}
