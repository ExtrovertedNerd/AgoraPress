<?php

/**
 * Signed catalog parsing and per-entry validation.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Ext_Catalog;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class ExtCatalogParseTest extends TestCase
{
    private string $fx;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $this->fx = $root . '/tests/ExtCatalog/fixtures';
        require_once $root . '/ap-includes/version.php';
        require_once $root . '/ap-includes/class-ap-minisign.php';
        require_once $root . '/ap-includes/class-ap-ext-http.php';
        $path = $root . '/ap-includes/class-ap-ext-catalog.php';
        $this->assertFileExists($path, 'ap-includes/class-ap-ext-catalog.php must exist');
        require_once $path;
    }

    private function text(string $name): string
    {
        return (string) file_get_contents($this->fx . '/' . $name);
    }

    private function testPub(): string
    {
        return trim((string) file($this->fx . '/test.pub')[1]);
    }

    public function testRealCatalogParses(): void
    {
        $r = AP_Ext_Catalog::parse($this->text('catalog.json'), $this->text('catalog.json.minisig'));
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame('', $r['error']);
        $this->assertSame('2026-11-28T23:19:27Z', $r['generated_at']);
        $this->assertSame(0, $r['skipped']);
        $this->assertSame([], $r['themes']);
        $this->assertSame(
            ['ap-buttons', 'ap-callouts', 'ap-gallery', 'ap-llms-txt', 'ap-recipe-card', 'ap-security-txt'],
            array_column($r['plugins'], 'slug')
        );
        $buttons = $r['plugins'][0];
        $this->assertSame('Buttons', $buttons['name']);
        $this->assertSame('0.1.0', $buttons['version']);
        $this->assertSame('plugin', $buttons['type']);
        $this->assertSame('0.4.0-beta', $buttons['requires']);
        $this->assertSame(18099, $buttons['size']);
        $this->assertSame([], $buttons['tags']);
        foreach (
            ['slug', 'name', 'version', 'description', 'requires', 'license', 'type', 'download_url',
            'signature_url', 'sha256', 'size', 'signature', 'signature_trusted_comment', 'tags'] as $key
        ) {
            $this->assertArrayHasKey($key, $buttons);
        }
    }

    public function testOptionalTagsDropInvalidValuesAndFoldCategory(): void
    {
        $parsed = AP_Ext_Catalog::parse($this->text('catalog.json'), $this->text('catalog.json.minisig'));
        $this->assertTrue($parsed['ok'], $parsed['error']);
        $base = $parsed['plugins'][0];
        unset($base['tags']);

        $this->assertSame([], $this->normalized($base)['tags']);

        $stringTags = $base;
        $stringTags['tags'] = 'blocks';
        $stringTags['category'] = 'widgets';
        $this->assertSame(['widgets'], $this->normalized($stringTags)['tags']);
        $this->assertTrue(AP_Ext_Catalog::validEntry($stringTags, 'plugin'));

        $messy = $base;
        $messy['tags'] = ['Blocks', 'blocks', 'blocks', 'not a tag', 4, '-bad', str_repeat('b', 33), 'design'];
        $messy['category'] = 'widgets';
        $messy['source_commit'] = 'abc';
        $out = $this->normalized($messy);
        $this->assertSame(['blocks', 'design', 'widgets'], $out['tags']);
        $this->assertSame('Buttons', $out['name']);
        $this->assertSame(18099, $out['size']);
        $this->assertArrayNotHasKey('category', $out);
        $this->assertArrayNotHasKey('source_commit', $out);
        $this->assertTrue(AP_Ext_Catalog::validEntry($messy, 'plugin'));

        $dup = $base;
        $dup['tags'] = ['media', 'blocks'];
        $dup['category'] = 'media';
        $this->assertSame(['media', 'blocks'], $this->normalized($dup)['tags']);

        $badCategory = $base;
        $badCategory['tags'] = [];
        $badCategory['category'] = 'Not A Slug';
        $this->assertSame([], $this->normalized($badCategory)['tags']);
        $this->assertTrue(AP_Ext_Catalog::validEntry($badCategory, 'plugin'));

        $edge = $base;
        $edge['tags'] = [str_repeat('a', 32), str_repeat('c', 33)];
        $this->assertSame([str_repeat('a', 32)], $this->normalized($edge)['tags']);

        $full = $base;
        $fullTags = [];
        for ($i = 0; $i < 20; $i++) {
            $fullTags[] = sprintf('t%02d', $i);
        }
        $full['tags'] = $fullTags;
        $full['category'] = 'extra';
        $capped = $this->normalized($full)['tags'];
        $this->assertCount(16, $capped);
        $this->assertSame('t00', $capped[0]);
        $this->assertSame('t15', $capped[15]);
        $this->assertNotContains('extra', $capped);
        $this->assertTrue(AP_Ext_Catalog::validEntry($full, 'plugin'));

        $room = $base;
        $roomTags = [];
        for ($i = 0; $i < 15; $i++) {
            $roomTags[] = sprintf('u%02d', $i);
        }
        $room['tags'] = $roomTags;
        $room['category'] = 'extra';
        $withRoom = $this->normalized($room)['tags'];
        $this->assertCount(16, $withRoom);
        $this->assertSame('extra', $withRoom[15]);
    }

    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function normalized(array $entry): array
    {
        $method = new ReflectionMethod(AP_Ext_Catalog::class, 'normalize');
        $out = $method->invoke(null, $entry);
        $this->assertIsArray($out);

        return $out;
    }

    public function testTamperedCatalogIsRefused(): void
    {
        $r = AP_Ext_Catalog::parse($this->text('catalog-tampered.json'), $this->text('catalog.json.minisig'));
        $this->assertFalse($r['ok']);
        $this->assertSame('bad_signature', $r['error']);
        $this->assertSame([], $r['plugins']);
        $this->assertSame([], $r['themes']);
    }

    public function testZipSignatureCannotStandInForACatalogSignature(): void
    {
        $r = AP_Ext_Catalog::parse(
            $this->text('catalog-test-scope.json'),
            $this->text('catalog-test-scope.json.minisig'),
            $this->testPub()
        );
        $this->assertFalse($r['ok']);
        $this->assertSame('wrong_signature_scope', $r['error']);
    }

    public function testUnsupportedSchemaVersionAndWrongScopeAreRefused(): void
    {
        $v2 = AP_Ext_Catalog::parse(
            $this->text('catalog-test-v2.json'),
            $this->text('catalog-test-v2.json.minisig'),
            $this->testPub()
        );
        $this->assertFalse($v2['ok']);
        $this->assertSame('unsupported_version', $v2['error']);

        $bad = AP_Ext_Catalog::parse(
            $this->text('test-signed.txt'),
            $this->text('test-signed.txt.minisig'),
            $this->testPub()
        );
        $this->assertFalse($bad['ok']);
        $this->assertSame('wrong_signature_scope', $bad['error'], 'scope is checked before the JSON is read');
    }

    public function testInvalidEntriesAreSkippedOneByOne(): void
    {
        $r = AP_Ext_Catalog::parse(
            $this->text('catalog-test-mixed.json'),
            $this->text('catalog-test-mixed.json.minisig'),
            $this->testPub()
        );
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame(['ap-buttons'], array_column($r['plugins'], 'slug'));
        $this->assertSame(['test-theme'], array_column($r['themes'], 'slug'));
        $this->assertSame('theme', $r['themes'][0]['type']);
        $this->assertSame(7, $r['skipped'], 'evil host, bad slug, short sha, wrong type, bad version, huge size, duplicate slug');
    }

    public function testFindReturnsOneEntryByTypeAndSlug(): void
    {
        $r = AP_Ext_Catalog::parse(
            $this->text('catalog-test-mixed.json'),
            $this->text('catalog-test-mixed.json.minisig'),
            $this->testPub()
        );
        $this->assertSame('Buttons', AP_Ext_Catalog::find($r, 'plugin', 'ap-buttons')['name'] ?? null);
        $this->assertSame('Test Theme', AP_Ext_Catalog::find($r, 'theme', 'test-theme')['name'] ?? null);
        $this->assertNull(AP_Ext_Catalog::find($r, 'theme', 'ap-buttons'));
        $this->assertNull(AP_Ext_Catalog::find($r, 'plugin', 'missing'));
        $this->assertNull(AP_Ext_Catalog::find($r, 'other', 'ap-buttons'));
        $this->assertNull(AP_Ext_Catalog::find($r, 'plugin', '../x'));
    }

    public function testValidEntryChecksEveryField(): void
    {
        $r = AP_Ext_Catalog::parse($this->text('catalog.json'), $this->text('catalog.json.minisig'));
        $good = $r['plugins'][0];
        $this->assertTrue(AP_Ext_Catalog::validEntry($good, 'plugin'));
        $this->assertFalse(AP_Ext_Catalog::validEntry($good, 'theme'), 'type must match the list');
        $cases = [
            'slug' => 'Bad_Slug',
            'name' => '',
            'version' => '1.0',
            'requires' => 'soon',
            'sha256' => str_repeat('G', 64),
            'size' => 0,
            'download_url' => 'http://raw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/master/plugins/ap-buttons/releases/ap-buttons-0.1.0.zip',
            'signature_url' => $good['download_url'] . '.sig',
            'signature' => '',
            'signature_trusted_comment' => 'something else',
        ];
        foreach ($cases as $key => $value) {
            $bad = $good;
            $bad[$key] = $value;
            $this->assertFalse(AP_Ext_Catalog::validEntry($bad, 'plugin'), $key);
        }
        $missing = $good;
        unset($missing['sha256']);
        $this->assertFalse(AP_Ext_Catalog::validEntry($missing, 'plugin'));
        $wrongFile = $good;
        $wrongFile['download_url'] = str_replace('ap-buttons-0.1.0.zip', 'other-9.9.9.zip', $good['download_url']);
        $wrongFile['signature_url'] = $wrongFile['download_url'] . '.minisig';
        $this->assertFalse(AP_Ext_Catalog::validEntry($wrongFile, 'plugin'), 'file name must be slug-version.zip');
    }

    public function testZipSizeCapIsSixteenMebibytes(): void
    {
        $this->assertSame(16777216, AP_Ext_Catalog::MAX_ZIP_BYTES);
        $r = AP_Ext_Catalog::parse($this->text('catalog.json'), $this->text('catalog.json.minisig'));
        $entry = $r['plugins'][0];
        $entry['size'] = 16777216;
        $this->assertTrue(AP_Ext_Catalog::validEntry($entry, 'plugin'), 'exactly the cap is allowed');
        $entry['size'] = 16777217;
        $this->assertFalse(AP_Ext_Catalog::validEntry($entry, 'plugin'), 'one byte over the cap is not');
    }
}
