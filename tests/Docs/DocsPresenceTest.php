<?php

/**
 * Charter presence tests for public docs (humans + Grok Bot).
 *
 * Small guards so a required guide cannot disappear silently. Topic depth
 * lives in DeveloperDocsTest; this class maps 1:1 to SPEC / Phase 5 TODO
 * plus SPEC success-criteria locks (Phase 6).
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Docs;

use AP_Cli;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class DocsPresenceTest extends TestCase
{
    private string $root;

    private string $docsRoot;

    /**
     * Private markers that must not appear in any public docs/*.md file.
     * Persona names, private mail hosts, credential stores, and Addons skins.
     *
     * @var list<string>
     */
    private const PRIVATE_MARKERS = [
        'Roland',
        'stallboy',
        'mail.0shits.com',
        '0shits.com',
        'KeePass',
        'Stalwart',
        'Jarvis',
        'BlindVault',
        'MensBS',
        'AgoraPress_Addons',
    ];

    /**
     * Hosts allowed in public landing docs (RFC 2606 examples, loopback,
     * already-public product site, public third-party references).
     *
     * @var list<string>
     */
    private const PUBLIC_SAFE_HOSTS = [
        'localhost',
        '127.0.0.1',
        'example.com',
        'example.net',
        'example.org',
        'smtp.example.com',
        'your-domain.example',
        'agorapress.extrovertednerd.com',
        'github.com',
        'docs.docker.com',
        'www.gnu.org',
        'gnu.org',
        'keepachangelog.com',
        'semver.org',
    ];

    /**
     * /var/www/ leaves allowed in public docs (shipped Docker / nginx examples).
     *
     * @var list<string>
     */
    private const PUBLIC_SAFE_VAR_WWW = [
        'agorapress',
        'html',
        'site',
    ];

    /**
     * Other-product names. Allowed only in docs/bot_handbook.md as **not in core**.
     *
     * @var list<string>
     */
    private const OTHER_PRODUCT_MARKERS = [
        'HaulTN',
        'Themis',
        'Logos',
    ];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->docsRoot = $this->root . '/docs';
        $this->assertDirectoryExists($this->docsRoot, 'docs/ directory must exist');
        require_once $this->root . '/ap-includes/class-ap-cli.php';
        AP_Cli::reset();
    }

    protected function tearDown(): void
    {
        AP_Cli::reset();
    }

    public function testBotHandbookStatesPublicSafeRuleAndDoNotInventSurfaces(): void
    {
        $text = $this->readDoc('bot_handbook.md');
        $lower = strtolower($text);
        $this->assertTrue(
            str_contains($lower, 'public-safe')
            || str_contains($lower, 'this repository is **public**')
            || str_contains($lower, 'this repository is public'),
            'docs/bot_handbook.md should state the public-safe / public-repository rule'
        );
        $this->assertTrue(
            str_contains($lower, 'do not invent surfaces')
            || str_contains($lower, 'do **not invent** surfaces'),
            'docs/bot_handbook.md should say do not invent surfaces'
        );
        $this->assertStringContainsStringIgnoringCase('never write', $text);
        $this->assertStringContainsStringIgnoringCase('not in core', $text);
        $this->assertMatchesRegularExpression('/(?im)^##\s+How to use these docs\s*$/', $text);
        $this->assertMatchesRegularExpression('/(?im)^##\s+Public-safe rule\s*$/', $text);
        $this->assertMatchesRegularExpression('/(?im)^##\s+Do not invent surfaces\s*$/', $text);
        $this->assertMatchesRegularExpression('/(?im)^##\s+When to say \*\*not in core\*\*\s*$/', $text);
        $this->assertMatchesRegularExpression('/(?im)^##\s+Diagnose from generic symptoms\s*$/', $text);
        $this->assertMatchesRegularExpression('/(?im)^##\s+File a Heph bug\s*$/', $text);
        $this->assertMatchesRegularExpression('/(?im)^##\s+Close the customer loop\s*$/', $text);
        $this->assertStringContainsStringIgnoringCase('README.md', $text);
        $this->assertStringContainsString('troubleshooting.md', $text);
        $this->assertStringContainsStringIgnoringCase('registry name **AgoraPress**', $text);
        $this->assertStringContainsString('agent_api.md', $text);
        $this->assertStringContainsStringIgnoringCase('do not duplicate', $text);
        $this->assertStringContainsStringIgnoringCase('job id', $text);
        $this->assertStringContainsStringIgnoringCase('HaulTN', $text);
        $this->assertStringContainsStringIgnoringCase('Gutenberg', $text);
        $this->assertStringContainsStringIgnoringCase('AP_TELEMETRY', $text);
        foreach (self::PRIVATE_MARKERS as $banned) {
            $this->assertStringNotContainsStringIgnoringCase(
                $banned,
                $text,
                "docs/bot_handbook.md must not contain private marker: {$banned}"
            );
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function docsMarkdownFileProvider(): array
    {
        $dir = dirname(__DIR__, 2) . '/docs';
        $out = [];
        $files = glob($dir . '/*.md') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $path) {
            $name = basename($path);
            $out[$name] = [$name];
        }

        return $out;
    }

    #[DataProvider('docsMarkdownFileProvider')]
    public function testDocsFileContainsNoPrivateMarkers(string $relative): void
    {
        $text = $this->readDoc($relative);
        foreach (self::PRIVATE_MARKERS as $banned) {
            $this->assertStringNotContainsStringIgnoringCase(
                $banned,
                $text,
                "docs/{$relative} must not contain private marker: {$banned}"
            );
        }
    }

    /**
     * Public landing files (not only docs/*.md) must stay secret-safe.
     * Generic mail examples are the only SMTP host / from-address samples.
     *
     * @return array<string, array{0: string}>
     */
    public static function publicProductFileProvider(): array
    {
        return [
            'README.md' => ['README.md'],
            'CHANGELOG.md' => ['CHANGELOG.md'],
            'CHANGELOG-archive.md' => ['CHANGELOG-archive.md'],
            'ap-config-sample.php' => ['ap-config-sample.php'],
        ];
    }

    #[DataProvider('publicProductFileProvider')]
    public function testPublicProductFileContainsNoPrivateMarkers(string $relative): void
    {
        $path = $this->root . '/' . $relative;
        $this->assertFileIsReadable($path, "Missing public file: {$relative}");
        $text = (string) file_get_contents($path);
        foreach (self::PRIVATE_MARKERS as $banned) {
            $this->assertStringNotContainsStringIgnoringCase(
                $banned,
                $text,
                "{$relative} must not contain private marker: {$banned}"
            );
        }
    }

    public function testPublicSafeMailExamplesAppearInOperatorDocs(): void
    {
        foreach (
            [
                'docs/README.md',
                'docs/bot_handbook.md',
                'docs/admin.md',
                'docs/security.md',
                'docs/install.md',
                'docs/troubleshooting.md',
                'docs/cli.md',
                'docs/forums.md',
                'ap-config-sample.php',
            ] as $relative
        ) {
            $path = $this->root . '/' . $relative;
            $this->assertFileIsReadable($path, "Missing {$relative}");
            $text = (string) file_get_contents($path);
            $this->assertStringContainsString(
                'smtp.example.com',
                $text,
                "{$relative} should use generic SMTP host smtp.example.com"
            );
            $this->assertStringContainsString(
                'noreply@example.com',
                $text,
                "{$relative} should use generic from-address noreply@example.com"
            );
        }
    }

    /**
     * SPEC: public landing files use generic hosts/mailboxes only. No private
     * hosts, persona mailboxes, live fleet inventory, or Addons skins.
     *
     * @return array<string, array{0: string}>
     */
    public static function publicSafeLandingFileProvider(): array
    {
        $root = dirname(__DIR__, 2);
        $out = [];
        $docs = glob($root . '/docs/*.md') ?: [];
        sort($docs, SORT_STRING);
        foreach ($docs as $path) {
            $rel = 'docs/' . basename($path);
            $out[$rel] = [$rel];
        }
        foreach (
            [
                'README.md',
                'CHANGELOG.md',
                'CHANGELOG-archive.md',
                'ap-config-sample.php',
                'composer.json',
                'ap-content/themes/agora/style.css',
            ] as $rel
        ) {
            $out[$rel] = [$rel];
        }

        return $out;
    }

    #[DataProvider('publicSafeLandingFileProvider')]
    public function testPublicLandingFileStaysPublicSafe(string $relative): void
    {
        $path = $this->root . '/' . $relative;
        $this->assertFileIsReadable($path, "Missing public file: {$relative}");
        $text = (string) file_get_contents($path);
        $this->assertDocumentIsPublicSafe($relative, $text);
    }

    /**
     * INSTRUCTIONS: no private hosts, persona mailboxes, or fleet inventory
     * in shipped product comments / headers.
     */
    public function testShippedProductFilesStayPublicSafe(): void
    {
        $files = $this->shippedProductTextFiles();
        $this->assertNotSame([], $files, 'expected shipped product source files');

        foreach ($files as $path) {
            $relative = substr($path, strlen($this->root) + 1);
            $text = (string) file_get_contents($path);
            foreach (self::PRIVATE_MARKERS as $banned) {
                $this->assertStringNotContainsStringIgnoringCase(
                    $banned,
                    $text,
                    "{$relative} must not contain private marker: {$banned}"
                );
            }

            preg_match_all('/[a-z0-9.-]*extrovertednerd\.com/i', $text, $orgHits);
            foreach ($orgHits[0] as $hit) {
                $this->assertSame(
                    'agorapress.extrovertednerd.com',
                    strtolower($hit),
                    "{$relative} may name only the public product host, not fleet inventory ({$hit})"
                );
            }

            preg_match_all('/[A-Z0-9._%+\-]+@([A-Z0-9.\-]+\.[A-Z]{2,})/i', $text, $mailHits);
            foreach ($mailHits[1] as $domain) {
                $this->assertTrue(
                    $this->isAllowedShippedMailboxDomain(strtolower($domain)),
                    "{$relative} mailbox must be a generic example, got @{$domain}"
                );
            }
        }
    }

    /**
     * Phase 6 charter guides must restate the public-safe rule (generic
     * examples only; no private hosts, persona mailboxes, or fleet inventory).
     *
     * @return array<string, array{0: string}>
     */
    public static function charterPublicSafeGuideProvider(): array
    {
        return [
            'admin' => ['admin.md'],
            'themes' => ['themes.md'],
            'editor' => ['editor.md'],
            'forums' => ['forums.md'],
            'troubleshooting' => ['troubleshooting.md'],
            'catalog' => ['features_and_functions.md'],
        ];
    }

    #[DataProvider('charterPublicSafeGuideProvider')]
    public function testCharterGuideStatesPublicSafeRule(string $relative): void
    {
        $text = $this->readDoc($relative);
        $this->assertDocumentIsPublicSafe('docs/' . $relative, $text);
        $lower = strtolower($text);
        $this->assertTrue(
            str_contains($lower, 'private host'),
            "docs/{$relative} should forbid private hosts"
        );
        $this->assertTrue(
            str_contains($lower, 'persona mailbox'),
            "docs/{$relative} should forbid persona mailboxes"
        );
        $this->assertTrue(
            str_contains($lower, 'fleet inventory'),
            "docs/{$relative} should forbid live fleet inventory"
        );
        $this->assertStringContainsString(
            'example.com',
            $text,
            "docs/{$relative} should use generic example.com"
        );
    }

    /**
     * Charter Last Post / move / merge / split / report sections must restate
     * the public-safe rule in-section (not only elsewhere in the same file).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function charterPublicSafeSectionProvider(): array
    {
        return [
            'forums last post' => ['forums.md', 'Last Post'],
            'forums moderation' => ['forums.md', 'Moderation'],
            'admin topics' => ['admin.md', 'Topics (move and merge)'],
            'troubleshooting last post' => ['troubleshooting.md', 'Last Post points at a deleted topic'],
            'troubleshooting cannot move' => ['troubleshooting.md', 'Cannot move a topic'],
            'catalog forum moderation' => ['features_and_functions.md', 'Forum moderation'],
        ];
    }

    #[DataProvider('charterPublicSafeSectionProvider')]
    public function testCharterSectionStatesPublicSafeRule(string $relative, string $heading): void
    {
        $text = $this->readDoc($relative);
        $section = $this->markdownH2Section($text, $heading);
        $this->assertDocumentIsPublicSafe('docs/' . $relative . '#' . $heading, $section);
        $lower = strtolower($section);
        $this->assertTrue(
            str_contains($lower, 'private host'),
            "docs/{$relative} ## {$heading} should forbid private hosts"
        );
        $this->assertTrue(
            str_contains($lower, 'persona mailbox'),
            "docs/{$relative} ## {$heading} should forbid persona mailboxes"
        );
        $this->assertTrue(
            str_contains($lower, 'fleet inventory'),
            "docs/{$relative} ## {$heading} should forbid live fleet inventory"
        );
        $this->assertStringContainsString(
            'example.com',
            $section,
            "docs/{$relative} ## {$heading} should use generic example.com"
        );
    }

    public function testDocsIndexAndHandbookStateFleetAndPersonaRule(): void
    {
        foreach (['docs/README.md', 'docs/bot_handbook.md'] as $relative) {
            $path = $this->root . '/' . $relative;
            $this->assertFileIsReadable($path, "Missing {$relative}");
            $text = (string) file_get_contents($path);
            $lower = strtolower($text);
            $this->assertTrue(
                str_contains($lower, 'persona'),
                "{$relative} should mention persona mailboxes as forbidden"
            );
            $this->assertTrue(
                str_contains($lower, 'inventory') || str_contains($lower, 'fleet'),
                "{$relative} should mention live-site / fleet inventory as forbidden"
            );
            $this->assertStringContainsStringIgnoringCase('private host', $text);
            $this->assertStringContainsString('example.com', $text);
            $this->assertStringContainsString('admin@example.com', $text);
        }
    }

    /**
     * SPEC success: no public landing doc names a private host, mailbox, or
     * Addons skin. Charter guides are scanned in
     * testDocsFileContainsNoPrivateMarkers; README / CHANGELOG / sample in
     * testPublicProductFileContainsNoPrivateMarkers.
     */
    public function testSpecSuccessRootReadmeHasNoPrivateMarkers(): void
    {
        $readmePath = $this->root . '/README.md';
        $this->assertFileIsReadable($readmePath);
        $readme = (string) file_get_contents($readmePath);
        foreach (self::PRIVATE_MARKERS as $banned) {
            $this->assertStringNotContainsStringIgnoringCase(
                $banned,
                $readme,
                "README.md must not contain private marker: {$banned}"
            );
        }
    }

    private function readDoc(string $relative): string
    {
        $path = $this->docsRoot . '/' . $relative;
        $this->assertFileIsReadable($path, "Missing docs/{$relative}");
        $contents = file_get_contents($path);
        $this->assertNotFalse($contents);

        return $contents;
    }

    private function assertDocumentIsPublicSafe(string $relative, string $text): void
    {
        foreach (self::PRIVATE_MARKERS as $banned) {
            $this->assertStringNotContainsStringIgnoringCase(
                $banned,
                $text,
                "{$relative} must not contain private marker: {$banned}"
            );
        }

        if ($relative !== 'docs/bot_handbook.md') {
            foreach (self::OTHER_PRODUCT_MARKERS as $banned) {
                $this->assertStringNotContainsStringIgnoringCase(
                    $banned,
                    $text,
                    "{$relative} must not name other-product {$banned} (not in core)"
                );
            }
        }

        preg_match_all('/[a-z0-9.-]*extrovertednerd\.com/i', $text, $orgHits);
        foreach ($orgHits[0] as $hit) {
            $this->assertSame(
                'agorapress.extrovertednerd.com',
                strtolower($hit),
                "{$relative} may name only the public product host, not fleet inventory ({$hit})"
            );
        }

        preg_match_all('/[A-Z0-9._%+\-]+@([A-Z0-9.\-]+\.[A-Z]{2,})/i', $text, $mailHits);
        foreach ($mailHits[1] as $domain) {
            $domain = strtolower($domain);
            $this->assertTrue(
                $this->isAllowedExampleMailboxDomain($domain),
                "{$relative} mailbox must be @example.com (or .net/.org), got @{$domain}"
            );
        }

        preg_match_all('~https?://([a-zA-Z0-9.-]+)~i', $text, $urlHits);
        foreach ($urlHits[1] as $host) {
            $host = strtolower($host);
            if ($host === '' || str_contains($host, '…') || str_contains($host, '...')) {
                continue;
            }
            $this->assertTrue(
                $this->isAllowedPublicHost($host),
                "{$relative} must not name private host {$host}"
            );
        }

        preg_match_all('#(?<![A-Za-z0-9])/(home|root|srv|opt|etc)/[^\s`\'")\]]+#', $text, $pathHits);
        $this->assertSame(
            [],
            $pathHits[0],
            "{$relative} must not document private host paths"
        );

        preg_match_all('#/var/www/([A-Za-z0-9._-]*)#', $text, $wwwHits);
        foreach ($wwwHits[1] as $leaf) {
            $this->assertContains(
                $leaf,
                self::PUBLIC_SAFE_VAR_WWW,
                "{$relative} /var/www/{$leaf} is not a shipped generic example"
            );
        }
    }

    private function isAllowedExampleMailboxDomain(string $domain): bool
    {
        foreach (['example.com', 'example.net', 'example.org'] as $root) {
            if ($domain === $root || str_ends_with($domain, '.' . $root)) {
                return true;
            }
        }

        return false;
    }

    private function isAllowedShippedMailboxDomain(string $domain): bool
    {
        foreach (['.example', '.test', '.invalid', '.localhost'] as $suffix) {
            if (str_ends_with($domain, $suffix)) {
                return true;
            }
        }

        return $this->isAllowedExampleMailboxDomain($domain);
    }

    /**
     * @return list<string>
     */
    private function shippedProductTextFiles(): array
    {
        $files = [];
        $roots = [
            $this->root . '/ap-includes',
            $this->root . '/ap-admin',
            $this->root . '/install',
            $this->root . '/bin',
            $this->root . '/ap-content/themes',
        ];
        foreach ($roots as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(
                    $dir,
                    \FilesystemIterator::SKIP_DOTS
                )
            );
            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $ext = strtolower($file->getExtension());
                if (!in_array($ext, ['php', 'css', 'js'], true)) {
                    continue;
                }
                $files[] = $file->getPathname();
            }
        }
        foreach (
            [
                'ap-cli',
                'index.php',
                'ap-config-sample.php',
                'composer.json',
                'docker-compose.yml',
                'docker/nginx.conf.example',
                'docker/apache-vhost.conf',
            ] as $rel
        ) {
            $path = $this->root . '/' . $rel;
            if (is_file($path)) {
                $files[] = $path;
            }
        }

        $files = array_values(array_unique($files));
        sort($files, SORT_STRING);

        return $files;
    }

    private function markdownH2Section(string $text, string $heading): string
    {
        $quoted = preg_quote($heading, '/');
        $matched = preg_match(
            '/(?im)^##\s+' . $quoted . '\s*$/m',
            $text,
            $hit,
            PREG_OFFSET_CAPTURE
        );
        $this->assertSame(1, $matched, "Missing ## {$heading}");
        $start = (int) $hit[0][1];
        $headingLen = strlen($hit[0][0]);
        $after = substr($text, $start + $headingLen);
        if (preg_match('/(?im)^##\s+/m', $after, $next, PREG_OFFSET_CAPTURE) === 1) {
            return substr($text, $start, $headingLen + (int) $next[0][1]);
        }

        return substr($text, $start);
    }

    private function isAllowedPublicHost(string $host): bool
    {
        if (in_array($host, self::PUBLIC_SAFE_HOSTS, true)) {
            return true;
        }
        foreach (['.example.com', '.example.net', '.example.org'] as $suffix) {
            if (str_ends_with($host, $suffix) && strlen($host) > strlen($suffix)) {
                return true;
            }
        }

        return preg_match('/^(?:[a-z0-9-]+\.)+example$/', $host) === 1;
    }
}
