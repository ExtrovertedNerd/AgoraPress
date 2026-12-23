<?php

/**
 * Regression tests for core UI and hardening fixes:
 * symlinked theme aliases, comment author URL schemes, nonce field ids,
 * Quick Draft ids, login link wrapping, login menu label, archive headings,
 * admin 404 styling, bootstrap dark-mode order, installer DB placeholder.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Integration;

use AP_Comment;
use AP_DB;
use AP_Migrator;
use AP_Nonce;
use AP_Post;
use AP_Theme;
use PDO;
use PHPUnit\Framework\TestCase;

final class CoreBugfixRegressionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        foreach (
            [
            'version', 'class-ap-db', 'class-ap-migrator', 'class-ap-post', 'class-ap-comment',
            'class-ap-formatting', 'class-ap-nonce', 'class-ap-theme', 'bootstrap', 'functions',
            ] as $f
        ) {
            $p = $this->root . '/ap-includes/' . $f . '.php';
            if (is_file($p)) {
                require_once $p;
            }
        }
    }

    private function db(): AP_DB
    {
        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
        ]);
        $db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        (new AP_Migrator($db, AP_Migrator::defaultMigrationsPath()))->migrate();
        AP_Post::ensureBuiltins();

        return $db;
    }

    public function testSymlinkedThemeAliasIsListedOnce(): void
    {
        $dir = sys_get_temp_dir() . '/ap-theme-alias-' . bin2hex(random_bytes(4));
        mkdir($dir . '/agency-pillar', 0700, true);
        mkdir($dir . '/plain', 0700, true);
        file_put_contents($dir . '/agency-pillar/style.css', "/*\nTheme Name: Agency Pillar\nVersion: 1.0\n*/\n");
        file_put_contents($dir . '/plain/style.css', "/*\nTheme Name: Plain\n*/\n");
        file_put_contents($dir . '/agency-pillar/index.php', '');
        file_put_contents($dir . '/plain/index.php', '');
        symlink('agency-pillar', $dir . '/agency_pillar');

        AP_Theme::setThemesRootOverride($dir);
        try {
            $slugs = array_keys(AP_Theme::listThemes());
        } finally {
            AP_Theme::setThemesRootOverride(null);
            unlink($dir . '/agency_pillar');
            foreach (['agency-pillar', 'plain'] as $d) {
                @unlink($dir . '/' . $d . '/style.css');
                @unlink($dir . '/' . $d . '/index.php');
                @rmdir($dir . '/' . $d);
            }
            @rmdir($dir);
        }

        $this->assertContains('agency-pillar', $slugs);
        $this->assertContains('plain', $slugs);
        $this->assertNotContains('agency_pillar', $slugs);
    }

    public function testCommentAuthorUrlDropsUnsafeSchemesOnInsertAndUpdate(): void
    {
        $db = $this->db();
        $postId = AP_Post::insert([
            'post_title' => 'Commented',
            'post_status' => 'publish',
            'post_type' => 'post',
        ], $db);

        $bad = AP_Comment::insert([
            'comment_post_ID' => $postId,
            'comment_author' => 'Guest',
            'comment_content' => 'Hi',
            'comment_author_url' => 'javascript:alert(1)',
            'comment_approved' => '1',
        ], $db);
        $this->assertGreaterThan(0, $bad);
        $this->assertSame('', AP_Comment::get($bad, $db)?->comment_author_url);

        $good = AP_Comment::insert([
            'comment_post_ID' => $postId,
            'comment_author' => 'Guest',
            'comment_content' => 'Hi',
            'comment_author_url' => 'https://example.test/me',
            'comment_approved' => '1',
        ], $db);
        $this->assertSame('https://example.test/me', AP_Comment::get($good, $db)?->comment_author_url);

        AP_Comment::update($good, ['comment_author_url' => 'data:text/html,x'], $db);
        $this->assertSame('', AP_Comment::get($good, $db)?->comment_author_url);

        $this->assertSame('', AP_Comment::sanitizeAuthorUrl('JaVaScRiPt:alert(1)'));
        $this->assertSame('http://example.test/', AP_Comment::sanitizeAuthorUrl('http://example.test/'));
    }

    public function testNonceFieldHasNoIdAttribute(): void
    {
        if (!defined('AP_NONCE_KEY')) {
            define('AP_NONCE_KEY', 'test-nonce-key-' . str_repeat('n', 32));
        }
        if (!defined('AP_NONCE_SALT')) {
            define('AP_NONCE_SALT', 'test-nonce-salt-' . str_repeat('s', 32));
        }
        $html = AP_Nonce::field('some-action', '_ap_nonce', false, 0);
        $this->assertStringContainsString('name="_ap_nonce"', $html);
        $this->assertStringNotContainsString('id=', $html);
    }

    public function testQuickDraftHeadingAndInputIdsDiffer(): void
    {
        $src = (string) file_get_contents($this->root . '/ap-admin/index.php');
        $this->assertSame(1, substr_count($src, 'id="ap-quick-draft-title"'));
        $this->assertStringContainsString('<label for="ap-quick-draft-title">Title</label>', $src);
        $this->assertStringContainsString('aria-labelledby="ap-quick-draft-heading"', $src);
    }

    public function testLoginResendLinkDoesNotWrap(): void
    {
        $src = (string) file_get_contents($this->root . '/ap-admin/login.php');
        $this->assertSame(2, substr_count($src, 'class="ap-login-nowrap"'));
        $css = (string) file_get_contents($this->root . '/ap-admin/css/admin.css');
        $this->assertMatchesRegularExpression('/\.ap-login-nowrap\s*\{\s*white-space:\s*nowrap;/', $css);
    }

    public function testArchiveHeadingResolvesTermNameFromId(): void
    {
        $src = (string) file_get_contents($this->root . '/ap-content/themes/agora/archive.php');
        $this->assertStringContainsString("\$q->get('cat', 0)", $src);
        $this->assertStringContainsString('getTermBySlug', $src);
    }

    public function testAdminNotFoundPageIsStyledAndStillEscapes(): void
    {
        require_once $this->root . '/ap-admin/includes/class-ap-admin.php';
        $html = \AP_Admin::notFoundHtml('<b>x</b>');
        $this->assertStringContainsString('<style>', $html);
        $this->assertStringContainsString('prefers-color-scheme:dark', $html);
        $this->assertStringContainsString('Back to dashboard', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
    }

    /**
     * @return array{string, string} style blocks of not-installed and unsupported-php pages
     */
    private function bootstrapStyles(): array
    {
        $a = ap_get_not_installed_html();
        $b = ap_get_php_unsupported_html('8.2', '7.4');
        $pick = static function (string $html): string {
            preg_match('#<style>(.*?)</style>#s', $html, $m);

            return (string) ($m[1] ?? '');
        };

        return [$pick($a), $pick($b)];
    }

    public function testBootstrapDarkRulesComeAfterLightRules(): void
    {
        foreach ($this->bootstrapStyles() as $style) {
            $dark = strpos($style, '@media (prefers-color-scheme: dark)');
            $this->assertNotFalse($dark);
            $this->assertSame(1, substr_count($style, '@media (prefers-color-scheme: dark)'));
            $lastLightMain = strrpos(substr($style, 0, $dark), 'background: #fff;');
            $this->assertNotFalse($lastLightMain);
            $this->assertGreaterThan($lastLightMain, $dark);
            $this->assertGreaterThan(strrpos(substr($style, 0, $dark), 'background: #eef0f3;'), $dark);
            $this->assertStringContainsString('main { background: #1c1f28;', $style);
        }
    }

    public function testInstallerDatabaseNamePlaceholderFollowsDriver(): void
    {
        $src = (string) file_get_contents($this->root . '/install/index.php');
        $this->assertStringNotContainsString('placeholder="{$sqliteDefault}"', $src);
        $this->assertStringContainsString('placeholder="{$namePlaceholder}"', $src);
        $this->assertStringContainsString(
            "\$namePlaceholder = \$driverRaw === 'sqlite' ? \$sqliteDefault : 'agorapress';",
            $src
        );
    }
}
