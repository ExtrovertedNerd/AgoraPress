<?php

/**
 * Generic archive template (author, date, CPT, tax fallback).
 *
 * @package Agora
 */

declare(strict_types=1);

AP_Theme::getHeader();

$heading = 'Archive';
$agoraArchiveTermName = static function (string $slug, int $id, string $taxonomy): string {
    if (!class_exists('AP_Taxonomy', false)) {
        return $slug;
    }
    $term = null;
    if ($slug !== '') {
        $term = AP_Taxonomy::getTermBySlug(rawurldecode($slug), $taxonomy);
    } elseif ($id > 0) {
        $term = AP_Taxonomy::getTerm($id, $taxonomy);
    }
    if (is_object($term) && isset($term->name) && (string) $term->name !== '') {
        return (string) $term->name;
    }

    return $slug;
};
if (isset($GLOBALS['ap_query']) && $GLOBALS['ap_query'] instanceof AP_Query) {
    $q = $GLOBALS['ap_query'];
    if ($q->is_category) {
        $name = $agoraArchiveTermName((string) $q->get('category_name', ''), (int) $q->get('cat', 0), 'category');
        $heading = $name !== '' ? 'Category: ' . $name : 'Category';
    } elseif ($q->is_tag) {
        $name = $agoraArchiveTermName((string) $q->get('tag', ''), (int) $q->get('tag_id', 0), 'post_tag');
        $heading = $name !== '' ? 'Tag: ' . $name : 'Tag';
    } elseif ($q->is_author) {
        $name = (string) $q->get('author_name', '');
        $authorId = (int) $q->get('author', 0);
        if ($authorId > 0 && class_exists('AP_User', false)) {
            $authorUser = AP_User::getBy('id', $authorId);
            if ($authorUser !== null) {
                $name = (string) ($authorUser->display_name !== '' ? $authorUser->display_name : $authorUser->user_login);
            }
        }
        $heading = $name !== '' ? 'Author: ' . $name : 'Author';
    } elseif ($q->is_search) {
        $heading = 'Search results';
    } elseif ($q->is_date) {
        $heading = 'Date archive';
    }
}

echo '<h1 class="ap-archive-title">'
    . (function_exists('ap_esc_html') ? ap_esc_html($heading) : htmlspecialchars($heading, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
    . '</h1>';

if (function_exists('ap_have_posts') && ap_have_posts()) {
    while (ap_have_posts()) {
        ap_the_post();
        $permalink = function_exists('agora_the_permalink') ? agora_the_permalink() : '';
        $excerpt = function_exists('ap_get_the_excerpt') ? ap_get_the_excerpt() : '';
        ?>
        <article class="ap-entry">
            <h2 class="ap-entry__title">
                <?php if ($permalink !== '') : ?>
                    <a href="<?php echo function_exists('ap_esc_url') ? ap_esc_url($permalink) : htmlspecialchars($permalink, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">
                        <?php agora_the_title(); ?>
                    </a>
                <?php else : ?>
                    <?php agora_the_title(); ?>
                <?php endif; ?>
            </h2>
            <?php
            if (function_exists('agora_the_entry_meta')) {
                agora_the_entry_meta();
            }
            ?>
            <?php if ($excerpt !== '') : ?>
                <div class="ap-entry__excerpt"><?php echo function_exists('ap_esc_html') ? ap_esc_html($excerpt) : htmlspecialchars($excerpt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></div>
            <?php else : ?>
                <div class="ap-entry__content">
                    <?php agora_the_content(); ?>
                </div>
            <?php endif; ?>
        </article>
        <?php
    }
    if (function_exists('agora_the_posts_pagination')) {
        agora_the_posts_pagination();
    }
} else {
    echo '<div class="ap-empty" role="status"><p>No posts in this archive.</p></div>';
}

AP_Theme::getFooter();
