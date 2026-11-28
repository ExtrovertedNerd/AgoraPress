<?php

/**
 * Download plus every check, before anything touches the plugins or themes folder.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Ext_Catalog;
use AP_Ext_Download;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class ExtDownloadTest extends TestCase
{
    use ExtFixtures;

    /** @var array<string, mixed> */
    private array $entry = [];

    protected function setUp(): void
    {
        $this->bootAdmin();
        $path = $this->root . '/ap-includes/class-ap-ext-download.php';
        $this->assertFileExists($path, 'ap-includes/class-ap-ext-download.php must exist');
        require_once $path;
        $this->entry = AP_Ext_Catalog::find($this->realCatalog(), 'plugin', 'ap-buttons') ?? [];
        $this->assertNotSame([], $this->entry);
    }

    protected function tearDown(): void
    {
        $this->shutdownAdmin();
    }

    private function tmpFiles(): array
    {
        return array_values(array_diff(scandir($this->work . '/tmp') ?: [], ['.', '..']));
    }

    /**
     * @return array<string, string>
     */
    private function map(string $zip = 'ap-buttons-0.1.0.zip', string $sig = 'ap-buttons-0.1.0.zip.minisig'): array
    {
        return [$this->entry['download_url'] => $zip, $this->entry['signature_url'] => $sig];
    }

    private function fetch(array $map, ?array $entry = null, array $opts = []): array
    {
        return AP_Ext_Download::fetchVerified(
            $entry ?? $this->entry,
            $this->serveFiles($map),
            $opts + ['tmp_dir' => $this->work . '/tmp']
        );
    }

    public function testVerifiedDownloadIsWrittenToAPrivateTempFile(): void
    {
        $r = $this->fetch($this->map());
        $this->assertTrue($r['ok'], $r['error']);
        $this->assertSame('', $r['error']);
        $this->assertFileExists($r['path']);
        $this->assertSame($this->work . '/tmp', dirname($r['path']));
        $this->assertSame($this->entry['sha256'], hash_file('sha256', $r['path']));
        $this->assertSame(0600, fileperms($r['path']) & 0777);
        $this->assertSame(2, $this->httpCalls, 'zip, then signature');
    }

    public function testTamperedZipOfTheSameSizeIsRefusedAndLeavesNothingBehind(): void
    {
        $r = $this->fetch($this->map('ap-buttons-0.1.0-tampered.zip'));
        $this->assertFalse($r['ok']);
        $this->assertSame('sha256_mismatch', $r['error']);
        $this->assertSame('', $r['path']);
        $this->assertSame([], $this->tmpFiles());
        $this->assertSame(1, $this->httpCalls, 'the signature is not even fetched');
    }

    public function testWrongSizeIsRefused(): void
    {
        $r = $this->fetch($this->map('ap-callouts-0.1.0.zip'));
        $this->assertFalse($r['ok']);
        $this->assertSame('size_mismatch', $r['error']);
        $this->assertSame([], $this->tmpFiles());
    }

    public function testSwappedSignatureFileIsRefused(): void
    {
        $r = $this->fetch($this->map('ap-buttons-0.1.0.zip', 'ap-callouts-0.1.0.zip.minisig'));
        $this->assertFalse($r['ok']);
        $this->assertSame('signature_mismatch', $r['error']);
        $this->assertSame([], $this->tmpFiles());
    }

    public function testValidSignatureForTheWrongFileIsRefused(): void
    {
        $bad = $this->entry;
        $bad['sha256'] = hash_file('sha256', $this->fx . '/ap-buttons-0.1.0-tampered.zip.bin');
        $r = $this->fetch($this->map('ap-buttons-0.1.0-tampered.zip'), $bad);
        $this->assertFalse($r['ok']);
        $this->assertSame('bad_signature', $r['error']);
        $this->assertSame([], $this->tmpFiles(), 'the temp file is removed on a failed verify');
    }

    public function testTrustedCommentMustMatchTheCatalogEntry(): void
    {
        $bad = $this->entry;
        $bad['signature_trusted_comment'] = 'ap-buttons-0.1.0.zip sha256:' . $this->entry['sha256'] . ' source:other';
        $r = $this->fetch($this->map(), $bad);
        $this->assertFalse($r['ok']);
        $this->assertSame('comment_mismatch', $r['error']);
        $this->assertSame([], $this->tmpFiles());
    }

    public function testTransportFailuresAreReported(): void
    {
        $down = AP_Ext_Download::fetchVerified($this->entry, static fn (string $u, array $o): array => ['status' => 0, 'body' => '', 'error' => 'x'], ['tmp_dir' => $this->work . '/tmp']);
        $this->assertSame('network', $down['error']);

        $noSig = $this->fetch([$this->entry['download_url'] => 'ap-buttons-0.1.0.zip']);
        $this->assertFalse($noSig['ok']);
        $this->assertSame('http_404', $noSig['error']);
        $this->assertSame([], $this->tmpFiles());
    }

    public function testEntryWithAForeignUrlNeverReachesTheTransport(): void
    {
        $evil = $this->entry;
        $evil['download_url'] = 'https://evil.example/ap-buttons-0.1.0.zip';
        $r = $this->fetch($this->map(), $evil);
        $this->assertSame('url_not_allowed', $r['error']);
        $this->assertSame(0, $this->httpCalls);
    }

    public function testThrowawayKeyNeedsTheExplicitKeyOption(): void
    {
        $entry = $this->throwawayEntry('theme', 'test-theme', '1.0.0', 'test-theme-1.0.0.zip');
        $map = [$entry['download_url'] => 'test-theme-1.0.0.zip', $entry['signature_url'] => 'test-theme-1.0.0.zip.minisig'];
        $refused = $this->fetch($map, $entry);
        $this->assertSame('key_id_mismatch', $refused['error']);
        $this->assertSame([], $this->tmpFiles());

        $ok = $this->fetch($map, $entry, ['pub_key' => $this->testPub()]);
        $this->assertTrue($ok['ok'], $ok['error']);
    }
}
