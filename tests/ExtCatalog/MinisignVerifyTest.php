<?php

/**
 * Minisign verification (Ed25519, prehashed ED mode with BLAKE2b-512) with the embedded release key.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Minisign;
use PHPUnit\Framework\TestCase;

final class MinisignVerifyTest extends TestCase
{
    private string $fx;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $this->fx = $root . '/tests/ExtCatalog/fixtures';
        $path = $root . '/ap-includes/class-ap-minisign.php';
        $this->assertFileExists($path, 'ap-includes/class-ap-minisign.php must exist');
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

    public function testSodiumIsAvailableHere(): void
    {
        $this->assertTrue(AP_Minisign::available());
    }

    public function testRealReleaseZipVerifiesWithTheEmbeddedKey(): void
    {
        $r = AP_Minisign::verifyFile($this->fx . '/ap-buttons-0.1.0.zip.bin', $this->text('ap-buttons-0.1.0.zip.minisig'));
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame('', $r['error']);
        $this->assertStringStartsWith('ap-buttons-0.1.0.zip sha256:296456071f3de0', $r['trusted_comment']);
    }

    public function testSecondRealReleaseZipVerifies(): void
    {
        $r = AP_Minisign::verifyFile($this->fx . '/ap-callouts-0.1.0.zip.bin', $this->text('ap-callouts-0.1.0.zip.minisig'));
        $this->assertTrue($r['ok'], $r['error']);
    }

    public function testRealCatalogVerifiesAsAString(): void
    {
        $r = AP_Minisign::verifyString($this->text('catalog.json'), $this->text('catalog.json.minisig'));
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame('catalog.json generated_at:2026-11-27T17:52:30Z', $r['trusted_comment']);
    }

    public function testTamperedZipIsRefused(): void
    {
        $r = AP_Minisign::verifyFile(
            $this->fx . '/ap-buttons-0.1.0-tampered.zip.bin',
            $this->text('ap-buttons-0.1.0.zip.minisig')
        );
        $this->assertFalse($r['ok']);
        $this->assertSame('bad_signature', $r['error']);
        $this->assertSame('', $r['trusted_comment']);
    }

    public function testTamperedCatalogIsRefused(): void
    {
        $r = AP_Minisign::verifyString($this->text('catalog-tampered.json'), $this->text('catalog.json.minisig'));
        $this->assertFalse($r['ok']);
        $this->assertSame('bad_signature', $r['error']);
    }

    public function testAlteredTrustedCommentIsRefused(): void
    {
        $sig = str_replace('source:2ea1ebace78d', 'source:000000000000', $this->text('ap-buttons-0.1.0.zip.minisig'));
        $r = AP_Minisign::verifyFile($this->fx . '/ap-buttons-0.1.0.zip.bin', $sig);
        $this->assertFalse($r['ok']);
        $this->assertSame('bad_global_signature', $r['error']);
    }

    public function testSignatureFromAnotherKeyIsRefusedByKeyId(): void
    {
        $r = AP_Minisign::verifyString($this->text('test-signed.txt'), $this->text('test-signed.txt.minisig'));
        $this->assertFalse($r['ok']);
        $this->assertSame('key_id_mismatch', $r['error']);
    }

    public function testExplicitKeyOverrideVerifiesTheThrowawayKeyFixture(): void
    {
        $r = AP_Minisign::verifyString(
            $this->text('test-signed.txt'),
            $this->text('test-signed.txt.minisig'),
            $this->testPub()
        );
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame('test-signed.txt scope:unit', $r['trusted_comment']);

        $wrong = AP_Minisign::verifyString(
            "changed\n",
            $this->text('test-signed.txt.minisig'),
            $this->testPub()
        );
        $this->assertSame('bad_signature', $wrong['error']);
    }

    public function testLegacyEdModeIsRefused(): void
    {
        $r = AP_Minisign::verifyString(
            $this->text('test-legacy.txt'),
            $this->text('test-legacy.txt.minisig'),
            $this->testPub()
        );
        $this->assertFalse($r['ok']);
        $this->assertSame('unsupported_algorithm', $r['error']);
    }

    public function testMalformedInputsReturnStableErrorCodes(): void
    {
        $zip = $this->fx . '/ap-buttons-0.1.0.zip.bin';
        $sig = $this->text('ap-buttons-0.1.0.zip.minisig');
        $this->assertSame('bad_format', AP_Minisign::verifyFile($zip, 'garbage')['error']);
        $this->assertSame('unreadable', AP_Minisign::verifyFile($this->fx . '/missing.zip.bin', $sig)['error']);
        $this->assertSame('bad_key', AP_Minisign::verifyFile($zip, $sig, 'not a key')['error']);
        $this->assertSame('too_large', AP_Minisign::verifyFile($zip, $sig, null, 100)['error']);
        $this->assertSame('too_large', AP_Minisign::verifyString(str_repeat('a', 200), $sig, null, 100)['error']);
    }
}
