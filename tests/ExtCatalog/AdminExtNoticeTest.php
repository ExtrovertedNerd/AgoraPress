<?php

/**
 * Catalog status banner: stale cache, load errors, no raw error codes shown.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Admin_Ext_Browse;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class AdminExtNoticeTest extends TestCase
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
     * @return array<string, mixed>
     */
    private function load(bool $ok, string $error = '', bool $stale = false): array
    {
        return ['ok' => $ok, 'error' => $error, 'stale' => $stale, 'from_cache' => $stale, 'fetched_at' => 1000,
            'generated_at' => '', 'plugins' => [], 'themes' => [], 'skipped' => 0];
    }

    public function testFreshCatalogShowsNoBanner(): void
    {
        $this->assertSame('', AP_Admin_Ext_Browse::statusNotice($this->load(true)));
    }

    public function testStaleCatalogShowsAWarning(): void
    {
        $html = AP_Admin_Ext_Browse::statusNotice($this->load(true, '', true));
        $this->assertStringContainsString('ap-ext-notice', $html);
        $this->assertStringContainsString('ap-notice--warning', $html);
        $this->assertStringContainsString('Showing the last saved catalog.', $html);
    }

    public function testEachFailureHasAPlainSentence(): void
    {
        $expect = [
            'network' => 'could not be reached',
            'http_404' => 'could not be reached',
            'too_large' => 'could not be reached',
            'bad_signature' => 'failed its signature check',
            'bad_global_signature' => 'failed its signature check',
            'key_id_mismatch' => 'failed its signature check',
            'unsupported_algorithm' => 'failed its signature check',
            'wrong_signature_scope' => 'failed its signature check',
            'bad_format' => 'failed its signature check',
            'unsupported_version' => 'needs a newer AgoraPress',
            'sodium_missing' => 'PHP sodium extension',
        ];
        foreach ($expect as $code => $phrase) {
            $html = AP_Admin_Ext_Browse::statusNotice($this->load(false, $code));
            $this->assertStringContainsString('ap-notice--error', $html, $code);
            $this->assertStringContainsString('The extension catalog could not be loaded.', $html, $code);
            $this->assertStringContainsString($phrase, $html, $code);
            $this->assertStringNotContainsString($code, $html, 'raw codes are never shown');
        }
        $other = AP_Admin_Ext_Browse::statusNotice($this->load(false, 'weird<script>'));
        $this->assertStringContainsString('could not be verified', $other);
        $this->assertStringNotContainsString('weird', $other);
        $this->assertStringNotContainsString('<script>', $other);
    }
}
