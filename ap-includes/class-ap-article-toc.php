<?php

declare(strict_types=1);

/**
 * Article Table of Contents and section anchors.
 *
 * @package AgoraPress
 */

final class AP_Article_Toc
{
    public const MIN_LEVEL = 2;
    public const MAX_LEVEL = 4;

    /**
     * Slugify text for anchor IDs.
     */
    public static function slugify(string $text): string
    {
        $slug = strip_tags($text);
        $slug = html_entity_decode($slug, ENT_QUOTES, 'UTF-8');
        $slug = strtolower($slug);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        $slug = trim($slug, '-');

        return $slug !== '' ? $slug : 'section';
    }

    /**
     * Extract headings from HTML.
     *
     * @return list<array{level: int, text: string, id: string}>
     */
    public static function headings(string $html): array
    {
        $headings = [];
        $usedIds = [];

        preg_match_all('/<(h[234])\b([^>]*)>(.*?)<\/\1>/is', $html, $matches, PREG_SET_ORDER);

        foreach ($matches as $m) {
            $level = (int) $m[1][1];
            $attrs = $m[2];
            $inner = $m[3];
            $text = html_entity_decode(strip_tags($inner), ENT_QUOTES, 'UTF-8');

            $id = null;
            if (preg_match('/\bid\s*=\s*["\']([^"\']*)["\']/i', $attrs, $idMatch)) {
                $id = $idMatch[1];
            } else {
                $id = self::slugify($text);
            }

            $baseId = $id;
            $counter = 2;
            while (isset($usedIds[$id])) {
                $id = $baseId . '-' . $counter;
                $counter++;
            }
            $usedIds[$id] = true;

            $headings[] = [
                'level' => $level,
                'text' => $text,
                'id' => $id,
            ];
        }

        return $headings;
    }

    /**
     * Add anchor IDs to headings that lack them.
     */
    public static function addAnchors(string $html): string
    {
        $headings = self::headings($html);
        if (empty($headings)) {
            return $html;
        }

        $i = 0;
        return preg_replace_callback(
            '/<(h[234])\b([^>]*)>/is',
            static function ($m) use (&$i, $headings) {
                if ($i < count($headings)) {
                    $h = $headings[$i];
                    $i++;
                    if (!preg_match('/\bid\s*=\s*["\']/i', $m[2])) {
                        return '<' . $m[1] . ' id="' . $h['id'] . '"' . $m[2] . '>';
                    }
                }
                return $m[0];
            },
            $html
        );
    }

    /**
     * Generate Table of Contents HTML.
     */
    public static function tocHtml(string $html): string
    {
        $headings = self::headings(self::addAnchors($html));
        if (empty($headings)) {
            return '';
        }

        $items = '';
        foreach ($headings as $h) {
            $id = htmlspecialchars($h['id'], ENT_QUOTES, 'UTF-8');
            $text = htmlspecialchars($h['text'], ENT_QUOTES, 'UTF-8');
            $level = $h['level'];
            $items .= '<li class="ap-article-toc__item ap-article-toc__item--h' . $level . '"><a href="#' . $id . '">' . $text . '</a></li>';
        }

        return '<nav class="ap-article-toc" aria-label="Table of contents"><h2 class="ap-article-toc__title">Contents</h2><ol class="ap-article-toc__list">' . $items . '</ol></nav>';
    }

    /**
     * Process HTML content, adding anchors and generating TOC.
     *
     * @return array{content: string, toc: string, headings: list<array{level: int, text: string, id: string}>}
     */
    public static function process(string $html): array
    {
        $content = self::addAnchors($html);
        return [
            'content' => $content,
            'toc' => self::tocHtml($content),
            'headings' => self::headings($content),
        ];
    }
}
