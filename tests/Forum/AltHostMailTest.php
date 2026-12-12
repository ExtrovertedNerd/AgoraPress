<?php

/**
 * Mail links stay on the stored clearnet URL when the request host is allowlisted.
 *
 * Page links that call loginActionUrl() directly are not pinned here.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\Forum;

use AP_Account_Notice;
use AP_Alt_Host;
use AP_DB;
use AP_Forum;
use AP_Forum_Notify;
use AP_Mail;
use AP_Migrator;
use AP_Options;
use AP_Rate_Limit;
use AP_Registration;
use AP_Rewrite;
use AP_Roles;
use AP_User;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AP_Forum_Notify::class)]
#[CoversClass(AP_Registration::class)]
#[CoversClass(AP_Account_Notice::class)]
final class AltHostMailTest extends TestCase
{
    private const STORED = 'https://example.test';

    private const ALT = 'http://a.onion';

    /** @var list<string> */
    private const SERVER_KEYS = [
        'HTTP_HOST',
        'HTTP_X_FORWARDED_HOST',
        'HTTP_FORWARDED',
        'SERVER_NAME',
        'HTTPS',
        'REQUEST_SCHEME',
        'REMOTE_ADDR',
    ];

    /** @var list<string> */
    private const MAIL_SENDERS = [
        'class-ap-account-notice.php',
        'class-ap-forum-notify.php',
        'class-ap-mail.php',
        'class-ap-registration.php',
        'compatibility/functions-shim.php',
        'functions.php',
    ];

    private string $root;

    private AP_DB $db;

    private AP_User $user;

    /** @var array<string, mixed> */
    private array $serverBackup = [];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        require_once $this->root . '/ap-includes/version.php';
        require_once $this->root . '/ap-includes/class-ap-db.php';
        require_once $this->root . '/ap-includes/class-ap-migrator.php';
        require_once $this->root . '/ap-includes/class-ap-options.php';
        require_once $this->root . '/ap-includes/class-ap-user.php';
        require_once $this->root . '/ap-includes/class-ap-roles.php';
        require_once $this->root . '/ap-includes/class-ap-mail.php';
        require_once $this->root . '/ap-includes/class-ap-rate-limit.php';
        require_once $this->root . '/ap-includes/class-ap-registration.php';
        require_once $this->root . '/ap-includes/class-ap-account-notice.php';
        require_once $this->root . '/ap-includes/class-ap-forum.php';
        require_once $this->root . '/ap-includes/class-ap-forum-notify.php';
        require_once $this->root . '/ap-includes/class-ap-alt-host.php';
        require_once $this->root . '/ap-includes/class-ap-rewrite.php';
        require_once $this->root . '/ap-includes/hooks.php';
        require_once $this->root . '/ap-includes/functions.php';

        $this->backupServer();
        $this->defineAuthKeys();

        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        AP_Options::flushCache();
        AP_Roles::flushCache();
        AP_Rewrite::resetCache();
        AP_Alt_Host::reset();
        AP_Mail::resetForTests();
        AP_Mail::enableTestMode();
        AP_Mail::setPhpMailAvailableForTests(true);
        AP_Rate_Limit::disable();

        $pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $this->db = AP_DB::fromPdo($pdo, 'sqlite', 'ap_');
        $GLOBALS['apdb'] = $this->db;

        $migrator = new AP_Migrator($this->db, AP_Migrator::defaultMigrationsPath());
        $migrator->migrate();
        AP_Roles::ensureDefaults($this->db);

        foreach (
            [
                'home' => self::STORED,
                'siteurl' => self::STORED,
                'alternate_hosts' => self::ALT,
                'blogname' => 'Alt Host Mail',
                'admin_email' => 'admin@example.test',
                'permalink_structure' => '',
                'mail_transport' => 'php',
            ] as $name => $value
        ) {
            $this->db->insert('options', [
                'option_name' => $name,
                'option_value' => $value,
                'autoload' => 'yes',
            ]);
        }

        AP_Options::flushCache();
        AP_Rewrite::resetCache();
        AP_Alt_Host::reset();
        // HTTPS must not force the saved http scheme onto rewritten page links.
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['REQUEST_SCHEME'] = 'https';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
        $this->useHost('a.onion');

        $created = AP_User::create([
            'user_login' => 'mailreader',
            'user_email' => 'mailreader@example.test',
            'user_pass' => 'securepass99',
            'display_name' => 'Mail Reader',
            'role' => 'subscriber',
        ], $this->db);
        $this->assertTrue($created['ok'] ?? false, implode('; ', $created['errors'] ?? ['create failed']));
        $user = $created['user'] ?? null;
        $this->assertInstanceOf(AP_User::class, $user);
        $this->user = $user;
    }

    protected function tearDown(): void
    {
        if (function_exists('ap_reset_hooks')) {
            ap_reset_hooks();
        }
        AP_Options::flushCache();
        AP_Roles::flushCache();
        AP_Rewrite::resetCache();
        AP_Alt_Host::reset();
        AP_Mail::resetForTests();
        AP_Rate_Limit::resetTestState();
        $this->restoreServer();
        unset($GLOBALS['apdb']);
    }

    public function testMailLinksStayStored(): void
    {
        $this->assertSame(self::ALT, AP_Rewrite::homeUrl('', $this->db));
        $this->assertSame(
            self::ALT . '/ap-admin/login.php?action=login',
            AP_Registration::loginActionUrl('login', [], $this->db)
        );

        $topic = $this->topic();
        $reply = $this->post(7, 'Ada wrote a reply.');
        $second = $this->post(8, 'Bea wrote a reply.');
        $liveTopic = AP_Forum::topicUrl($topic);
        $this->assertStringStartsWith(self::ALT, $liveTopic);
        $storedTopic = self::STORED . substr($liveTopic, strlen(self::ALT));

        $composed = AP_Forum_Notify::composeReplyMail($topic, $reply, (int) $this->user->ID, $this->db);
        $this->assertNotNull($composed);
        $this->assertStoredMail($composed['message'], $storedTopic);

        $digest = AP_Forum_Notify::composeDigestMail(
            $topic,
            [$reply, $second],
            (int) $this->user->ID,
            $this->db
        );
        $this->assertNotNull($digest);
        $this->assertStoredMail($digest['message'], $storedTopic);

        $verifyUrl = AP_Registration::verificationUrl($this->user, 'verify-plain-key', $this->db);
        $resetUrl = AP_Registration::passwordResetUrl($this->user, 'reset-plain-key', $this->db);
        $this->assertStoredLoginUrl($verifyUrl, 'verifyemail');
        $this->assertStoredLoginUrl($resetUrl, 'rp');

        AP_Mail::clearTestOutbox();
        $this->assertTrue(AP_Registration::sendVerificationEmail($this->user, 'verify-plain-key', $this->db));
        $this->assertTrue(AP_Registration::sendPasswordResetEmail($this->user, 'reset-plain-key', $this->db));
        $outbox = AP_Mail::getTestOutbox();
        $this->assertCount(2, $outbox);
        $this->assertStoredMail($outbox[0]['message'], $verifyUrl);
        $this->assertStoredMail($outbox[1]['message'], $resetUrl);

        AP_Mail::clearTestOutbox();
        $this->assertTrue(AP_Account_Notice::notifyPasswordChanged($this->user, $this->db, null, '203.0.113.10'));
        $notice = AP_Mail::getTestOutbox();
        $this->assertCount(1, $notice);
        $lost = self::STORED . '/ap-admin/login.php?action=lostpassword';
        $this->assertStoredMail($notice[0]['message'], $lost);

        $this->assertSame(self::STORED, $this->optionValue('home'));
        $this->assertSame(self::STORED, $this->optionValue('siteurl'));
        $this->assertSame(self::ALT, $this->optionValue('alternate_hosts'));
    }

    public function testUnsubscribeLinkStaysStored(): void
    {
        $this->assertSame(self::ALT, AP_Rewrite::homeUrl('', $this->db));

        $topicId = 42;
        $url = AP_Forum_Notify::unsubscribeUrl((int) $this->user->ID, $topicId, $this->db);
        $this->assertStringStartsWith(self::STORED . '/', $url);
        $this->assertStringContainsString(AP_Forum_Notify::QUERY_UNSUBSCRIBE . '=', $url);
        $this->assertStringNotContainsString('a.onion', $url);

        $composed = AP_Forum_Notify::composeReplyMail(
            $this->topic(),
            $this->post(7, 'Ada wrote a reply.'),
            (int) $this->user->ID,
            $this->db
        );
        $this->assertNotNull($composed);
        $this->assertMatchesRegularExpression(
            '#https://example\.test/\?' . preg_quote(AP_Forum_Notify::QUERY_UNSUBSCRIBE, '#') . '=#',
            $composed['message']
        );
        $this->assertStringNotContainsString('a.onion', $composed['message']);
        $this->assertSame(self::STORED, $this->optionValue('home'));
        $this->assertSame(self::STORED, $this->optionValue('siteurl'));
    }

    public function testEveryMailSenderIsAccounted(): void
    {
        $tracked = $this->trackedPhpFiles();
        $this->assertContains('index.php', $tracked);
        $this->assertTrue($this->hasPrefix($tracked, 'ap-includes/'));
        $this->assertTrue($this->hasPrefix($tracked, 'ap-admin/'));
        $this->assertTrue($this->hasPrefix($tracked, 'ap-content/'));

        $found = [];
        foreach ($tracked as $relative) {
            $source = file_get_contents($this->root . '/' . $relative);
            $this->assertIsString($source, $relative);
            if (!$this->codeCallsMail($source)) {
                continue;
            }
            $label = $this->senderLabel($relative);
            $this->assertArrayNotHasKey(
                $label,
                $found,
                'Two mail senders share a label: ' . ($found[$label] ?? '') . ' and ' . $relative
            );
            $found[$label] = $relative;
        }

        $labels = array_keys($found);
        sort($labels);
        $this->assertSame(self::MAIL_SENDERS, $labels);
    }

    private function assertStoredMail(string $message, string $storedUrl): void
    {
        $this->assertStringContainsString($storedUrl, $message);
        $this->assertStringStartsWith(self::STORED, $storedUrl);
        $this->assertStringNotContainsString('a.onion', $message);
        $this->assertStringNotContainsString('a.onion', $storedUrl);
    }

    private function assertStoredLoginUrl(string $url, string $action): void
    {
        $this->assertStringStartsWith(self::STORED . '/ap-admin/login.php?', $url);
        $this->assertStringContainsString('action=' . $action, $url);
        $this->assertStringContainsString('login=mailreader', $url);
        $this->assertStringNotContainsString('a.onion', $url);
    }

    private function topic(): object
    {
        return (object) [
            'topic_id' => 42,
            'topic_title' => 'Stored host thread',
            'topic_slug' => 'stored-host-thread',
        ];
    }

    private function post(int $id, string $content): object
    {
        return (object) [
            'post_id' => $id,
            'poster_id' => 0,
            'poster_name' => 'Ada',
            'post_content' => $content,
        ];
    }

    /**
     * @return list<string>
     */
    private function trackedPhpFiles(): array
    {
        $cmd = 'git -C ' . escapeshellarg($this->root)
            . ' ls-files -- ap-includes ap-admin ap-content index.php';
        $output = [];
        $exit = 0;
        exec($cmd, $output, $exit);
        $this->assertSame(0, $exit, 'git ls-files failed');

        $files = [];
        foreach ($output as $line) {
            $relative = str_replace('\\', '/', trim($line));
            if ($relative === '' || !str_ends_with($relative, '.php')) {
                continue;
            }
            if (
                $relative === 'index.php'
                || str_starts_with($relative, 'ap-includes/')
                || str_starts_with($relative, 'ap-admin/')
                || str_starts_with($relative, 'ap-content/')
            ) {
                $files[] = $relative;
            }
        }
        $this->assertNotEmpty($files);

        return $files;
    }

    /**
     * Code calls AP_Mail::send( or ap_mail(. Doc comments are ignored.
     *
     * Inside class AP_Mail, self::send( is that same call (the test message).
     * The file's only literal AP_Mail::send( sits in the file docblock.
     */
    private function codeCallsMail(string $source): bool
    {
        $code = $this->withoutDocCommentLines($source);
        if (preg_match('/(?<![A-Za-z0-9_])(?:AP_Mail::send|ap_mail)\s*\(/', $code) === 1) {
            return true;
        }

        return preg_match('/\bclass\s+AP_Mail\b/', $code) === 1
            && preg_match('/(?<![A-Za-z0-9_])self::send\s*\(/', $code) === 1;
    }

    private function withoutDocCommentLines(string $source): string
    {
        $lines = preg_split('/\R/', $source);
        if ($lines === false) {
            return $source;
        }

        $kept = [];
        $inDoc = false;
        foreach ($lines as $line) {
            if (!$inDoc) {
                if (str_starts_with(ltrim($line), '/**')) {
                    if (!str_contains($line, '*/')) {
                        $inDoc = true;
                    }
                    continue;
                }
                $kept[] = $line;
                continue;
            }
            if (str_contains($line, '*/')) {
                $inDoc = false;
            }
        }

        return implode("\n", $kept);
    }

    private function senderLabel(string $relative): string
    {
        if (str_ends_with($relative, 'compatibility/functions-shim.php')) {
            return 'compatibility/functions-shim.php';
        }

        return basename($relative);
    }

    /**
     * @param list<string> $paths
     */
    private function hasPrefix(array $paths, string $prefix): bool
    {
        foreach ($paths as $path) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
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

    private function useHost(string $host): void
    {
        $_SERVER['HTTP_HOST'] = $host;
        AP_Alt_Host::reset();
    }

    private function defineAuthKeys(): void
    {
        if (!defined('AP_AUTH_KEY')) {
            define('AP_AUTH_KEY', 'test-auth-key-' . str_repeat('c', 32));
        }
        if (!defined('AP_AUTH_SALT')) {
            define('AP_AUTH_SALT', 'test-auth-salt-' . str_repeat('d', 32));
        }
        if (!defined('AP_LOGGED_IN_KEY')) {
            define('AP_LOGGED_IN_KEY', 'test-logged-in-key-' . str_repeat('a', 32));
        }
        if (!defined('AP_LOGGED_IN_SALT')) {
            define('AP_LOGGED_IN_SALT', 'test-logged-in-salt-' . str_repeat('b', 32));
        }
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
