<?php

/**
 * Minisign key and signature-file parsing for the extension catalog.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Minisign;
use PHPUnit\Framework\TestCase;

final class MinisignParseTest extends TestCase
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

    private function sigText(string $name): string
    {
        return (string) file_get_contents($this->fx . '/' . $name);
    }

    public function testEmbeddedPublicKeyMatchesTheReleaseKeyFile(): void
    {
        $lines = file($this->fx . '/minisign.pub', FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);
        $this->assertSame($lines[1], AP_Minisign::PUBLIC_KEY, 'embedded key must equal minisign.pub line 2');
        $this->assertSame('76528AD3B2D1C98B', AP_Minisign::KEY_ID);
    }

    public function testDecodePublicKeyReturnsKeyIdAndRawKey(): void
    {
        $key = AP_Minisign::decodePublicKey(AP_Minisign::PUBLIC_KEY);
        $this->assertIsArray($key);
        $this->assertSame('76528AD3B2D1C98B', $key['key_id']);
        $this->assertSame(32, strlen($key['key']));

        $test = AP_Minisign::decodePublicKey(trim((string) file($this->fx . '/test.pub')[1]));
        $this->assertIsArray($test);
        $this->assertSame('C02B4C01D24C3C41', $test['key_id']);
    }

    public function testDecodePublicKeyRejectsBadInput(): void
    {
        $this->assertNull(AP_Minisign::decodePublicKey(''));
        $this->assertNull(AP_Minisign::decodePublicKey('not base64 !!!'));
        $this->assertNull(AP_Minisign::decodePublicKey(base64_encode('Ed' . str_repeat('a', 20))), 'wrong length');
        $this->assertNull(AP_Minisign::decodePublicKey(base64_encode('XX' . str_repeat('a', 40))), 'wrong algorithm tag');
    }

    public function testParseSignatureReadsARealReleaseSignature(): void
    {
        $sig = AP_Minisign::parseSignature($this->sigText('ap-buttons-0.1.0.zip.minisig'));
        $this->assertIsArray($sig);
        $this->assertSame('ED', $sig['alg']);
        $this->assertSame('76528AD3B2D1C98B', $sig['key_id']);
        $this->assertSame(64, strlen($sig['sig']));
        $this->assertSame(64, strlen($sig['global_sig']));
        $this->assertSame(
            'ap-buttons-0.1.0.zip sha256:296456071f3de08869b46195277e25f07b11914525152ecf003e318cc56093b8 source:2ea1ebace78d',
            $sig['trusted_comment']
        );
    }

    public function testParseSignatureAcceptsCrlfLineEndings(): void
    {
        $text = str_replace("\n", "\r\n", $this->sigText('catalog.json.minisig'));
        $sig = AP_Minisign::parseSignature($text);
        $this->assertIsArray($sig);
        $this->assertSame('catalog.json generated_at:2026-11-27T17:52:30Z', $sig['trusted_comment']);
    }

    public function testParseSignatureReportsLegacyAlgorithmTag(): void
    {
        $sig = AP_Minisign::parseSignature($this->sigText('test-legacy.txt.minisig'));
        $this->assertIsArray($sig);
        $this->assertSame('Ed', $sig['alg']);
    }

    public function testParseSignatureRejectsMalformedFiles(): void
    {
        $good = explode("\n", rtrim($this->sigText('ap-buttons-0.1.0.zip.minisig'), "\n"));
        $this->assertNull(AP_Minisign::parseSignature(''));
        $this->assertNull(AP_Minisign::parseSignature('garbage'));
        $this->assertNull(AP_Minisign::parseSignature(implode("\n", array_slice($good, 0, 3))), 'missing global signature');
        $badLen = $good;
        $badLen[1] = base64_encode('ED' . str_repeat('a', 30));
        $this->assertNull(AP_Minisign::parseSignature(implode("\n", $badLen)), 'signature line wrong length');
        $noUntrusted = $good;
        $noUntrusted[0] = 'this is not an untrusted comment line';
        $this->assertNull(AP_Minisign::parseSignature(implode("\n", $noUntrusted)), 'first line must be an untrusted comment');
        $noTrusted = $good;
        $noTrusted[2] = 'not a trusted comment line';
        $this->assertNull(AP_Minisign::parseSignature(implode("\n", $noTrusted)));
        $badGlobal = $good;
        $badGlobal[3] = '!!!';
        $this->assertNull(AP_Minisign::parseSignature(implode("\n", $badGlobal)));
        $this->assertNull(AP_Minisign::parseSignature(str_repeat('x', 100000)), 'oversized input');
    }
}
