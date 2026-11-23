<?php

/**
 * Articles archive (/articles/) grouped listing by topic when available.
 *
 * @package Agora
 */

declare(strict_types=1);

AP_Theme::getHeader();

$heading = 'Articles';
$db = function_exists('ap_db') ? ap_db() : null;
if (isset($GLOBALS['ap_query']) && $GLOBALS['ap_query'] instanceof AP_Query) {
    $topicSlug = trim((string) $GLOBALS['ap_query']->get('article_topic', ''));
    if ($topicSlug !== '' && class_exists('AP_Taxonomy', false) && $db !== null) {
        $term = AP_Taxonomy::getTermBySlug($topicSlug, 'article_topic', $db);
        if ($term !== null) {
            $heading = 'Articles: ' . (string) $term->name;
        } else {
            $heading = 'Articles: ' . $topicSlug;
        }
    }
}

echo '<h1 class="ap-archive-title ap-article-archive-title">'
    . (function_exists('ap_esc_html') ? ap_esc_html($heading) : htmlspecialchars($heading, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'))
    . '</h1>';

if (function_exists('ap_have_posts') && ap_have_posts()) {
    while (ap_have_posts()) {
        ap_the_post();
        $permalink = function_exists('agora_the_permalink') ? agora_the_permalink() : '';
        if ($permalink === '' && function_exists('ap_get_permalink')) {
            $permalink = (string) ap_get_permalink();
        }
        $excerpt = function_exists('ap_get_the_excerpt') ? ap_get_the_excerpt() : '';
        $postId = function_exists('ap_get_the_ID') ? ap_get_the_ID() : 0;
        ?>
        <article class="ap-entry ap-article-teaser">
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
            if (class_exists('AP_Article_Topics', false) && $postId > 0 && $db !== null) {
                $topics = AP_Article_Topics::get($postId, $db);
                if ($topics !== []) {
                    echo '<p class="ap-article-teaser__topics">';
                    $bits = [];
                    foreach ($topics as $term) {
                        $bits[] = function_exists('ap_esc_html')
                            ? ap_esc_html((string) $term->name)
                            : htmlspecialchars((string) $term->name, ENT_QUOTES, 'UTF-8');
                    }
                    echo implode(', ', $bits);
                    echo '</p>';
                }
            }
            ?>
            <?php if ($excerpt !== '') : ?>
                <div class="ap-entry__excerpt"><?php echo function_exists('ap_esc_html') ? ap_esc_html($excerpt) : htmlspecialchars($excerpt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></div>
            <?php endif; ?>
        </article>
        <?php
    }
    if (function_exists('agora_the_posts_pagination')) {
        agora_the_posts_pagination();
    }
} else {
    echo '<div class="ap-empty" role="status"><p>No articles in this list.</p></div>';
}

AP_Theme::getFooter();
