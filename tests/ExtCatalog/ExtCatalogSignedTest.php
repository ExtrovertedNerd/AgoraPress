<?php

/**
 * Catalog trusted comment and generated_at rules, tested with a run-time signing key.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Ext_Catalog;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ExtCatalogSignedTest extends TestCase
{
    use ExtFixtures;

    private const GEN = '2026-12-01T10:00:00Z';

    protected function setUp(): void
    {
        $this->bootAdmin();
    }

    protected function tearDown(): void
    {
        $this->shutdownAdmin();
    }

    /**
     * @return array{ok: bool, error: string, generated_at: string, plugins: array, themes: array}
     */
    private function parseWith(string $generatedAt, ?string $comment = null, ?string $rawJson = null): array
    {
        $signer = $this->newSigner();
        $cat = $this->signedCatalog($signer, $generatedAt, [], [], $comment);
        if ($rawJson !== null) {
            $cat = ['json' => $rawJson, 'sig' => ($signer['sign'])($rawJson, $comment ?? 'catalog.json generated_at:' . $generatedAt)];
        }

        return AP_Ext_Catalog::parse($cat['json'], $cat['sig'], $signer['pub']);
    }

    public function testStrictCommentMatchingGeneratedAtIsAccepted(): void
    {
        $r = $this->parseWith(self::GEN);
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame(self::GEN, $r['generated_at']);
    }

    public function testCommentTimestampMustEqualTheSignedJson(): void
    {
        $signer = $this->newSigner();
        $cat = $this->signedCatalog($signer, self::GEN, [], [], 'catalog.json generated_at:2026-12-02T10:00:00Z');
        $r = AP_Ext_Catalog::parse($cat['json'], $cat['sig'], $signer['pub']);
        $this->assertFalse($r['ok']);
        $this->assertSame('generated_at_mismatch', $r['error']);
        $this->assertSame([], $r['plugins']);
    }

    public function testJsonWithoutAGeneratedAtStringIsAMismatch(): void
    {
        foreach (
            [
            '{"catalog_version":1,"plugins":[],"themes":[]}',
            '{"catalog_version":1,"generated_at":20261201,"plugins":[],"themes":[]}',
            '{"catalog_version":1,"generated_at":"","plugins":[],"themes":[]}',
            ] as $raw
        ) {
            $r = $this->parseWith(self::GEN, null, $raw);
            $this->assertFalse($r['ok'], $raw);
            $this->assertSame('generated_at_mismatch', $r['error'], $raw);
        }
    }

    public function testLooseCommentsAreRefusedAsWrongScope(): void
    {
        foreach (
            [
            'catalog.json',
            'catalog.json generated_at:',
            'catalog.json generated_at:' . self::GEN . ' extra',
            ' catalog.json generated_at:' . self::GEN,
            'catalog.json generated_at:2026-12-01',
            'catalog.json generated_at:2026-12-01T10:00:00+00:00',
            'catalog.json generated_at:2026-12-01T10:00:00Z' . "\t",
            'ap-buttons-0.1.0.zip sha256:' . str_repeat('a', 64) . ' source:abc',
            ] as $comment
        ) {
            $r = $this->parseWith(self::GEN, $comment);
            $this->assertFalse($r['ok'], $comment);
            $this->assertSame('wrong_signature_scope', $r['error'], $comment);
        }
    }

    public function testSignedNonJsonIsBadJson(): void
    {
        $signer = $this->newSigner();
        $body = 'this is not json';
        $sig = ($signer['sign'])($body, 'catalog.json generated_at:' . self::GEN);
        $r = AP_Ext_Catalog::parse($body, $sig, $signer['pub']);
        $this->assertFalse($r['ok']);
        $this->assertSame('bad_json', $r['error']);
        $this->assertSame([], $r['plugins']);
    }

    public function testSignedJsonThatIsNotAnObjectIsBadJson(): void
    {
        $signer = $this->newSigner();
        foreach (['[]', '"text"', '12'] as $body) {
            $sig = ($signer['sign'])($body, 'catalog.json generated_at:' . self::GEN);
            $r = AP_Ext_Catalog::parse($body, $sig, $signer['pub']);
            $this->assertFalse($r['ok'], $body);
            $this->assertSame('bad_json', $r['error'], $body);
        }
    }

    public function testBuiltInFloorRefusesACatalogOlderThanTheLastKnownOne(): void
    {
        $this->assertSame('2026-11-28T23:19:27Z', AP_Ext_Catalog::MIN_GENERATED_AT);
        $old = $this->parseWith('2026-11-28T23:19:26Z');
        $this->assertFalse($old['ok']);
        $this->assertSame('catalog_rollback', $old['error']);
        $same = $this->parseWith(AP_Ext_Catalog::MIN_GENERATED_AT);
        $this->assertTrue($same['ok'], $same['error']);
    }
}
