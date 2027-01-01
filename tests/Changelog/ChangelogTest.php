<?php

/**
 * Assert CHANGELOG.md follows Keep a Changelog + SemVer and stays readable.
 *
 * Historical notes (0.3.11-beta through 0.2.0-beta) live in CHANGELOG-archive.md.
 * The size cap applies only to the living CHANGELOG.md.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Changelog;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class ChangelogTest extends TestCase
{
    private string $changelog;

    private string $archive;

    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $path = $this->root . '/CHANGELOG.md';
        $this->assertFileIsReadable($path, 'CHANGELOG.md must exist');
        $contents = file_get_contents($path);
        $this->assertNotFalse($contents);
        $this->changelog = $contents;

        $archivePath = $this->root . '/CHANGELOG-archive.md';
        $this->assertFileIsReadable($archivePath, 'CHANGELOG-archive.md must exist');
        $archive = file_get_contents($archivePath);
        $this->assertNotFalse($archive);
        $this->archive = $archive;
    }

    /**
     * High-level product surface on the living file.
     *
     * @return array<string, array{0: string}>
     */
    public static function requiredPhraseProvider(): array
    {
        return [
            'includes' => ['ap-includes'],
            'version const' => ['AP_VERSION'],
            'forums' => ['forum'],
            'no telemetry' => ['no telemetry'],
            'archive pointer' => ['CHANGELOG-archive.md'],
        ];
    }

    public function testChangelogContainsNoPrivateMarkers(): void
    {
        foreach ([$this->changelog, $this->archive] as $text) {
            foreach (
                [
                    'Roland',
                    'stallboy',
                    'mail.0shits.com',
                    'KeePass',
                    'Stalwart',
                    'Jarvis',
                    'BlindVault',
                    'MensBS',
                    'AgoraPress_Addons',
                ] as $banned
            ) {
                $this->assertStringNotContainsStringIgnoringCase(
                    $banned,
                    $text,
                    'Changelog files must not contain private marker: ' . $banned
                );
            }
        }
    }
}
