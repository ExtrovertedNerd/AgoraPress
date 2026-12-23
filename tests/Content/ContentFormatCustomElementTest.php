<?php

/**
 * Regression: hyphenated custom element names are recognized by the sanitizer.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Content;

use AP_Content_Format;
use PHPUnit\Framework\TestCase;

final class ContentFormatCustomElementTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/ap-includes/class-ap-content-format.php';
    }

    public function testAllowedHyphenatedElementIsKeptWithAllowedAttributes(): void
    {
        $allowed = AP_Content_Format::allowedTags();
        $allowed['my-widget'] = ['class' => true];

        $out = AP_Content_Format::kses('<my-widget class="c" onclick="alert(1)">hi</my-widget>', $allowed);
        $this->assertSame('<my-widget class="c">hi</my-widget>', $out);
        $this->assertSame('</my-widget>', AP_Content_Format::kses('</my-widget>', $allowed));
    }

    public function testUnlistedHyphenatedElementIsStillRemovedButContentKept(): void
    {
        $this->assertSame('hi', AP_Content_Format::kses('<unknown-thing>hi</unknown-thing>'));
    }

    public function testPlainTagsAndScriptRemovalUnchanged(): void
    {
        $this->assertSame('<b>ok</b>', AP_Content_Format::kses('<b>ok</b>'));
        $this->assertSame('', AP_Content_Format::kses('<script>x</script>'));
        $this->assertSame('<a>x</a>', AP_Content_Format::kses('<a href="javascript:alert(1)">x</a>'));
    }
}
