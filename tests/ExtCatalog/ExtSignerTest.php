<?php

/**
 * The run-time test signer verifies through AP_Minisign, so later tests can trust it.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Minisign;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ExtSignerTest extends TestCase
{
    use ExtFixtures;

    protected function setUp(): void
    {
        $this->bootAdmin();
    }

    protected function tearDown(): void
    {
        $this->shutdownAdmin();
    }

    public function testRuntimeSignatureVerifiesWithItsOwnKeyOnly(): void
    {
        $a = $this->newSigner();
        $b = $this->newSigner();
        $sig = ($a['sign'])('hello bytes', 'scope:unit');

        $ok = AP_Minisign::verifyString('hello bytes', $sig, $a['pub']);
        $this->assertTrue($ok['ok'], $ok['error']);
        $this->assertSame('scope:unit', $ok['trusted_comment']);

        $this->assertSame('bad_signature', AP_Minisign::verifyString('hello bytez', $sig, $a['pub'])['error']);
        $this->assertSame('key_id_mismatch', AP_Minisign::verifyString('hello bytes', $sig, $b['pub'])['error']);
        $this->assertSame('key_id_mismatch', AP_Minisign::verifyString('hello bytes', $sig)['error'], 'never the embedded key');
    }

    public function testTrustedCommentIsCoveredByTheGlobalSignature(): void
    {
        $a = $this->newSigner();
        $sig = ($a['sign'])('data', 'scope:one');
        $forged = str_replace('scope:one', 'scope:two', $sig);
        $this->assertSame('bad_global_signature', AP_Minisign::verifyString('data', $forged, $a['pub'])['error']);
    }
}
