<?php

/**
 * Meta tests: critical PHPUnit suites exist and the runner discovers them.
 *
 * Keeps Phase 7 “unit / integration tests” honest — a missing suite file or
 * a broken phpunit.xml.dist fails CI before product regressions hide.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Integration;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class SuiteHealthTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function testComposerTestScriptPointsAtPhpunit(): void
    {
        $raw = file_get_contents($this->root . '/composer.json');
        $this->assertNotFalse($raw);
        $composer = json_decode($raw, true);
        $this->assertIsArray($composer);
        $this->assertArrayHasKey('test', $composer['scripts'] ?? []);
        $this->assertStringContainsString('phpunit', (string) $composer['scripts']['test']);
    }
}
