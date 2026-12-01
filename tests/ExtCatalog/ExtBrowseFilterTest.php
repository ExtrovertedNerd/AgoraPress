<?php

/**
 * Server-side search and tag filter for Add Plugins and Add Themes rows.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Ext_Browse;
use PHPUnit\Framework\TestCase;

final class ExtBrowseFilterTest extends TestCase
{
    protected function setUp(): void
    {
        $path = dirname(__DIR__, 2) . '/ap-includes/class-ap-ext-browse.php';
        $this->assertFileExists($path, 'ap-includes/class-ap-ext-browse.php must exist');
        require_once $path;
    }

    /**
     * @param list<string> $tags
     * @return array<string, mixed>
     */
    private function entry(string $slug, string $name, string $description, array $tags): array
    {
        return [
            'slug' => $slug,
            'name' => $name,
            'version' => '1.0.0',
            'description' => $description,
            'requires' => '0.4.0-beta',
            'license' => 'GPL-2.0-or-later',
            'type' => 'plugin',
            'tags' => $tags,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return AP_Ext_Browse::rows([
            $this->entry('ap-buttons', 'Buttons', 'Icon buttons for posts', ['blocks', 'design']),
            $this->entry('ap-gallery', 'Gallery', "Photo sets and Caf\xC3\xA9 menus", ['media']),
            $this->entry('ap-recipe', 'Recipe Card', 'Cook with buttons', []),
        ], [], '0.4.0-beta');
    }

    public function testFilterMatchesNameSlugDescriptionAndTags(): void
    {
        $rows = $this->rows();
        $by = array_column($rows, null, 'slug');
        $this->assertSame(['blocks', 'design'], $by['ap-buttons']['tags']);
        $this->assertSame(['media'], $by['ap-gallery']['tags']);
        $this->assertSame([], $by['ap-recipe']['tags']);

        $slugs = static fn (array $found): array => array_column($found, 'slug');

        $this->assertSame(['ap-gallery'], $slugs(AP_Ext_Browse::filter($rows, 'GALLERY', '')));
        $this->assertSame(['ap-buttons'], $slugs(AP_Ext_Browse::filter($rows, 'AP-BUT', '')));
        $this->assertSame(['ap-gallery'], $slugs(AP_Ext_Browse::filter($rows, 'PHOTO', '')));
        $this->assertSame(['ap-gallery'], $slugs(AP_Ext_Browse::filter($rows, "caf\xC3\xA9", '')));
        $this->assertSame(['ap-buttons', 'ap-recipe'], $slugs(AP_Ext_Browse::filter($rows, 'button', '')));
        $this->assertSame(['ap-buttons'], $slugs(AP_Ext_Browse::filter($rows, 'DESIGN', '')));
        $this->assertSame(['ap-buttons'], $slugs(AP_Ext_Browse::filter($rows, 'desi', '')));
        $this->assertSame(['ap-gallery'], $slugs(AP_Ext_Browse::filter($rows, 'media', '')));
        $this->assertSame(['ap-buttons'], $slugs(AP_Ext_Browse::filter($rows, '', 'design')));
        $this->assertSame(['ap-buttons'], $slugs(AP_Ext_Browse::filter($rows, 'button', 'blocks')));
        $this->assertSame([], $slugs(AP_Ext_Browse::filter($rows, 'gallery', 'blocks')));
        $this->assertSame([], $slugs(AP_Ext_Browse::filter($rows, 'GPL-2.0-or-later', '')));
        $this->assertSame([], $slugs(AP_Ext_Browse::filter($rows, 'zzzz-not-a-field', '')));
    }

    public function testFilterTagMissYieldsNoRows(): void
    {
        $rows = $this->rows();
        $this->assertSame([], AP_Ext_Browse::filter($rows, '', 'block'));
        $this->assertSame([], AP_Ext_Browse::filter($rows, '', 'forums'));
        $this->assertSame(['ap-buttons'], array_column(AP_Ext_Browse::filter($rows, '', 'blocks'), 'slug'));
    }

    public function testFilterInvalidTagYieldsNoRows(): void
    {
        $rows = $this->rows();
        $this->assertSame([], AP_Ext_Browse::filter($rows, '', 'Bad_Tag'));
        $this->assertSame([], AP_Ext_Browse::filter($rows, '', 'Blocks'));
        $this->assertSame([], AP_Ext_Browse::filter($rows, 'gallery', 'not a slug'));
        $this->assertSame([], AP_Ext_Browse::filter($rows, '', str_repeat('a', 33)));
        $this->assertSame([], AP_Ext_Browse::filter($rows, '', '-blocks'));
    }

    public function testFilterEmptySearchAndTagKeepEveryRow(): void
    {
        $rows = $this->rows();
        $this->assertSame($rows, AP_Ext_Browse::filter($rows, '', ''));
        $this->assertSame($rows, AP_Ext_Browse::filter($rows, " \t ", ''));
    }

    public function testFilterTrimsAndClipsSearchToOneHundredCharacters(): void
    {
        $needle = str_repeat('a', 100);
        $utf = str_repeat("\xE2\x82\xAC", 100);
        $rows = AP_Ext_Browse::rows([
            $this->entry('ap-long', $needle, '', []),
            $this->entry('ap-utf', $utf, '', []),
            $this->entry('ap-other', 'Other', 'plain', []),
        ], [], '0.4.0-beta');

        $this->assertSame(
            ['ap-long'],
            array_column(AP_Ext_Browse::filter($rows, '  ' . $needle . 'TAIL', ''), 'slug')
        );
        $this->assertSame(
            ['ap-utf'],
            array_column(AP_Ext_Browse::filter($rows, $utf . 'ZZ', ''), 'slug')
        );
        $this->assertSame(['ap-other'], array_column(AP_Ext_Browse::filter($rows, '  other  ', ''), 'slug'));
    }

    public function testAvailableTagsAreUniqueInCaseSensitiveSlugOrder(): void
    {
        $this->assertSame(['blocks', 'design', 'media'], AP_Ext_Browse::availableTags($this->rows()));
        $this->assertSame(['10', '2', 'a'], AP_Ext_Browse::availableTags([
            ['tags' => ['a', '2', 'B', '10', 'a', '', 'NOPE']],
            ['tags' => 'blocks'],
            ['name' => 'none'],
        ]));
        $this->assertSame([], AP_Ext_Browse::availableTags([]));
        $this->assertSame([], AP_Ext_Browse::availableTags([['tags' => []]]));
    }
}
