<?php

/**
 * Short-link CRUD, /go/<slug> hit logging, and the shutdown-recorder skip.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Database;

use AP_Analytics;
use AP_Analytics_Links;
use AP_DB;
use AP_Migrator;
use AP_Options;
use AP_Rewrite;
use AP_Roles;
use AP_Session;
use AP_User;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Analytics_Links::class)]
#[CoversClass(AP_Analytics::class)]
final class AnalyticsShortLinksTest extends TestCase
{
    private string $root;

    private AP_DB $db;

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    /** Documentation address (TEST-NET-3). Used only to build a hash. */
    private const DOC_IP = '203.0.113.10';

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/version.php';
        require_once $this->root . '/ap-includes/hooks.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';
        require_once $this->root . '/ap-includes/class-ap-options.php';
        require_once $this->root . '/ap-includes/class-ap-user.php';
        require_once $this->root . '/ap-includes/class-ap-roles.php';
        require_once $this->root . '/ap-includes/class-ap-session.php';
        require_once $this->root . '/ap-includes/class-ap-analytics.php';
        require_once $this->root . '/ap-includes/class-ap-analytics-links.php';
        require_once $this->root . '/ap-includes/functions.php';

        if (!defined('AP_LOGGED_IN_KEY')) {
            define('AP_LOGGED_IN_KEY', 'test-logged-in-key-links');
        }
        if (!defined('AP_LOGGED_IN_SALT')) {
            define('AP_LOGGED_IN_SALT', 'test-logged-in-salt-links');
        }

        AP_Options::flushCache();
        AP_Analytics::resetRequestState();
        AP_Analytics_Links::resetRequestState();
        AP_Roles::flushCache();
        AP_Session::enableTestMode();
        AP_Session::resetCurrentUser();
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }

        $this->serverBackup = $_SERVER;

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        $GLOBALS['apdb'] = $this->db;
        $migrator = new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath());
        $migrator->migrate();

        ap_add_filter('ap_analytics_cli_context', static fn (): bool => false);
        ap_add_filter('ap_analytics_admin_context', static fn (): bool => false);
        ap_add_filter('ap_analytics_short_link_exit', static fn (): bool => false);

        $this->seedPublicGet('/');
        if (!headers_sent()) {
            http_response_code(200);
        }
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        AP_Analytics::resetRequestState();
        AP_Analytics_Links::resetRequestState();
        AP_Session::resetCurrentUser();
        AP_Session::disableTestMode();
        AP_Roles::flushCache();
        AP_Options::flushCache();
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        unset($GLOBALS['ap_query'], $GLOBALS['ap_rewrite_vars'], $GLOBALS['apdb']);
        if (!headers_sent()) {
            http_response_code(200);
        }
    }

    /**
     * @param array<string, string> $extra
     */
    private function seedPublicGet(string $uri, array $extra = []): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Test Browser)';
        $_SERVER['REMOTE_ADDR'] = self::DOC_IP;
        unset($_SERVER['HTTP_DNT'], $_SERVER['HTTP_REFERER']);
        foreach ($extra as $key => $value) {
            $_SERVER[$key] = $value;
        }
    }

    private function enableAnalytics(): void
    {
        AP_Options::update(AP_Analytics::OPTION_ENABLED, '1', $this->db);
        AP_Options::flushCache();
    }

    private function countHits(): int
    {
        return (int) $this->db->getVar(
            'SELECT COUNT(*) FROM ' . $this->db->quoteIdentifier($this->db->analytics_hits)
        );
    }

    private function follow(string $uri, string $method = 'GET'): ?string
    {
        AP_Analytics_Links::resetRequestState();
        if (!headers_sent()) {
            http_response_code(200);
        }
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;

        AP_Analytics_Links::maybeHandleRequest($this->db);

        return AP_Analytics_Links::lastLocation();
    }

    private function loginAdmin(): void
    {
        AP_Roles::ensureDefaults($this->db);
        $created = AP_User::create([
            'user_login' => 'analytics_admin',
            'user_email' => 'analytics_admin@example.com',
            'user_pass' => 'Password123!',
            'display_name' => 'Analytics Admin',
            'role' => 'administrator',
        ], $this->db);
        $this->assertTrue($created['ok'] ?? false, implode('; ', $created['errors'] ?? ['create failed']));
        $user = $created['user'] ?? null;
        $this->assertInstanceOf(AP_User::class, $user);
        $this->assertTrue(AP_Session::setAuthCookie($user->ID, false, $this->db, $user));
        $this->assertTrue(ap_current_user_can('manage_options', null, $this->db));
    }

    public function testSaveLinkValidatesSlugAndDestination(): void
    {
        $badSlug = AP_Analytics_Links::saveLink([
            'slug' => 'Bad Slug',
            'destination' => '/offer',
        ], $this->db);
        $this->assertFalse($badSlug['ok']);
        $this->assertSame('', $badSlug['slug']);
        $this->assertNotSame('', $badSlug['error']);

        foreach (['javascript:alert(1)', '//news.example/x', 'offer', 'http://', 'data:text/html,hi'] as $dest) {
            $rejected = AP_Analytics_Links::saveLink([
                'slug' => 'classifieds',
                'destination' => $dest,
            ], $this->db);
            $this->assertFalse($rejected['ok'], 'Expected reject for ' . $dest);
        }

        $tooLong = AP_Analytics_Links::saveLink([
            'slug' => str_repeat('a', 65),
            'destination' => '/offer',
        ], $this->db);
        $this->assertFalse($tooLong['ok']);
        $this->assertSame([], AP_Analytics_Links::listLinks($this->db));

        $saved = AP_Analytics_Links::saveLink([
            'slug' => '  Spring_Sale  ',
            'destination' => '/offer',
            'utm_source' => '  <b>Classifieds</b>  ',
            'utm_medium' => 'Social',
            'utm_campaign' => 'Spring',
            'utm_content' => 'Banner_A',
        ], $this->db);
        $this->assertTrue($saved['ok'], $saved['error']);
        $this->assertSame('spring_sale', $saved['slug']);
        $this->assertGreaterThan(0, $saved['link_id']);

        $link = AP_Analytics_Links::getBySlug('Spring_Sale', $this->db);
        $this->assertNotNull($link);
        $this->assertSame($saved['link_id'], $link['link_id']);
        $this->assertSame('spring_sale', $link['slug']);
        $this->assertSame('/offer', $link['destination']);
        $this->assertSame('classifieds', $link['utm_source']);
        $this->assertSame('social', $link['utm_medium']);
        $this->assertSame('spring', $link['utm_campaign']);
        $this->assertSame('banner_a', $link['utm_content']);
        $this->assertSame(1, $link['is_active']);

        $external = AP_Analytics_Links::saveLink([
            'slug' => 'press',
            'destination' => 'https://news.example/story',
        ], $this->db);
        $this->assertTrue($external['ok'], $external['error']);

        $updated = AP_Analytics_Links::saveLink([
            'slug' => 'spring_sale',
            'destination' => 'https://example.com/offer',
            'is_active' => 0,
        ], $this->db);
        $this->assertTrue($updated['ok'], $updated['error']);
        $this->assertSame($saved['link_id'], $updated['link_id']);
        $inactive = AP_Analytics_Links::getBySlug('spring_sale', $this->db);
        $this->assertNotNull($inactive);
        $this->assertSame('https://example.com/offer', $inactive['destination']);
        $this->assertSame(0, $inactive['is_active']);
        $this->assertSame('classifieds', $inactive['utm_source']);

        $listed = AP_Analytics_Links::listLinks($this->db);
        $this->assertCount(2, $listed);
        $this->assertSame('press', $listed[0]['slug']);
        $this->assertSame('spring_sale', $listed[1]['slug']);

        $this->assertTrue(AP_Analytics_Links::deleteLink('press', $this->db));
        $this->assertNull(AP_Analytics_Links::getBySlug('press', $this->db));
        $this->assertFalse(AP_Analytics_Links::deleteLink('press', $this->db));
        $this->assertFalse(AP_Analytics_Links::deleteLink('not a slug', $this->db));
        $this->assertCount(1, AP_Analytics_Links::listLinks($this->db));
    }

    public function testShortLinkLogsHitAndRedirectsToCleanDestination(): void
    {
        $this->enableAnalytics();
        AP_Options::update('home', 'https://www.example.com/blog', $this->db);
        AP_Options::flushCache();
        // AP_Rewrite keeps a process-wide copy of `home`. Drop it after this write.
        if (class_exists('AP_Rewrite', false)) {
            AP_Rewrite::resetCache();
        }

        $saved = AP_Analytics_Links::saveLink([
            'slug' => 'classifieds',
            'destination' => 'https://www.example.com/blog/offer',
            'utm_source' => 'newsletter',
            'utm_medium' => 'email',
            'utm_campaign' => 'spring',
            'utm_content' => 'banner_a',
        ], $this->db);
        $this->assertTrue($saved['ok'], $saved['error']);

        $this->seedPublicGet(
            '/blog/go/classifieds?utm_source=Social&utm_term=Used+Truck',
            ['HTTP_REFERER' => 'https://www.news.example/story']
        );

        $location = $this->follow('/blog/go/classifieds?utm_source=Social&utm_term=Used+Truck');
        $this->assertSame('https://www.example.com/blog/offer', $location);
        $this->assertStringNotContainsString('utm_', (string) $location);
        if (!headers_sent()) {
            $this->assertSame(302, http_response_code());
        }

        $this->assertSame(1, $this->countHits());
        $row = $this->db->getRow(
            'SELECT path, object_id, status_code, go_slug, utm_source, utm_medium,'
            . ' utm_campaign, utm_content, utm_term, referrer_host, visitor_hash, referrer'
            . ' FROM ' . $this->db->quoteIdentifier($this->db->analytics_hits)
        );
        $this->assertNotNull($row);
        $this->assertSame('/offer', $row->path);
        $this->assertSame(0, (int) $row->object_id);
        $this->assertSame(302, (int) $row->status_code);
        $this->assertSame('classifieds', $row->go_slug);
        $this->assertSame('social', $row->utm_source);
        $this->assertSame('email', $row->utm_medium);
        $this->assertSame('spring', $row->utm_campaign);
        $this->assertSame('banner_a', $row->utm_content);
        $this->assertSame('used truck', $row->utm_term);
        $this->assertSame('news.example', $row->referrer_host);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $row->visitor_hash);
        $this->assertStringNotContainsString(self::DOC_IP, (string) $row->visitor_hash);
        $this->assertStringNotContainsString(self::DOC_IP, (string) $row->referrer);
        $this->assertSame(
            AP_Analytics::visitorHash(self::DOC_IP, 'Mozilla/5.0 (Test Browser)', date('Y-m-d')),
            $row->visitor_hash
        );

        // A second shutdown pass must not add another row for /go/.
        $this->assertSame(0, AP_Analytics::maybeRecordCurrentRequest($this->db));
        $this->assertSame(1, $this->countHits());

        // Collection off: still redirect, do not add a hit.
        AP_Options::update(AP_Analytics::OPTION_ENABLED, '0', $this->db);
        AP_Options::flushCache();
        AP_Analytics::resetRequestState();
        $this->seedPublicGet('/blog/go/classifieds');
        $this->assertSame(
            'https://www.example.com/blog/offer',
            $this->follow('/blog/go/classifieds')
        );
        $this->assertSame(1, $this->countHits());

        // Off-site destination keeps its own path and the original URL.
        AP_Options::update(AP_Analytics::OPTION_ENABLED, '1', $this->db);
        AP_Options::flushCache();
        $press = AP_Analytics_Links::saveLink([
            'slug' => 'press',
            'destination' => 'https://news.example/story?ref=1',
            'utm_source' => 'newsletter',
        ], $this->db);
        $this->assertTrue($press['ok'], $press['error']);
        AP_Analytics::resetRequestState();
        $this->seedPublicGet('/blog/go/press');
        $this->assertSame(
            'https://news.example/story?ref=1',
            $this->follow('/blog/go/press')
        );
        $offsite = $this->db->getRow(
            'SELECT path, go_slug, utm_source FROM '
            . $this->db->quoteIdentifier($this->db->analytics_hits)
            . ' WHERE go_slug = ?',
            ['press']
        );
        $this->assertNotNull($offsite);
        $this->assertSame('/story', $offsite->path);
        $this->assertSame('newsletter', $offsite->utm_source);
        $this->assertSame(2, $this->countHits());
    }

    public function testUnknownSlugIsNotRedirected(): void
    {
        $this->enableAnalytics();
        $saved = AP_Analytics_Links::saveLink([
            'slug' => 'classifieds',
            'destination' => '/offer',
            'is_active' => 0,
        ], $this->db);
        $this->assertTrue($saved['ok'], $saved['error']);

        $this->seedPublicGet('/go/missing');
        $this->assertNull($this->follow('/go/missing'));
        $this->assertSame(0, $this->countHits());

        $this->seedPublicGet('/go/classifieds');
        $this->assertNull($this->follow('/go/classifieds'));
        $this->assertSame(0, $this->countHits());

        AP_Analytics_Links::saveLink([
            'slug' => 'classifieds',
            'destination' => '/offer',
            'is_active' => 1,
        ], $this->db);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/go/classifieds';
        $this->assertNull($this->follow('/go/classifieds', 'POST'));
        $this->assertSame(0, $this->countHits());

        $this->assertSame(0, AP_Analytics::maybeRecordCurrentRequest($this->db));
        $this->assertSame(0, $this->countHits());
    }

    public function testBotAndAdminVisitsRedirectWithoutCounting(): void
    {
        $this->enableAnalytics();
        $saved = AP_Analytics_Links::saveLink([
            'slug' => 'classifieds',
            'destination' => '/offer',
            'utm_source' => 'newsletter',
        ], $this->db);
        $this->assertTrue($saved['ok'], $saved['error']);

        $this->seedPublicGet('/go/classifieds', [
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)',
        ]);
        $this->assertSame('/offer', $this->follow('/go/classifieds'));
        $this->assertSame(0, $this->countHits());
        AP_Analytics::resetRequestState();
        $this->assertSame(0, AP_Analytics::maybeRecordCurrentRequest($this->db));
        $this->assertSame(0, $this->countHits());

        $this->seedPublicGet('/go/classifieds', ['HTTP_DNT' => '1']);
        $this->assertSame('/offer', $this->follow('/go/classifieds'));
        $this->assertSame(0, $this->countHits());

        $this->seedPublicGet('/go/classifieds');
        $this->assertSame('/offer', $this->follow('/go/classifieds', 'HEAD'));
        $this->assertSame(0, $this->countHits());

        $this->loginAdmin();
        $this->seedPublicGet('/go/classifieds');
        $this->assertSame('/offer', $this->follow('/go/classifieds'));
        $this->assertSame(0, $this->countHits());
        AP_Analytics::resetRequestState();
        $this->assertSame(0, AP_Analytics::maybeRecordCurrentRequest($this->db));
        $this->assertSame(0, $this->countHits());
    }

    public function testShutdownRecorderSkipsGoPaths(): void
    {
        $this->enableAnalytics();

        $this->seedPublicGet('/about');
        $this->assertTrue(AP_Analytics::shouldRecordRequest($this->db));

        foreach (['/go/classifieds', '/go/classifieds?utm_source=social'] as $uri) {
            AP_Analytics::resetRequestState();
            $this->seedPublicGet($uri);
            $this->assertFalse(
                AP_Analytics::shouldRecordRequest($this->db),
                'Expected skip for ' . $uri
            );
            $this->assertSame(0, AP_Analytics::maybeRecordCurrentRequest($this->db));
        }
        $this->assertSame(0, $this->countHits());

        // /go without a slug is not a short-link prefix after normalization.
        AP_Analytics::resetRequestState();
        $this->seedPublicGet('/go');
        $this->assertTrue(AP_Analytics::shouldRecordRequest($this->db));

        AP_Analytics::resetRequestState();
        $this->seedPublicGet('/about');
        $id = AP_Analytics::maybeRecordCurrentRequest($this->db);
        $this->assertGreaterThan(0, $id);
        $this->assertSame(1, $this->countHits());
    }
}
