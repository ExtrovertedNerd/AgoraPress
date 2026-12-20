<?php

/**
 * Locked-down HTTPS GET for the extension catalog: allowlisted URLs only, timeout, size cap.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Ext_Http;
use PHPUnit\Framework\TestCase;

final class ExtHttpTest extends TestCase
{
    private const BASE = 'https://raw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/master/';

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/ap-includes/version.php';
        $path = $root . '/ap-includes/class-ap-ext-http.php';
        $this->assertFileExists($path, 'ap-includes/class-ap-ext-http.php must exist');
        require_once $path;
    }

    public function testConstants(): void
    {
        $this->assertSame(self::BASE . 'catalog.json', AP_Ext_Http::CATALOG_URL);
        $this->assertSame(self::BASE . 'catalog.json.minisig', AP_Ext_Http::CATALOG_SIG_URL);
        $this->assertSame(8, AP_Ext_Http::TIMEOUT_SECONDS);
        $this->assertSame(5, AP_Ext_Http::CONNECT_TIMEOUT_SECONDS);
        $this->assertSame('raw.githubusercontent.com', AP_Ext_Http::ALLOWED_HOST);
        $this->assertSame('/ExtrovertedNerd/AgoraPress-Extensions/', AP_Ext_Http::ALLOWED_PATH_PREFIX);
        $this->assertSame('AgoraPress/' . AP_VERSION . ' (ExtCatalog; no-site-id)', AP_Ext_Http::userAgent());
    }

    public function testUrlAllowedAcceptsRepoFilesOnly(): void
    {
        foreach (
            [
            self::BASE . 'catalog.json',
            self::BASE . 'plugins/ap-buttons/releases/ap-buttons-0.1.0.zip',
            self::BASE . 'plugins/ap-buttons/releases/ap-buttons-0.1.0.zip.minisig',
            self::BASE . 'themes/cedar/releases/cedar-1.0.0.zip',
            ] as $url
        ) {
            $this->assertTrue(AP_Ext_Http::urlAllowed($url), $url);
        }
        foreach (
            [
            'http://raw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/master/catalog.json',
            'https://github.com/ExtrovertedNerd/AgoraPress-Extensions/raw/master/catalog.json',
            'https://raw.githubusercontent.com.evil.example/ExtrovertedNerd/AgoraPress-Extensions/master/x.zip',
            'https://raw.githubusercontent.com@evil.example/ExtrovertedNerd/AgoraPress-Extensions/master/x.zip',
            'https://user:pw@raw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/master/x.zip',
            'https://raw.githubusercontent.com:8443/ExtrovertedNerd/AgoraPress-Extensions/master/x.zip',
            'https://raw.githubusercontent.com/ExtrovertedNerd/Other/master/x.zip',
            'https://raw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/../Other/x.zip',
            'https://raw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/%2e%2e/Other/x.zip',
            'https://raw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/master/a%2fb.zip',
            'https://raw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/master/x.zip?x=1',
            'https://raw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/master/x.zip#frag',
            "https://raw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/master/x\n.zip",
            'https://xraw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/master/x.zip',
            'https://raw.githubusercontent.com./ExtrovertedNerd/AgoraPress-Extensions/master/x.zip',
            'https://RAW.githubusercontent.com.evil.example/ExtrovertedNerd/AgoraPress-Extensions/master/x.zip',
            'https://objects.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/master/x.zip',
            'http://raw.githubusercontent.com/ExtrovertedNerd/AgoraPress-Extensions/master/x.zip',
            'file:///etc/passwd',
            '',
            ] as $url
        ) {
            $this->assertFalse(AP_Ext_Http::urlAllowed($url), $url);
        }
    }

    public function testDisallowedUrlNeverReachesTheTransport(): void
    {
        $calls = 0;
        $transport = static function (string $url, array $opts) use (&$calls): array {
            $calls++;

            return ['status' => 200, 'body' => 'x', 'error' => ''];
        };
        $r = AP_Ext_Http::get('https://evil.example/catalog.json', 1000, $transport);
        $this->assertFalse($r['ok']);
        $this->assertSame('url_not_allowed', $r['error']);
        $this->assertSame(0, $calls);
    }

    public function testGetPassesTimeoutsAgentAndSizeCapToTheTransport(): void
    {
        $seen = [];
        $transport = static function (string $url, array $opts) use (&$seen): array {
            $seen = ['url' => $url, 'opts' => $opts];

            return ['status' => 200, 'body' => 'hello', 'error' => ''];
        };
        $r = AP_Ext_Http::get(AP_Ext_Http::CATALOG_URL, 4096, $transport);
        $this->assertTrue($r['ok']);
        $this->assertSame(200, $r['status']);
        $this->assertSame('hello', $r['body']);
        $this->assertSame('', $r['error']);
        $this->assertSame(AP_Ext_Http::CATALOG_URL, $seen['url']);
        $this->assertSame(8, $seen['opts']['timeout']);
        $this->assertSame(5, $seen['opts']['connect_timeout']);
        $this->assertSame(4096, $seen['opts']['max_bytes']);
        $this->assertSame(AP_Ext_Http::userAgent(), $seen['opts']['user_agent']);
    }

    public function testGetAcceptsACustomTimeoutForZipDownloads(): void
    {
        $seen = [];
        $transport = static function (string $url, array $opts) use (&$seen): array {
            $seen = $opts;

            return ['status' => 200, 'body' => 'z', 'error' => ''];
        };
        AP_Ext_Http::get(self::BASE . 'plugins/a/releases/a-1.0.0.zip', 100, $transport, 30);
        $this->assertSame(30, $seen['timeout']);
    }

    public function testGetMapsFailuresToStableCodes(): void
    {
        $make = static fn (int $status, string $body, string $error): callable => static fn (string $u, array $o): array => [
            'status' => $status,
            'body' => $body,
            'error' => $error,
        ];
        $url = AP_Ext_Http::CATALOG_URL;
        $this->assertSame('http_404', AP_Ext_Http::get($url, 100, $make(404, 'nope', ''))['error']);
        $this->assertSame('http_500', AP_Ext_Http::get($url, 100, $make(500, '', ''))['error']);
        $this->assertSame('http_206', AP_Ext_Http::get($url, 100, $make(206, 'part', ''))['error'], 'only 200 is success');
        $this->assertSame('http_204', AP_Ext_Http::get($url, 100, $make(204, '', ''))['error']);
        $this->assertSame('http_301', AP_Ext_Http::get($url, 100, $make(301, '', ''))['error']);
        $this->assertSame('network', AP_Ext_Http::get($url, 100, $make(0, '', 'timed out'))['error']);
        $big = AP_Ext_Http::get($url, 10, $make(200, str_repeat('a', 11), ''));
        $this->assertFalse($big['ok']);
        $this->assertSame('too_large', $big['error']);
        $this->assertSame('', $big['body']);
        $this->assertSame('too_large', AP_Ext_Http::get($url, 10, $make(0, '', 'too_large'))['error']);
    }

    /**
     * Regression (HOTK-21): CURLOPT_RETURNTRANSFER set after CURLOPT_WRITEFUNCTION
     * replaces the write callback, so the real transport returned HTTP 200 with an
     * empty body and every catalog fetch failed as bad_format.
     */
    public function testCurlTransportDoesNotOverrideItsWriteCallback(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/ap-includes/class-ap-ext-http.php');
        $start = strpos($src, 'function curlTransport');
        $this->assertNotFalse($start);
        $body = substr($src, (int) $start);
        $this->assertStringContainsString('CURLOPT_WRITEFUNCTION', $body);
        $this->assertStringNotContainsString('CURLOPT_RETURNTRANSFER', $body);
    }
}
