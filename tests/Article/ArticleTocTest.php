<?php

/**
 * Tests for AP_Article_Toc heading anchors and contents list.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Article;

use AP_Article_Toc;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Article_Toc::class)]
final class ArticleTocTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/class-ap-article-toc.php';
    }

    public function testSlugifyAndUniqueHeadings(): void
    {
        $this->assertSame('hello-world', AP_Article_Toc::slugify('Hello World'));
        $this->assertSame('hello-world', AP_Article_Toc::slugify('  Hello---World!! '));
        $this->assertSame('section', AP_Article_Toc::slugify('???'));
        $this->assertSame('already-there', AP_Article_Toc::slugify('<em>Already There</em>'));

        $html = '<h1>Title</h1><h2>Intro</h2><h3>Details</h3><h2 id="preset">Preset</h2><h2>Intro</h2><h4>Tiny</h4>';
        $headings = AP_Article_Toc::headings($html);
        $this->assertSame([
            ['level' => 2, 'text' => 'Intro', 'id' => 'intro'],
            ['level' => 3, 'text' => 'Details', 'id' => 'details'],
            ['level' => 2, 'text' => 'Preset', 'id' => 'preset'],
            ['level' => 2, 'text' => 'Intro', 'id' => 'intro-2'],
            ['level' => 4, 'text' => 'Tiny', 'id' => 'tiny'],
        ], $headings);
    }

    public function testAddAnchorsAndProcess(): void
    {
        $html = '<h2>Intro</h2><p>Hi</p><h2 id="keep">Kept</h2>';
        $out = AP_Article_Toc::addAnchors($html);
        $this->assertStringContainsString('<h2 id="intro">Intro</h2>', $out);
        $this->assertStringContainsString('<h2 id="keep">Kept</h2>', $out);
        $this->assertSame('<p>No headings</p>', AP_Article_Toc::addAnchors('<p>No headings</p>'));

        $html3 = '<h2>Intro</h2><p>Hi</p><h2 id="keep">Kept</h2><h3>More</h3>';
        $out3 = AP_Article_Toc::addAnchors($html3);
        $processed = AP_Article_Toc::process($html3);
        $this->assertSame($out3, $processed['content']);
        $this->assertNotSame('', $processed['toc']);
        $this->assertStringContainsString('class="ap-article-toc"', $processed['toc']);
        $this->assertStringContainsString('aria-label="Table of contents"', $processed['toc']);
        $this->assertStringContainsString('href="#intro"', $processed['toc']);
        $this->assertStringContainsString('href="#keep"', $processed['toc']);
        $this->assertStringContainsString('ap-article-toc__item--h2', $processed['toc']);
        $this->assertCount(3, $processed['headings']);
        $this->assertSame('', AP_Article_Toc::tocHtml('<p>None</p>'));
    }

    public function testTocEscapesHtml(): void
    {
        $html = '<h2>A &amp; B <em>x</em></h2>';
        $toc = AP_Article_Toc::tocHtml($html);
        $this->assertStringContainsString('A &amp; B x', $toc);
        $this->assertStringNotContainsString('<em>', $toc);
    }
}
