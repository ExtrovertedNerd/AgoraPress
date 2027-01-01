<?php

/**
 * Assert README.md contains vision summary and quick-start (Phase 0).
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Readme;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class ReadmeTest extends TestCase
{
    private string $readme;

    protected function setUp(): void
    {
        $path = dirname(__DIR__, 2) . '/README.md';
        $this->assertFileIsReadable($path, 'README.md must exist');
        $contents = file_get_contents($path);
        $this->assertNotFalse($contents);
        $this->readme = $contents;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function requiredPhraseProvider(): array
    {
        return [
            'free forever' => ['free forever'],
            'no telemetry' => ['no telemetry'],
            'WP theme compatibility' => ['Classic WordPress Theme Compatibility'],
            'static pages' => ['Static Pages'],
            'blog' => ['Blog'],
            'forum' => ['Forum'],
            'docker compose' => ['docker compose'],
            'config sample' => ['ap-config-sample.php'],
            'table prefix' => ['ap_'],
            'php version' => ['PHP 8.2'],
            'license short' => ['GPLv2'],
            'beta version' => ['0.3.13-beta'],
            'analytics screen' => ['Tools → Analytics'],
            'analytics option' => ['analytics_enabled'],
        ];
    }

    public function testReadmeIsNotAStub(): void
    {
        $nonEmpty = array_filter(
            explode("\n", $this->readme),
            static fn(string $line): bool => trim($line) !== ''
        );
        $this->assertGreaterThanOrEqual(
            40,
            count($nonEmpty),
            'README must be a full vision + quick-start document'
        );
        $this->assertGreaterThanOrEqual(2000, strlen($this->readme));
    }
}
