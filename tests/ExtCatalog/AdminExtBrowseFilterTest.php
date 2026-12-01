<?php

/**
 * Add Plugins and Add Themes toolbar: search, tag filter, empty state, last checked.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Admin_Ext_Browse;
use AP_Ext_Browse;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class AdminExtBrowseFilterTest extends TestCase
{
    use ExtFixtures;

    protected function setUp(): void
    {
        $this->bootAdmin();
        require_once $this->root . '/ap-includes/class-ap-ext-browse.php';
        require_once $this->root . '/ap-admin/includes/class-ap-admin-ext-browse.php';
    }

    protected function tearDown(): void
    {
        $this->shutdownAdmin();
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
            $this->entry('ap-gallery', 'Gallery', 'Photo sets', ['media']),
            $this->entry('ap-recipe', 'Recipe Card', 'Cook with buttons', []),
        ], [], '0.4.0-beta');
    }

    /**
     * @param list<string> $tags
     * @return array<string, mixed>
     */
    private function view(string $search, string $tag, array $tags, int $fetchedAt): array
    {
        return [
            'search' => $search,
            'tag' => $tag,
            'tags' => $tags,
            'fetched_at' => $fetchedAt,
        ];
    }

    public function testToolbarFiltersRowsAndShowsEmptyState(): void
    {
        $adminId = $this->createUser('filteradmin', 'administrator');
        $rows = $this->rows();
        $tags = AP_Ext_Browse::availableTags($rows);
        $this->assertSame(['blocks', 'design', 'media'], $tags);
        $at = 1700000000;
        $stamp = gmdate('Y-m-d H:i', $at);

        $matched = AP_Ext_Browse::filter($rows, 'button', 'blocks');
        $html = AP_Admin_Ext_Browse::render(
            'plugin',
            $matched,
            $adminId,
            $this->db,
            $this->view('button', 'blocks', $tags, $at)
        );

        $this->assertStringContainsString('method="get"', $html);
        $this->assertStringContainsString('class="ap-ext-filter"', $html);
        $this->assertStringContainsString('name="s"', $html);
        $this->assertStringContainsString('value="button"', $html);
        $this->assertStringContainsString('placeholder="Search plugins"', $html);
        $this->assertStringContainsString('>Filter</button>', $html);
        $this->assertStringContainsString('<select name="tag">', $html);
        $this->assertStringContainsString('<option value="">All tags</option>', $html);
        $this->assertStringContainsString('<option value="blocks" selected>blocks</option>', $html);
        $all = strpos($html, '>All tags</option>');
        $blocks = strpos($html, '>blocks</option>');
        $design = strpos($html, '>design</option>');
        $media = strpos($html, '>media</option>');
        $this->assertNotFalse($all);
        $this->assertNotFalse($blocks);
        $this->assertNotFalse($design);
        $this->assertNotFalse($media);
        $this->assertTrue($all < $blocks && $blocks < $design && $design < $media);
        $this->assertSame(1, substr_count($html, 'class="ap-ext-card"'));
        $this->assertStringContainsString('id="ap-ext-ap-buttons"', $html);
        $this->assertStringContainsString('data-slug="ap-buttons"', $html);
        $this->assertStringNotContainsString('id="ap-ext-ap-gallery"', $html);
        $this->assertStringNotContainsString('id="ap-ext-ap-recipe"', $html);
        $this->assertStringContainsString('name="ap_ext_action" value="install"', $html);
        $this->assertStringContainsString('method="post"', $html);
        $this->assertStringContainsString('Last checked: ' . $stamp . ' UTC', $html);
        $this->assertStringNotContainsString('are available yet', $html);
        $this->assertStringNotContainsString('match that search', $html);

        $miss = AP_Admin_Ext_Browse::render(
            'plugin',
            [],
            $adminId,
            $this->db,
            $this->view('zzzz', '', $tags, 0)
        );
        $this->assertStringContainsString('No plugins match that search.', $miss);
        $this->assertStringContainsString('class="ap-ext-filter"', $miss);
        $this->assertStringContainsString('value="zzzz"', $miss);
        $this->assertStringContainsString('placeholder="Search plugins"', $miss);
        $this->assertStringContainsString('<option value="" selected>All tags</option>', $miss);
        $this->assertStringNotContainsString('are available yet', $miss);
        $this->assertStringNotContainsString('class="ap-ext-card"', $miss);
        $this->assertStringContainsString('The catalog has not been fetched yet.', $miss);
        $this->assertClearLink($miss, 'plugin-install.php');

        $badTag = AP_Admin_Ext_Browse::queryTag('Not A Tag');
        $badRows = AP_Ext_Browse::filter($rows, '', $badTag);
        $this->assertSame([], $badRows);
        $badHtml = AP_Admin_Ext_Browse::render(
            'plugin',
            $badRows,
            $adminId,
            $this->db,
            $this->view('', $badTag, $tags, $at)
        );
        $this->assertStringContainsString('No plugins match that search.', $badHtml);
        $this->assertStringContainsString('class="ap-ext-filter"', $badHtml);
        $this->assertClearLink($badHtml, 'plugin-install.php');

        $themeMiss = AP_Admin_Ext_Browse::render(
            'theme',
            [],
            $adminId,
            $this->db,
            $this->view('', 'no-such-tag', ['media'], $at)
        );
        $this->assertStringContainsString('No themes match that search.', $themeMiss);
        $this->assertStringContainsString('placeholder="Search themes"', $themeMiss);
        $this->assertStringContainsString('class="ap-ext-filter"', $themeMiss);
        $this->assertStringNotContainsString('are available yet', $themeMiss);
        $this->assertStringContainsString('Last checked: ' . $stamp . ' UTC', $themeMiss);
        $this->assertClearLink($themeMiss, 'theme-install.php');

        $empty = AP_Admin_Ext_Browse::render(
            'plugin',
            [],
            $adminId,
            $this->db,
            $this->view('', '', [], $at)
        );
        $this->assertStringContainsString('No plugins are available yet.', $empty);
        $this->assertStringNotContainsString('match that search', $empty);
        $this->assertStringNotContainsString('ap-ext-filter', $empty);
        $this->assertStringNotContainsString('<form', $empty);
        $this->assertStringContainsString('Last checked: ' . $stamp . ' UTC', $empty);

        $themesEmpty = AP_Admin_Ext_Browse::render('theme', [], $adminId, $this->db);
        $this->assertStringContainsString('No themes are available yet.', $themesEmpty);
        $this->assertStringNotContainsString('<form', $themesEmpty);
        $this->assertStringNotContainsString('Last checked:', $themesEmpty);

        $plain = AP_Ext_Browse::rows([
            $this->entry('ap-plain', 'Plain', 'Hello', []),
        ], [], '0.4.0-beta');
        $noTags = AP_Admin_Ext_Browse::render(
            'plugin',
            $plain,
            $adminId,
            $this->db,
            $this->view('Hello', '', [], $at)
        );
        $this->assertStringNotContainsString('<select', $noTags);
        $this->assertStringContainsString('name="s"', $noTags);
        $this->assertStringContainsString('value="Hello"', $noTags);
        $this->assertStringContainsString('id="ap-ext-ap-plain"', $noTags);
        $this->assertStringContainsString('>Filter</button>', $noTags);

        $load = [
            'ok' => true,
            'error' => 'network',
            'stale' => true,
            'too_old' => false,
            'from_cache' => true,
            'fetched_at' => $at,
            'generated_at' => '',
            'plugins' => [],
            'themes' => [],
            'skipped' => 0,
        ];
        $page = AP_Admin_Ext_Browse::statusNotice($load) . $noTags;
        $this->assertStringContainsString('Showing the last saved catalog.', $page);
        $this->assertStringContainsString('could not be reached just now.', $page);
        $this->assertStringContainsString('Last checked: ' . $stamp . ' UTC', $page);

        $nasty = AP_Admin_Ext_Browse::render(
            'plugin',
            $plain,
            $adminId,
            $this->db,
            $this->view('a"b<c', '', [], 0)
        );
        $this->assertStringContainsString('value="a&quot;b&lt;c"', $nasty);
        $this->assertStringNotContainsString('<script>', $nasty);

        $editorId = $this->createUser('filtereditor', 'editor');
        $hidden = AP_Admin_Ext_Browse::render(
            'plugin',
            $rows,
            $editorId,
            $this->db,
            $this->view('button', 'blocks', $tags, $at)
        );
        $this->assertSame('', $hidden);
    }

    public function testQuerySearchAndTagAreSanitized(): void
    {
        $this->assertSame('buttons', AP_Admin_Ext_Browse::querySearch('  buttons  '));
        $this->assertSame('', AP_Admin_Ext_Browse::querySearch('   '));
        $this->assertSame('', AP_Admin_Ext_Browse::querySearch(null));
        $this->assertSame('', AP_Admin_Ext_Browse::querySearch(['s']));
        $this->assertSame('', AP_Admin_Ext_Browse::querySearch("<script>alert(1)</script>"));
        $this->assertSame(str_repeat('a', 100), AP_Admin_Ext_Browse::querySearch(str_repeat('a', 150)));
        $accent = "\xC3\xA9";
        $clipped = AP_Admin_Ext_Browse::querySearch(str_repeat($accent, 120));
        $this->assertSame(100, mb_strlen($clipped, 'UTF-8'));
        $this->assertSame('blocks', AP_Admin_Ext_Browse::queryTag('  blocks  '));
        $this->assertSame('', AP_Admin_Ext_Browse::queryTag(null));
        $this->assertSame('', AP_Admin_Ext_Browse::queryTag(['tag']));
        $this->assertSame(str_repeat('b', 100), AP_Admin_Ext_Browse::queryTag(str_repeat('b', 140)));
    }

    public function testScreensSanitizeAndFilterBeforeRender(): void
    {
        $files = [
            'plugin-install.php' => 'plugin',
            'theme-install.php' => 'theme',
        ];
        foreach ($files as $file => $type) {
            $src = (string) file_get_contents($this->root . '/ap-admin/' . $file);
            $rowsAt = strpos($src, 'AP_Ext_Browse::rows(');
            $tagsAt = strpos($src, 'AP_Ext_Browse::availableTags(');
            $filterAt = strpos($src, 'AP_Ext_Browse::filter(');
            $renderAt = strpos($src, "AP_Admin_Ext_Browse::render('{$type}'");
            $this->assertNotFalse($rowsAt, $file);
            $this->assertNotFalse($tagsAt, $file);
            $this->assertNotFalse($filterAt, $file);
            $this->assertNotFalse($renderAt, $file);
            $this->assertTrue($rowsAt < $tagsAt && $tagsAt < $filterAt && $filterAt < $renderAt, $file);
            $this->assertStringContainsString("\$_GET['s']", $src, $file);
            $this->assertStringContainsString("\$_GET['tag']", $src, $file);
            $this->assertStringContainsString('querySearch(', $src, $file);
            $this->assertStringContainsString('queryTag(', $src, $file);
            $this->assertStringContainsString('AP_Admin_Ext_Browse::statusNotice(', $src, $file);
            $this->assertStringNotContainsString('$_REQUEST', $src, $file);
        }
    }

    private function assertClearLink(string $html, string $screen): void
    {
        $pattern = '/<a href="([^"]+)">Clear<\\/a>/';
        $this->assertSame(1, preg_match($pattern, $html, $match), $screen);
        $href = html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString($screen, $href);
        $query = [];
        $qs = parse_url($href, PHP_URL_QUERY);
        if (is_string($qs)) {
            parse_str($qs, $query);
        }
        $this->assertArrayNotHasKey('s', $query);
        $this->assertArrayNotHasKey('tag', $query);
    }
}
