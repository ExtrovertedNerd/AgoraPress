<?php

/**
 * Article revision history and notes.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

final class AP_Article_History
{
    public const META_NOTE = '_ap_article_revision_note';

    public static function lastUpdated(AP_Post $post): string
    {
        $modified = trim((string) $post->post_modified);
        if ('' !== $modified) {
            return $modified;
        }
        return trim((string) $post->post_date);
    }

    public static function setNote(int $revisionId, string $note, ?AP_DB $db = null): bool
    {
        if ($revisionId < 1) {
            return false;
        }

        $note = trim($note);
        if ('' === $note) {
            return AP_Post::deleteMeta($revisionId, self::META_NOTE, $db) !== false;
        }

        return AP_Post::updateMeta($revisionId, self::META_NOTE, $note, $db);
    }

    public static function getNote(int $revisionId, ?AP_DB $db = null): string
    {
        $val = AP_Post::getMeta($revisionId, self::META_NOTE, true, $db);
        return is_string($val) ? $val : '';
    }

    /**
     * @return list<array{id: int, date: string, note: string}>
     */
    public static function notes(int $postId, ?AP_DB $db = null): array
    {
        if ($postId < 1) {
            return [];
        }

        if (!method_exists(AP_Post::class, 'getRevisions')) {
            return [];
        }

        $revisions = AP_Post::getRevisions($postId, [], $db);
        if (!is_array($revisions)) {
            return [];
        }

        $result = [];
        foreach ($revisions as $rev) {
            $date = trim((string) ($rev->post_modified ?? ''));
            if ('' === $date) {
                $date = trim((string) ($rev->post_date ?? ''));
            }
            $result[] = [
                'id' => (int) $rev->ID,
                'date' => $date,
                'note' => self::getNote((int) $rev->ID, $db),
            ];
        }

        return $result;
    }

    public static function historyHtml(AP_Post $post, ?AP_DB $db = null): string
    {
        $updated = self::lastUpdated($post);
        $items = self::notes((int) $post->ID, $db);

        $html = '<section class="ap-article-history">';
        $html .= '<h2 class="ap-article-history__title">Revision notes</h2>';
        $html .= '<p class="ap-article-updated">Last updated ' . htmlspecialchars($updated, ENT_QUOTES, 'UTF-8') . '</p>';

        if (empty($items)) {
            $html .= '</section>';
            return $html;
        }

        $html .= '<ol class="ap-article-history__list">';
        foreach ($items as $item) {
            $html .= '<li class="ap-article-history__item">';
            $html .= '<time>' . htmlspecialchars($item['date'], ENT_QUOTES, 'UTF-8') . '</time>';
            if ('' !== $item['note']) {
                $html .= ' <span class="ap-article-history__note">' . htmlspecialchars($item['note'], ENT_QUOTES, 'UTF-8') . '</span>';
            }
            $html .= '</li>';
        }
        $html .= '</ol></section>';

        return $html;
    }
}
