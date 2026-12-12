<?php

/**
 * Tests for AP_Alt_Host request-time resolution.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Rewrite;

use AP_Alt_Host;
use AP_DB;
use AP_Migrator;
use AP_Rewrite;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(AP_Alt_Host::class)]
final class AltHostResolverTest extends TestCase
{
    private const STORED = 'https://example.test';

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
        require_once $this->root . '/ap-includes/class-ap-alt-host.php';
        require_once $this->root . '/ap-includes/class-ap-rewrite.php';

        $this->backupServer();

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        $GLOBALS['apdb'] = $this->db;

        $migrator = new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath());
        $migrator->migrate();

        $this->db->insert('options', [
            'option_name' => 'home',
            'option_value' => self::STORED,
            'autoload' => 'yes',
        ]);
        $this->db->insert('options', [
            'option_name' => 'siteurl',
            'option_value' => self::STORED,
            'autoload' => 'yes',
        ]);

        AP_Alt_Host::reset();
        AP_Rewrite::resetCache();
    }

    protected function tearDown(): void
    {
        AP_Alt_Host::reset();
        AP_Rewrite::resetCache();
        $this->restoreServer();
        unset($GLOBALS['apdb']);
    }

    public function testExactHostMapsToEntry(): void
    {
        $this->storeAlternateHosts("http://a.onion\nhttps://secure.example");
        $_SERVER['HTTP_HOST'] = 'a.onion';

        $this->assertSame(
            [
                ['key' => 'a.onion', 'scheme' => 'http', 'target' => 'a.onion'],
                ['key' => 'secure.example', 'scheme' => 'https', 'target' => 'secure.example'],
            ],
            AP_Alt_Host::parse("http://a.onion\nhttps://secure.example\nnot a host\n")
        );

        $this->assertSame(
            ['key' => 'a.onion', 'scheme' => 'http', 'target' => 'a.onion'],
            AP_Alt_Host::match($this->db)
        );
        $this->assertTrue(AP_Alt_Host::active($this->db));
        $this->assertSame('http://a.onion', AP_Alt_Host::applyToBase(self::STORED, $this->db));
        $this->assertSame(
            'http://a.onion/ap-content/themes/agora',
            AP_Alt_Host::applyToUrl(self::STORED . '/ap-content/themes/agora', $this->db)
        );
        $this->assertSame(
            'https://cdn.example/file.css',
            AP_Alt_Host::applyToUrl('https://cdn.example/file.css', $this->db)
        );

        $_SERVER['HTTP_HOST'] = 'A.ONION';
        AP_Alt_Host::reset();
        $this->assertSame('a.onion', AP_Alt_Host::requestHost());
        $this->assertSame('http://a.onion', AP_Alt_Host::applyToBase(self::STORED, $this->db));

        $_SERVER['HTTP_HOST'] = 'secure.example';
        AP_Alt_Host::reset();
        $this->assertSame('https://secure.example', AP_Alt_Host::applyToBase(self::STORED, $this->db));

        $_SERVER['HTTP_HOST'] = 'a.onion';
        AP_Alt_Host::reset();
        $this->assertSame('http://a.onion', AP_Alt_Host::applyToBase(self::STORED, $this->db));
        $this->db->update(
            'options',
            ['option_value' => 'http://other.onion'],
            ['option_name' => 'alternate_hosts']
        );
        $this->assertSame(
            'http://a.onion',
            AP_Alt_Host::applyToBase(self::STORED, $this->db),
            'A saved-list change stays cached until resetCache().'
        );

        AP_Rewrite::resetCache();
        $_SERVER['HTTP_HOST'] = 'other.onion';
        $this->assertSame('http://other.onion', AP_Alt_Host::applyToBase(self::STORED, $this->db));
    }

    public function testAliasMapsToTarget(): void
    {
        $this->storeAlternateHosts('blindvault-i2p.local=http://x.b32.i2p');
        $_SERVER['HTTP_HOST'] = 'blindvault-i2p.local';

        $this->assertSame(
            'blindvault-i2p.local=http://x.b32.i2p',
            AP_Alt_Host::sanitizeList("BlindVault-I2P.Local=HTTP://X.B32.I2P\n")
        );
        $this->assertSame(
            ['key' => 'blindvault-i2p.local', 'scheme' => 'http', 'target' => 'x.b32.i2p'],
            AP_Alt_Host::match($this->db)
        );

        $result = AP_Alt_Host::applyToBase(self::STORED, $this->db);
        $this->assertSame('http://x.b32.i2p', $result);
        $this->assertStringNotContainsString('blindvault-i2p.local', $result);
        $this->assertSame($result, AP_Alt_Host::applyToBase($result, $this->db));
    }

    public function testNoMatchFallsBackToStored(): void
    {
        $this->storeAlternateHosts('http://a.onion');
        $_SERVER['HTTP_HOST'] = 'www.example.com';
        $stored = self::STORED . '/kept';

        $this->assertNull(AP_Alt_Host::match($this->db));
        $this->assertFalse(AP_Alt_Host::active($this->db));
        $this->assertSame($stored, AP_Alt_Host::applyToBase($stored, $this->db));
        $this->assertSame($stored, AP_Alt_Host::applyToUrl($stored, $this->db));
    }

    #[DataProvider('spoofedHostProvider')]
    public function testSpoofedHostFallsBackToStored(string $host): void
    {
        $this->storeAlternateHosts('http://a.onion');
        $_SERVER['HTTP_HOST'] = $host;
        $stored = self::STORED . '/kept';

        $result = AP_Alt_Host::applyToBase($stored, $this->db);

        $this->assertSame($stored, $result);
        $this->assertNull(AP_Alt_Host::match($this->db));
        $this->assertFalse(AP_Alt_Host::active($this->db));
        $this->assertNotSame('a.onion', AP_Alt_Host::requestHost());
        if ($host !== '' && !str_contains($stored, $host)) {
            $this->assertStringNotContainsString($host, $result);
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function spoofedHostProvider(): array
    {
        return [
            'unlisted name' => ['other.example'],
            'name with a port' => ['a.onion:80'],
            'empty Host' => [''],
            'over-long Host' => [
                str_repeat('a', 63) . '.' . str_repeat('b', 63) . '.'
                . str_repeat('c', 63) . '.' . str_repeat('d', 62),
            ],
            'control characters in Host' => ["a.onion\x00"],
            'host that only ends with a listed host' => ['evil.a.onion'],
            'mixed-case unlisted name' => ['Not-Listed.Example'],
            'trailing-dot Host' => ['a.onion.'],
            'Host containing a comma' => ['a.onion,b.onion'],
        ];
    }

    public function testForwardedHostIsIgnored(): void
    {
        $this->storeAlternateHosts('http://a.onion');
        $_SERVER['HTTP_HOST'] = 'example.test';
        $_SERVER['HTTP_X_FORWARDED_HOST'] = 'a.onion';
        $_SERVER['HTTP_FORWARDED'] = 'host=a.onion';
        $_SERVER['SERVER_NAME'] = 'a.onion';

        $this->assertSame('example.test', AP_Alt_Host::requestHost());
        $this->assertNull(AP_Alt_Host::match($this->db));
        $this->assertFalse(AP_Alt_Host::active($this->db));
        $this->assertSame(self::STORED, AP_Alt_Host::applyToBase(self::STORED, $this->db));
        $this->assertStringNotContainsString('a.onion', AP_Alt_Host::applyToBase(self::STORED, $this->db));
    }

    public function testResultComesFromSavedEntryNotRequest(): void
    {
        $this->storeAlternateHosts('notes.example=http://a.onion');
        $_SERVER['HTTP_HOST'] = 'notes.example';
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $stored = self::STORED . '/blog';

        $result = AP_Alt_Host::applyToBase($stored, $this->db);

        $this->assertSame('http://a.onion/blog', $result);
        $this->assertStringNotContainsString('notes.example', $result);
        $this->assertStringStartsWith('http://', $result);
        $this->assertSame(
            ['key' => 'notes.example', 'scheme' => 'http', 'target' => 'a.onion'],
            AP_Alt_Host::match($this->db)
        );
    }

    public function testApplyToBaseKeepsStoredPathAndIsIdempotent(): void
    {
        $this->storeAlternateHosts('http://a.onion');
        $_SERVER['HTTP_HOST'] = 'a.onion';
        $stored = self::STORED . '/forum/board';

        $once = AP_Alt_Host::applyToBase($stored, $this->db);
        $this->assertSame('http://a.onion/forum/board', $once);
        $this->assertSame($once, AP_Alt_Host::applyToBase($once, $this->db));
        $this->assertSame($once, AP_Alt_Host::applyToBase($once, $this->db));

        $withSlash = AP_Alt_Host::applyToBase(self::STORED . '/agora/', $this->db);
        $this->assertSame('http://a.onion/agora/', $withSlash);
        $this->assertSame($withSlash, AP_Alt_Host::applyToBase($withSlash, $this->db));

        $this->assertSame('/forum/board', AP_Alt_Host::applyToBase('/forum/board', $this->db));
        $this->assertSame('', AP_Alt_Host::applyToBase('', $this->db));
    }

    public function testRunStoredTurnsResolverOffAndRestoresAfterException(): void
    {
        $this->storeAlternateHosts('http://a.onion');
        $_SERVER['HTTP_HOST'] = 'a.onion';
        $stored = self::STORED . '/mail';

        $this->assertSame('http://a.onion/mail', AP_Alt_Host::applyToBase($stored, $this->db));

        $seen = AP_Alt_Host::runStored(function () use ($stored): string {
            $this->assertFalse(AP_Alt_Host::active($this->db));
            $this->assertNull(AP_Alt_Host::match($this->db));

            return AP_Alt_Host::applyToBase($stored, $this->db);
        });
        $this->assertSame($stored, $seen);
        $this->assertTrue(AP_Alt_Host::active($this->db));
        $this->assertSame('http://a.onion/mail', AP_Alt_Host::applyToBase($stored, $this->db));

        AP_Alt_Host::runStored(function () use ($stored): void {
            AP_Alt_Host::runStored(function () use ($stored): void {
                $this->assertSame($stored, AP_Alt_Host::applyToBase($stored, $this->db));
            });
            $this->assertFalse(AP_Alt_Host::active($this->db));
            $this->assertSame($stored, AP_Alt_Host::applyToBase($stored, $this->db));
        });
        $this->assertTrue(AP_Alt_Host::active($this->db));

        try {
            AP_Alt_Host::runStored(function () use ($stored): void {
                $this->assertSame($stored, AP_Alt_Host::applyToBase($stored, $this->db));
                $this->assertFalse(AP_Alt_Host::active($this->db));
                throw new RuntimeException('stop');
            });
            $this->fail('runStored must let the exception propagate.');
        } catch (RuntimeException $e) {
            $this->assertSame('stop', $e->getMessage());
        }

        $this->assertTrue(AP_Alt_Host::active($this->db));
        $this->assertSame('http://a.onion/mail', AP_Alt_Host::applyToBase($stored, $this->db));
    }

    public function testNeverWritesOptions(): void
    {
        $this->storeAlternateHosts('http://a.onion');
        $_SERVER['HTTP_HOST'] = 'a.onion';
        $before = $this->optionRows();

        AP_Alt_Host::parse("http://a.onion\nnot valid\n");
        AP_Alt_Host::requestHost();
        AP_Alt_Host::match($this->db);
        AP_Alt_Host::applyToBase(self::STORED . '/a', $this->db);
        AP_Alt_Host::applyToUrl(self::STORED . '/b', $this->db);
        AP_Alt_Host::active($this->db);
        AP_Alt_Host::runStored(static function (): string {
            return 'stored';
        });
        $this->assertSame('http://a.onion', AP_Alt_Host::sanitizeList("HTTP://A.ONION\n"));
        $this->assertSame('http://a.onion', AP_Alt_Host::sanitizeList(null));

        try {
            AP_Alt_Host::sanitizeList('http://example.test');
            $this->fail('The stored clearnet host must be rejected.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringNotContainsString('example.test', $e->getMessage());
            $this->assertMatchesRegularExpression('/\b1\b/', $e->getMessage());
        }

        AP_Alt_Host::reset();
        AP_Rewrite::resetCache();
        AP_Alt_Host::match($this->db);
        AP_Alt_Host::applyToBase(self::STORED, $this->db);

        $this->assertSame($before, $this->optionRows());
    }

    private function storeAlternateHosts(string $value): void
    {
        $this->db->insert('options', [
            'option_name' => 'alternate_hosts',
            'option_value' => $value,
            'autoload' => 'yes',
        ]);
        AP_Alt_Host::reset();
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
        $this->serverBackup = [];
        foreach (self::SERVER_KEYS as $key) {
            if (array_key_exists($key, $_SERVER)) {
                $this->serverBackup[$key] = $_SERVER[$key];
            }
            unset($_SERVER[$key]);
        }
    }

    private function restoreServer(): void
    {
        foreach (self::SERVER_KEYS as $key) {
            unset($_SERVER[$key]);
            if (array_key_exists($key, $this->serverBackup)) {
                $_SERVER[$key] = $this->serverBackup[$key];
            }
        }
    }
}
