<?php

/**
 * Single article reading layout: TOC, last-updated, series, revision notes.
 *
 * @package Agora
 */

declare(strict_types=1);

AP_Theme::getHeader();

if (function_exists('ap_have_posts') && ap_have_posts()) {
    while (ap_have_posts()) {
        ap_the_post();
        $postId = function_exists('ap_get_the_ID') ? ap_get_the_ID() : 0;
        $post = ($postId > 0 && class_exists('AP_Post', false) && function_exists('ap_db'))
            ? AP_Post::get($postId, ap_db())
            : ($GLOBALS['ap_post'] ?? null);

        $content = function_exists('ap_get_the_content') ? (string) ap_get_the_content() : '';
        if ($content === '' && $post instanceof AP_Post) {
            $content = (string) $post->post_content;
            if (class_exists('AP_Content_Format', false)) {
                $content = AP_Content_Format::format($content);
            }
        }
        $processed = class_exists('AP_Article_Toc', false)
            ? AP_Article_Toc::process($content)
            : ['content' => $content, 'toc' => ''];
        ?>
        <article class="ap-entry ap-entry--single ap-article" <?php echo $postId > 0 ? 'id="post-' . (int) $postId . '"' : ''; ?>>
            <h1 class="ap-entry__title"><?php agora_the_title(); ?></h1>
            <?php
            if ($post instanceof AP_Post && class_exists('AP_Article_History', false)) {
                $updated = AP_Article_History::lastUpdated($post);
                if ($updated !== '') {
                    echo '<p class="ap-article-updated">Last updated '
                        . (function_exists('ap_esc_html') ? ap_esc_html($updated) : htmlspecialchars($updated, ENT_QUOTES, 'UTF-8'))
                        . '</p>';
                }
            }
            if (class_exists('AP_Article_Topics', false) && $postId > 0 && function_exists('ap_db')) {
                $topics = AP_Article_Topics::get($postId, ap_db());
                if ($topics !== []) {
                    echo '<ul class="ap-article-topics">';
                    foreach ($topics as $term) {
                        $name = (string) ($term->name ?? '');
                        $slug = (string) ($term->slug ?? '');
                        $url = class_exists('AP_Article', false) ? AP_Article::topicUrl($slug, ap_db()) : '';
                        echo '<li>';
                        if ($url !== '') {
                            echo '<a href="' . (function_exists('ap_esc_url') ? ap_esc_url($url) : htmlspecialchars($url, ENT_QUOTES, 'UTF-8')) . '">';
                        }
                        echo function_exists('ap_esc_html') ? ap_esc_html($name) : htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
                        if ($url !== '') {
                            echo '</a>';
                        }
                        echo '</li>';
                    }
                    echo '</ul>';
                }
            }
            if (!empty($processed['toc'])) {
                echo $processed['toc'];
            }
            ?>
            <div class="ap-entry__content ap-article__content">
                <?php echo $processed['content']; ?>
            </div>
            <?php
            if (class_exists('AP_Article_Series', false) && $postId > 0 && function_exists('ap_db')) {
                echo AP_Article_Series::navHtml($postId, ap_db());
            }
            if ($post instanceof AP_Post && class_exists('AP_Article_History', false) && function_exists('ap_db')) {
                echo AP_Article_History::historyHtml($post, ap_db());
            }
            ?>
        </article>
        <?php
    }
} else {
    echo '<div class="ap-not-found" role="status"><p>Article not found.</p></div>';
}

AP_Theme::getFooter();
