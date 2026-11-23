<?php

/**
 * Article topics taxonomy and listing.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Article_Topics
{
    public const TAXONOMY = 'article_topic';

    public static function register(): void
    {
        if (class_exists(AP_Taxonomy::class)) {
            AP_Taxonomy::ensureBuiltins();
        }

        AP_Taxonomy::register(self::TAXONOMY, [
            'label' => 'Topics',
            'labels' => [
                'singular_name' => 'Topic',
                'menu_name' => 'Topics',
            ],
            'public' => true,
            'hierarchical' => true,
            'show_ui' => true,
            'show_admin_column' => true,
            'object_type' => ['article'],
            'query_var' => 'article_topic',
            'rewrite' => ['slug' => 'articles/topic'],
        ]);
    }

    /**
     * Assign topics, creating missing terms (hierarchical taxonomies do not
     * auto-create from slugs inside AP_Taxonomy::setObjectTerms).
     *
     * @param list<int|string> $terms
     *
     * @return list<object>|array<string, mixed>
     */
    public static function set(int $postId, array $terms, ?AP_DB $db = null): array
    {
        if ($postId < 1) {
            return [];
        }

        $resolved = [];
        foreach ($terms as $item) {
            if (is_int($item) || (is_string($item) && ctype_digit($item))) {
                $id = (int) $item;
                if ($id > 0) {
                    $resolved[] = $id;
                }
                continue;
            }
            if (!is_string($item)) {
                continue;
            }
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            $created = AP_Taxonomy::insertTerm($item, self::TAXONOMY, [], $db);
            if (is_array($created) && isset($created['term_id'])) {
                $resolved[] = (int) $created['term_id'];
            }
        }

        return AP_Taxonomy::setObjectTerms($postId, $resolved, self::TAXONOMY, false, $db);
    }

    public static function get(int $postId, ?AP_DB $db = null): array
    {
        return AP_Taxonomy::getObjectTerms($postId, self::TAXONOMY, [], $db) ?: [];
    }

    public static function applyQueryVars(array $qv): array
    {
        $topic = $qv['article_topic'] ?? '';
        $slug = trim((string) $topic);

        if ('' !== $slug) {
            $qv['post_type'] = 'article';

            $taxQuery = $qv['tax_query'] ?? [];
            $taxQuery[] = [
                'taxonomy' => self::TAXONOMY,
                'field' => 'slug',
                'terms' => [$slug],
            ];
            $qv['tax_query'] = $taxQuery;
        }

        return $qv;
    }

    /**
     * @return list<AP_Post>
     */
    public static function list(?string $topicSlug = null, array $args = [], ?AP_DB $db = null): array
    {
        $slug = trim((string) $topicSlug);

        if ('' !== $slug && null === AP_Taxonomy::getTermBySlug($slug, self::TAXONOMY, $db)) {
            return [];
        }

        $queryArgs = [
            'post_type' => 'article',
            'post_status' => $args['post_status'] ?? 'publish',
            'posts_per_page' => $args['posts_per_page'] ?? 10,
            'paged' => $args['paged'] ?? 1,
            'orderby' => $args['orderby'] ?? 'date',
            'order' => $args['order'] ?? 'DESC',
        ];

        if ('' !== $slug) {
            $queryArgs['tax_query'] = [
                [
                    'taxonomy' => self::TAXONOMY,
                    'field' => 'slug',
                    'terms' => [$slug],
                ],
            ];
        }

        $query = new AP_Query($queryArgs, $db);
        return $query->posts ?? [];
    }
}
