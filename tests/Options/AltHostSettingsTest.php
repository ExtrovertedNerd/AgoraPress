<?php

/**
 * Settings > General save path for alternate_hosts.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Options;

use AP_Alt_Host;
use AP_DB;
use AP_Migrator;
use AP_Options;
use AP_Settings;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AltHostSettingsTest extends TestCase
{
    private const HOME_URL = 'https://home.example';

    private const SITE_URL = 'https://site.example';

    private const KEPT = 'http://kept.onion';

    private string $root;

    private AP_DB $db;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/version.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';
        require_once $this->root . '/ap-includes/class-ap-alt-host.php';
        require_once $this->root . '/ap-includes/class-ap-options.php';
        require_once $this->root . '/ap-includes/class-ap-settings.php';

        AP_Options::flushCache();
        AP_Settings::flush();
        AP_Alt_Host::reset();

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
            'option_value' => self::HOME_URL,
            'autoload' => 'yes',
        ]);
        $this->db->insert('options', [
            'option_name' => 'siteurl',
            'option_value' => self::SITE_URL,
            'autoload' => 'yes',
        ]);

        AP_Settings::registerCore();
    }

    protected function tearDown(): void
    {
        AP_Options::flushCache();
        AP_Settings::flush();
        AP_Alt_Host::reset();
        unset($GLOBALS['apdb']);
    }

    /**
     * Rejected lists. Each row is the raw input, the 1-based line the error
     * must name, and a token from that input that the error must not repeat.
     *
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    public static function rejectedForms(): array
    {
        $longHost = str_repeat('a', 63) . '.' . str_repeat('b', 63) . '.'
            . str_repeat('c', 63) . '.' . str_repeat('d', 62);

        $many = [];
        for ($i = 1; $i <= 21; $i++) {
            $many[] = sprintf('http://h%02d.example', $i);
        }

        return [
            'scheme other than http or https' => ['ftp://files.example', 1, 'files.example'],
            'path' => ['http://path.example/extra', 1, '/extra'],
            'query' => ['http://query.example?x=1', 1, '?x=1'],
            'fragment' => ['http://frag.example#part', 1, '#part'],
            'userinfo' => ['http://user:pw@info.example', 1, 'user:pw'],
            'port' => ['http://port.example:8080', 1, ':8080'],
            'wildcard' => ['http://*.wild.example', 1, '*.wild.example'],
            'whitespace' => ['http://white space.example', 1, 'white space.example'],
            'ip literal' => ['http://192.0.2.1', 1, '192.0.2.1'],
            'bracket' => ['http://[2001:db8::1]', 1, '[2001:db8::1]'],
            'host without a dot' => ['http://localhost', 1, 'localhost'],
            'bad label' => ['http://bad_label.example', 1, 'bad_label.example'],
            'over-long host' => ['http://' . $longHost, 1, $longHost],
            'duplicate key' => [
                "http://dup-key.example\nHTTP://Dup-Key.Example",
                2,
                'Dup-Key.Example',
            ],
            'duplicate target' => [
                "http://shared-target.example\nalias.example=http://shared-target.example",
                2,
                'shared-target.example',
            ],
            'stored home host as key' => [
                'home.example=http://elsewhere.onion',
                1,
                'home.example',
            ],
            'stored home host as target' => [
                'elsewhere.onion=http://home.example',
                1,
                'home.example',
            ],
            'stored siteurl host as key' => [
                'site.example=http://elsewhere.onion',
                1,
                'site.example',
            ],
            'stored siteurl host as target' => [
                'elsewhere.onion=https://site.example',
                1,
                'site.example',
            ],
            '21 lines' => [implode("\n", $many), 21, 'h21.example'],
            'line over 255 characters' => ['TOOLONG' . str_repeat('x', 249), 1, 'TOOLONG'],
            'total over 4096 bytes' => [str_repeat("http://sized.example\n", 196), 196, 'sized.example'],
            'cr inside a line' => ["http://cr.example\r", 1, 'cr.example'],
            'lf inside a line' => ["http://lf\n.example", 1, 'http://lf'],
        ];
    }

    #[DataProvider('rejectedForms')]
    public function testSettingsValidation(string $raw, int $line, string $secret): void
    {
        $this->storeAlternateHosts(self::KEPT);

        $ok = $this->saveGeneral(['alternate_hosts' => $raw]);

        $this->assertFalse($ok);
        $this->assertSame(self::KEPT, $this->readAlternateHosts());

        $errors = AP_Settings::getErrors('alternate_hosts');
        $this->assertCount(1, $errors);
        $this->assertSame('sanitize_failed', $errors[0]['code']);
        $message = $errors[0]['message'];
        $this->assertSame('Invalid alternate host on line ' . $line . '.', $message);
        $this->assertStringNotContainsString($secret, $message);
        $this->assertStringNotContainsString($raw, $message);
    }

    public function testValidListIsSavedNormalised(): void
    {
        $raw = "HTTP://A.ONION\r\n\nAlias.Example=HTTPS://Target.Onion\n";
        $expected = "http://a.onion\nalias.example=https://target.onion";

        $this->assertTrue($this->saveGeneral(['alternate_hosts' => $raw]));
        $this->assertSame($expected, $this->readAlternateHosts());
        $this->assertSame([], AP_Settings::getErrors('alternate_hosts'));
    }

    public function testMissingFieldKeepsStoredValue(): void
    {
        $this->storeAlternateHosts(self::KEPT);

        $this->assertTrue($this->saveGeneral(['blogname' => 'Kept Site']));
        $this->assertSame(self::KEPT, $this->readAlternateHosts());
        $this->assertSame([], AP_Settings::getErrors('alternate_hosts'));
    }

    public function testSavingTwiceGivesSameValue(): void
    {
        $raw = "HTTPS://Twice.Example\r\n";
        $expected = 'https://twice.example';

        $this->assertTrue($this->saveGeneral(['alternate_hosts' => $raw]));
        $first = $this->readAlternateHosts();
        $this->assertSame($expected, $first);

        $this->assertTrue($this->saveGeneral(['alternate_hosts' => $first]));
        $second = $this->readAlternateHosts();
        $this->assertSame($first, $second);

        $this->assertTrue($this->saveGeneral(['alternate_hosts' => $raw]));
        $this->assertSame($second, $this->readAlternateHosts());
    }

    public function testDefaultIsEmptyString(): void
    {
        $reg = AP_Settings::getRegisteredSettings('general')['alternate_hosts'];
        $this->assertSame('string', $reg['type']);
        $this->assertSame('', $reg['default']);
        $this->assertSame('yes', $reg['autoload']);
        $this->assertSame(
            [AP_Alt_Host::class, 'sanitizeList'],
            $reg['sanitize_callback']
        );
        $this->assertSame('', $this->readAlternateHosts());

        $general = (string) file_get_contents($this->root . '/ap-admin/options-general.php');
        $homeGet = strpos($general, "AP_Options::get('home'");
        $altGet = strpos($general, "AP_Options::get('alternate_hosts'");
        $this->assertNotFalse($homeGet);
        $this->assertNotFalse($altGet);
        $this->assertGreaterThan($homeGet, $altGet);
        $this->assertLessThan(160, $altGet - $homeGet);

        $homeField = strpos($general, 'id="home"');
        $altField = strpos($general, 'id="alternate_hosts"');
        $emailField = strpos($general, 'id="admin_email"');
        $this->assertNotFalse($homeField);
        $this->assertNotFalse($altField);
        $this->assertNotFalse($emailField);
        $this->assertGreaterThan($homeField, $altField);
        $this->assertLessThan($emailField, $altField);
        $this->assertStringContainsString(
            '<textarea name="alternate_hosts" id="alternate_hosts" class="large-text" rows="6"',
            $general
        );
        $this->assertStringContainsString('Alternate hosts', $general);
        $this->assertStringContainsString('ap_esc_textarea($alternateHosts)', $general);
        $this->assertStringContainsString('http://abcdef.onion', $general);
        $this->assertStringContainsString('https://example.net', $general);
        $this->assertStringContainsString('alias.local=http://target.b32.i2p', $general);
        $this->assertStringContainsString('The stored clearnet URL is unchanged.', $general);

        $options = (string) file_get_contents($this->root . '/ap-includes/class-ap-options.php');
        $this->assertStringContainsString("'home', 'alternate_hosts'", $options);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function saveGeneral(array $settings): bool
    {
        $settings['home'] = self::HOME_URL;
        $settings['siteurl'] = self::SITE_URL;

        return AP_Options::updateGeneralSettings($settings, $this->db);
    }

    private function storeAlternateHosts(string $value): void
    {
        $this->assertTrue(AP_Options::update(AP_Alt_Host::OPTION, $value, $this->db));
    }

    private function readAlternateHosts(): string
    {
        AP_Options::flushCache();

        return (string) AP_Options::get(AP_Alt_Host::OPTION, '', $this->db);
    }
}
