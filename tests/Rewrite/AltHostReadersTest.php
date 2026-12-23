<?php

/**
 * Login, register, and constant-built content URLs follow an allowlisted host.
 *
 * Constant cases run in a separate process because PHP constants cannot be
 * redefined in the process that already loaded the suite.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Rewrite;

use AP_Alt_Host;
use AP_DB;
use AP_Media;
use AP_Migrator;
use AP_Nav_Menu;
use AP_Options;
use AP_Plugin;
use AP_Registration;
use AP_Rewrite;
use AP_Theme;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Registration::class)]
#[CoversClass(AP_Nav_Menu::class)]
#[CoversClass(AP_Theme::class)]
#[CoversClass(AP_Plugin::class)]
#[CoversClass(AP_Media::class)]
final class AltHostReadersTest extends TestCase
{
    private const STORED = 'https://example.test';

    private const ALT = 'http://a.onion';

    private const CONTENT = 'https://example.test/ap-content';

    private const OTHER_CONTENT = 'https://cdn.example/ap-content';

    /** @var list<string> */
    private const SERVER_KEYS = [
        'HTTP_HOST',
        'HTTP_X_FORWARDED_HOST',
        'HTTP_FORWARDED',
        'SERVER_NAME',
        'HTTPS',
        'REQUEST_SCHEME',
    ];

    private string $root;

    private AP_DB $db;

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/version.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';
        require_once $this->root . '/ap-includes/class-ap-options.php';
        require_once $this->root . '/ap-includes/class-ap-registration.php';
        require_once $this->root . '/ap-includes/class-ap-alt-host.php';
        require_once $this->root . '/ap-includes/class-ap-rewrite.php';
        require_once $this->root . '/ap-includes/class-ap-nav-menu.php';
        require_once $this->root . '/ap-includes/class-ap-theme.php';
        require_once $this->root . '/ap-includes/class-ap-plugin.php';
        require_once $this->root . '/ap-includes/class-ap-media.php';
        require_once $this->root . '/ap-includes/hooks.php';
        require_once $this->root . '/ap-includes/functions.php';

        $this->backupServer();

        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Alt_Host::reset();
        AP_Nav_Menu::reset();
        AP_Theme::reset();
        AP_Media::setBaseurlOverride(null);

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        $GLOBALS['apdb'] = $this->db;

        $migrator = new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath());
        $migrator->migrate();

        foreach (
            [
                'home' => self::STORED,
                'siteurl' => self::STORED,
                'alternate_hosts' => self::ALT,
                'blogname' => 'Alt Host Readers',
            ] as $name => $value
        ) {
            $this->db->insert('options', [
                'option_name' => $name,
                'option_value' => $value,
                'autoload' => 'yes',
            ]);
        }
        AP_Options::update('users_can_register', '1', $this->db);

        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Alt_Host::reset();
        AP_Theme::setActiveOverride('agora', 'agora');
        // HTTPS must not force the saved http scheme.
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $this->useHost('a.onion');
    }

    protected function tearDown(): void
    {
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Alt_Host::reset();
        AP_Nav_Menu::reset();
        AP_Theme::reset();
        AP_Media::setBaseurlOverride(null);
        $this->restoreServer();
        unset($GLOBALS['apdb']);
    }

    public function testLoginAndRegisterLinksFollowAlternateHost(): void
    {
        require_once $this->root . '/ap-content/themes/agora/functions.php';

        $before = $this->optionRows();
        $login = AP_Registration::loginActionUrl('login', [], $this->db);
        $register = AP_Registration::loginActionUrl('register', [], $this->db);

        $this->assertSame(self::ALT . '/ap-admin/login.php?action=login', $login);
        $this->assertSame(self::ALT . '/ap-admin/login.php?action=register', $register);
        $this->assertStringNotContainsString('example.test', $login);
        $this->assertStringNotContainsString('https://', $login);
        $this->assertStringNotContainsString('https://', $register);

        $guest = agora_get_guest_auth_links($this->db);
        $this->assertIsArray($guest);
        $this->assertSame($login, $guest['login_url']);
        $this->assertSame($register, $guest['register_url']);
        $this->assertTrue($guest['can_register']);
        $this->assertStringNotContainsString('example.test', (string) $guest['login_url']);
        $this->assertStringNotContainsString('example.test', (string) $guest['register_url']);

        $this->assertSame($before, $this->optionRows());
        $this->assertSame(self::STORED, $this->optionValue('home'));
        $this->assertSame(self::STORED, $this->optionValue('siteurl'));
        $this->assertSame(self::ALT, $this->optionValue('alternate_hosts'));

        $this->useHost('example.test');
        $this->assertSame(
            self::STORED . '/ap-admin/login.php?action=login',
            AP_Registration::loginActionUrl('login', [], $this->db)
        );

        $this->useHost('a.onion:80');
        $spoofed = AP_Registration::loginActionUrl('login', [], $this->db);
        $this->assertSame(self::STORED . '/ap-admin/login.php?action=login', $spoofed);
        $this->assertStringNotContainsString('a.onion', $spoofed);
    }

    public function testNavMenuLoginLinkFollowsAlternateHost(): void
    {
        $login = AP_Nav_Menu::itemUrl(['type' => 'login'], $this->db);
        $register = AP_Nav_Menu::itemUrl(['type' => 'register'], $this->db);

        $this->assertSame(self::ALT . '/ap-admin/login.php?action=login', $login);
        $this->assertSame(self::ALT . '/ap-admin/login.php?action=register', $register);
        $this->assertStringNotContainsString('example.test', $login);
        $this->assertStringNotContainsString('example.test', $register);

        $this->assertTrue(AP_Nav_Menu::saveMenu('account', 'Account', [
            ['type' => 'login', 'title' => ''],
            ['type' => 'register', 'title' => ''],
        ], $this->db));
        $html = AP_Nav_Menu::render([
            'menu' => 'account',
            'echo' => false,
        ], $this->db);

        $this->assertStringContainsString('menu-item-type-login', $html);
        $this->assertStringContainsString('menu-item-type-register', $html);
        $this->assertStringContainsString('href="' . $login . '"', $html);
        $this->assertStringContainsString('href="' . $register . '"', $html);
        $this->assertStringContainsString('>Log in<', $html);
        $this->assertStringContainsString('>Register<', $html);
        $this->assertStringNotContainsString('example.test', $html);
        $this->assertStringNotContainsString('https://', $html);
        $this->assertSame(self::STORED, $this->optionValue('home'));
        $this->assertSame(self::STORED, $this->optionValue('siteurl'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testContentUrlConstantFollowsAlternateHostWhenItNamesStoredHost(): void
    {
        $this->defineContentUrl(self::CONTENT);
        $this->useHost('a.onion');

        $base = self::ALT . '/ap-content';
        $this->assertContentReaders($base);
        $this->assertStringNotContainsString('example.test', AP_Theme::getStylesheetUri($this->db));
        $this->assertStringNotContainsString('https://', AP_Plugin::pluginsUrl($this->db));
        $this->assertSame(self::STORED, $this->optionValue('home'));
        $this->assertSame(self::STORED, $this->optionValue('siteurl'));
        $this->assertSame(self::ALT, $this->optionValue('alternate_hosts'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testContentUrlConstantOnAnotherHostIsUnchanged(): void
    {
        $this->defineContentUrl(self::OTHER_CONTENT);
        $this->useHost('a.onion');

        $this->assertContentReaders(self::OTHER_CONTENT);
        $theme = AP_Theme::getStylesheetUri($this->db);
        $this->assertStringStartsWith('https://cdn.example/', $theme);
        $this->assertStringNotContainsString('a.onion', $theme);
        $this->assertStringNotContainsString('a.onion', AP_Plugin::pluginsUrl($this->db));
        $this->assertStringNotContainsString('a.onion', content_url());
        $this->assertStringNotContainsString('a.onion', get_theme_root_uri());
        $this->assertStringNotContainsString('a.onion', AP_Media::baseurl());
        $this->assertSame(self::STORED, $this->optionValue('home'));
        $this->assertSame(self::STORED, $this->optionValue('siteurl'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUploadsUrlConstantFollowsAlternateHostWhenItNamesStoredHost(): void
    {
        $this->assertFalse(defined('AP_UPLOADS_URL'));
        define('AP_UPLOADS_URL', self::STORED . '/ap-content/uploads');
        $this->useHost('a.onion');

        $this->assertSame(self::ALT . '/ap-content/uploads', AP_Media::baseurl());
        $this->assertStringNotContainsString('example.test', AP_Media::baseurl());
        $this->assertStringNotContainsString('https://', AP_Media::baseurl());
        $this->assertSame(self::STORED, $this->optionValue('home'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testUploadsUrlConstantOnAnotherHostIsUnchanged(): void
    {
        $this->assertFalse(defined('AP_UPLOADS_URL'));
        define('AP_UPLOADS_URL', 'https://cdn.example/uploads');
        $this->useHost('a.onion');

        $this->assertSame('https://cdn.example/uploads', AP_Media::baseurl());
        $this->assertStringNotContainsString('a.onion', AP_Media::baseurl());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSiteUrlConstantFollowsAlternateHostWhenItNamesStoredHost(): void
    {
        $this->assertFalse(defined('AP_SITEURL'));
        $this->assertFalse(defined('AP_CONTENT_URL'));
        $this->assertFalse(defined('AP_UPLOADS_URL'));
        define('AP_SITEURL', self::STORED . '/community');
        $this->useHost('a.onion');

        $this->assertSame(
            self::ALT . '/community/ap-content/uploads',
            AP_Media::baseurl()
        );
        $this->assertStringNotContainsString('example.test', AP_Media::baseurl());
        $this->assertStringNotContainsString('https://', AP_Media::baseurl());
        $this->assertSame(self::STORED, $this->optionValue('siteurl'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSiteUrlConstantOnAnotherHostIsUnchanged(): void
    {
        $this->assertFalse(defined('AP_SITEURL'));
        $this->assertFalse(defined('AP_CONTENT_URL'));
        $this->assertFalse(defined('AP_UPLOADS_URL'));
        define('AP_SITEURL', 'https://cdn.example');
        $this->useHost('a.onion');

        $this->assertSame('https://cdn.example/ap-content/uploads', AP_Media::baseurl());
        $this->assertStringNotContainsString('a.onion', AP_Media::baseurl());
    }

    private function defineContentUrl(string $url): void
    {
        $this->assertFalse(defined('AP_CONTENT_URL'));
        $this->assertFalse(defined('AP_UPLOADS_URL'));
        define('AP_CONTENT_URL', $url);
        require_once $this->root . '/ap-includes/compatibility/functions-shim.php';
    }

    private function assertContentReaders(string $contentBase): void
    {
        $this->assertSame($contentBase . '/themes/agora', AP_Theme::getStylesheetUri($this->db));
        $this->assertSame($contentBase . '/plugins', AP_Plugin::pluginsUrl($this->db));
        $this->assertTrue(function_exists('content_url'));
        $this->assertTrue(function_exists('get_theme_root_uri'));
        $this->assertSame($contentBase, content_url());
        $this->assertSame(
            $contentBase . '/themes/agora/style.css',
            content_url('/themes/agora/style.css')
        );
        $this->assertSame($contentBase . '/themes', get_theme_root_uri());
        $this->assertSame($contentBase . '/uploads', AP_Media::baseurl());
    }

    private function useHost(string $host): void
    {
        $_SERVER['HTTP_HOST'] = $host;
        AP_Alt_Host::reset();
        AP_Rewrite::resetCache();
    }

    private function optionValue(string $name): string
    {
        $value = $this->db->getVar(
            'SELECT option_value FROM ' . $this->db->quoteIdentifier($this->db->table('options'))
            . ' WHERE option_name = ? LIMIT 1',
            [$name]
        );

        return is_string($value) ? $value : '';
    }

    /**
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function optionRows(): array
    {
        $table = $this->db->quoteIdentifier($this->db->table('options'));
        $rows = $this->db->getResults(
            'SELECT option_name, option_value, autoload FROM ' . $table . ' ORDER BY option_name ASC',
            [],
            PDO::FETCH_ASSOC
        );

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $out[] = [
                (string) ($row['option_name'] ?? ''),
                (string) ($row['option_value'] ?? ''),
                (string) ($row['autoload'] ?? ''),
            ];
        }

        return $out;
    }

    private function backupServer(): void
    {
        foreach (self::SERVER_KEYS as $key) {
            $this->serverBackup[$key] = $_SERVER[$key] ?? null;
        }
    }

    private function restoreServer(): void
    {
        foreach (self::SERVER_KEYS as $key) {
            if (!array_key_exists($key, $this->serverBackup) || $this->serverBackup[$key] === null) {
                unset($_SERVER[$key]);
                continue;
            }
            $_SERVER[$key] = $this->serverBackup[$key];
        }
    }
}
