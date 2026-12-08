<?php

/**
 * REST routes fail closed when permission_callback is missing or not callable.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Rest;

use AP_DB;
use AP_Migrator;
use AP_Options;
use AP_Post;
use AP_Rest;
use AP_Rewrite;
use AP_Roles;
use AP_Taxonomy;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Rest::class)]
final class RestPermissionCallbackTest extends TestCase
{
    private AP_DB $db;

    private bool $routeRan = false;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/ap-includes/version.php';
        require_once $root . '/ap-includes/hooks.php';
        require_once $root . '/ap-includes/class-ap-db.php';
        require_once $root . '/ap-includes/class-ap-migrator.php';
        require_once $root . '/ap-includes/class-ap-options.php';
        require_once $root . '/ap-includes/class-ap-user.php';
        require_once $root . '/ap-includes/class-ap-roles.php';
        require_once $root . '/ap-includes/class-ap-post.php';
        require_once $root . '/ap-includes/class-ap-taxonomy.php';
        require_once $root . '/ap-includes/class-ap-comment.php';
        require_once $root . '/ap-includes/class-ap-rewrite.php';
        require_once $root . '/ap-includes/class-ap-nonce.php';
        require_once $root . '/ap-includes/class-ap-formatting.php';
        require_once $root . '/ap-includes/class-ap-rest.php';
        require_once $root . '/ap-includes/functions.php';

        AP_Rest::reset();
        AP_Post::resetRegistry();
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Roles::flushCache();
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');

        $migrator = new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath());
        $migrator->migrate();
        AP_Post::ensureBuiltins();
        AP_Taxonomy::ensureBuiltins();
        AP_Roles::ensureDefaults($this->db);

        $this->seedOption('blogname', 'REST Test Site');
        $this->seedOption('blogdescription', 'Unit tests for the REST API');
        $this->seedOption('home', 'https://example.test');
        $this->seedOption('siteurl', 'https://example.test');
        $this->seedOption('permalink_structure', '');
        $this->seedOption('rest_api_enabled', '1');
        $this->seedOption('ap_module_blog', '1');
        $this->seedOption('ap_module_static_pages', '1');
        $this->seedOption('ap_module_forum', '0');

        if (!defined('AP_AUTH_KEY')) {
            define('AP_AUTH_KEY', 'rest-perm-auth-key');
        }
        if (!defined('AP_AUTH_SALT')) {
            define('AP_AUTH_SALT', 'rest-perm-auth-salt');
        }
        if (!defined('AP_NONCE_KEY')) {
            define('AP_NONCE_KEY', 'rest-perm-nonce-key');
        }
        if (!defined('AP_NONCE_SALT')) {
            define('AP_NONCE_SALT', 'rest-perm-nonce-salt');
        }
        if (!defined('AP_LOGGED_IN_KEY')) {
            define('AP_LOGGED_IN_KEY', 'rest-perm-logged-in-key');
        }
        if (!defined('AP_LOGGED_IN_SALT')) {
            define('AP_LOGGED_IN_SALT', 'rest-perm-logged-in-salt');
        }

        $GLOBALS['apdb'] = $this->db;
        $this->routeRan = false;
    }

    protected function tearDown(): void
    {
        AP_Rest::reset();
        AP_Post::resetRegistry();
        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Roles::flushCache();
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        unset($GLOBALS['apdb']);
    }

    public function testMissingPermissionCallbackIsRefused(): void
    {
        $this->registerPluginRoute('/missing', null, true);

        $response = $this->dispatch('GET', '/plugin-test/v1/missing');

        $this->assertRefused($response);
    }

    public function testUncallablePermissionCallbackIsRefused(): void
    {
        $this->registerPluginRoute('/return-true', '__return_true');
        $this->assertRefused($this->dispatch('GET', '/plugin-test/v1/return-true'));

        $this->routeRan = false;
        $this->registerPluginRoute('/private-method', [self::class, 'privatePermission']);
        $this->assertRefused($this->dispatch('GET', '/plugin-test/v1/private-method'));
    }

    public function testPermissionCallbackReturningFalseIsForbidden(): void
    {
        $this->registerPluginRoute('/denied', static fn (): false => false);

        $response = $this->dispatch('GET', '/plugin-test/v1/denied');

        $this->assertSame(403, $response['status']);
        $this->assertSame('rest_forbidden', $response['data']['code']);
        $this->assertFalse($this->routeRan);
    }

    public function testPermissionCallbackReturningTrueAllows(): void
    {
        $this->registerPluginRoute('/open', static fn (): true => true);

        $response = $this->dispatch('GET', '/plugin-test/v1/open');

        $this->assertSame(200, $response['status']);
        $this->assertTrue($response['data']['ok']);
        $this->assertTrue($this->routeRan);
    }

    public function testRefusedRouteLogsTheRouteName(): void
    {
        $this->registerPluginRoute('/names/(?P<slug>[A-Za-z0-9-]+)', '__return_true');
        $refusedLog = $this->withErrorLog(function (): void {
            $response = $this->dispatch('GET', '/plugin-test/v1/names/secret-segment');
            $this->assertRefused($response);
        });

        $pattern = '/plugin-test/v1/names/(?P<slug>[A-Za-z0-9-]+)';
        $line = 'AgoraPress REST: route GET ' . $pattern
            . ' has no callable permission_callback; request refused (500).';
        $this->assertStringContainsString('plugin-test/v1', $refusedLog);
        $this->assertStringContainsString($pattern, $refusedLog);
        $this->assertStringContainsString(
            'has no callable permission_callback; request refused (500).',
            $refusedLog
        );
        $this->assertStringContainsString($line, $refusedLog);
        $this->assertStringNotContainsString('secret-segment', $refusedLog);

        $this->routeRan = false;
        $this->registerPluginRoute('/listed', static fn (): true => true);
        $allowedLog = $this->withErrorLog(function (): void {
            $response = $this->dispatch('GET', '/plugin-test/v1/listed');
            $this->assertSame(200, $response['status']);
            $this->assertTrue($this->routeRan);
        });
        $this->assertStringNotContainsString('has no callable permission_callback', $allowedLog);
    }

    public function testCorePublicRouteStillWorks(): void
    {
        $response = $this->dispatch('GET', '/ap/v1/posts');

        $this->assertSame(200, $response['status']);
        $this->assertIsArray($response['data']);
    }

    /**
     * @param array{status: int, data: mixed, headers: array<string, string>} $response
     */
    private function assertRefused(array $response): void
    {
        $this->assertSame(500, $response['status']);
        $this->assertIsArray($response['data']);
        $this->assertSame('rest_invalid_permission_callback', $response['data']['code']);
        $this->assertSame(
            'The permission check for this route is missing or invalid.',
            $response['data']['message']
        );
        $this->assertFalse($this->routeRan);
    }

    /**
     * @param mixed $permission
     */
    private function registerPluginRoute(string $route, mixed $permission, bool $omitPermission = false): void
    {
        $args = [
            'methods' => 'GET',
            'callback' => function (): array {
                $this->routeRan = true;

                return ['status' => 200, 'data' => ['ok' => true]];
            },
        ];
        if (!$omitPermission) {
            $args['permission_callback'] = $permission;
        }

        AP_Rest::registerRoute('plugin-test/v1', $route, $args);
    }

    /**
     * @param callable(): void $run
     */
    private function withErrorLog(callable $run): string
    {
        $logFile = tempnam(sys_get_temp_dir(), 'ap-rest-perm-');
        $this->assertIsString($logFile);
        $previous = ini_set('error_log', $logFile);
        $logged = '';
        try {
            $run();
        } finally {
            if ($previous !== false) {
                ini_set('error_log', (string) $previous);
            }
            if (is_file($logFile)) {
                $logged = (string) file_get_contents($logFile);
                unlink($logFile);
            }
        }

        return $logged;
    }

    private function seedOption(string $name, string $value): void
    {
        $existing = $this->db->getVar(
            'SELECT option_id FROM ' . $this->db->quoteIdentifier($this->db->table('options'))
            . ' WHERE option_name = ? LIMIT 1',
            [$name]
        );
        if ($existing !== null && (int) $existing > 0) {
            $this->db->update(
                'options',
                ['option_value' => $value],
                ['option_name' => $name]
            );
        } else {
            $this->db->insert('options', [
                'option_name' => $name,
                'option_value' => $value,
                'autoload' => 'yes',
            ]);
        }
        AP_Options::flushCache();
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array{status: int, data: mixed, headers: array<string, string>}
     */
    private function dispatch(string $method, string $route, array $extra = []): array
    {
        return AP_Rest::dispatch(array_merge([
            'method' => $method,
            'route' => $route,
        ], $extra), $this->db);
    }

    /**
     * Private methods are not callable from AP_Rest, so this must be refused.
     */
    private static function privatePermission(): bool
    {
        return true;
    }
}
