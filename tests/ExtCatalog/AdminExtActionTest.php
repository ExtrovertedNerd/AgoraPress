<?php

/**
 * The Install POST handler: capability, then nonce, then the verified install.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use AP_Admin_Ext_Action;
use AP_Ext_Catalog;
use AP_Nonce;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExtFixtures.php';

final class AdminExtActionTest extends TestCase
{
    use ExtFixtures;

    private int $adminId = 0;

    private int $editorId = 0;

    /** @var array<string, mixed> */
    private array $catalog = [];

    protected function setUp(): void
    {
        $this->bootAdmin();
        $path = $this->root . '/ap-admin/includes/class-ap-admin-ext-action.php';
        $this->assertFileExists($path, 'ap-admin/includes/class-ap-admin-ext-action.php must exist');
        foreach (['class-ap-ext-browse', 'class-ap-ext-download', 'class-ap-ext-installer'] as $f) {
            require_once $this->root . '/ap-includes/' . $f . '.php';
        }
        require_once $path;
        $this->adminId = $this->createUser('boss', 'administrator');
        $this->editorId = $this->createUser('ed', 'editor');
        $this->catalog = $this->realCatalog();
    }

    protected function tearDown(): void
    {
        $this->shutdownAdmin();
    }

    /**
     * @return array<string, mixed>
     */
    private function post(string $slug = 'ap-buttons', ?int $nonceUser = null, string $type = 'plugin'): array
    {
        return [
            'ap_ext_action' => 'install',
            'ext_type' => $type,
            'ext_slug' => $slug,
            '_ap_nonce' => AP_Nonce::create('ext-install_' . $type . '_' . $slug, $nonceUser ?? $this->adminId),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function act(string $method, array $post, int $userId, array $extra = []): array
    {
        $entry = AP_Ext_Catalog::find($this->catalog, 'plugin', 'ap-buttons') ?? [];
        $opts = $extra + ['plugins_root' => $this->pluginsRoot, 'content_dir' => $this->contentDir, 'tmp_dir' => $this->work . '/tmp'];

        return AP_Admin_Ext_Action::handle($method, $post, $userId, $this->db, $this->catalog, $this->serveFiles($this->realReleaseMap($entry)), $opts);
    }

    public function testNothingToDoWithoutAPostedAction(): void
    {
        $get = $this->act('GET', $this->post(), $this->adminId);
        $this->assertFalse($get['handled']);
        $this->assertSame('ignored', $get['status']);
        $none = $this->act('POST', ['ext_slug' => 'ap-buttons'], $this->adminId);
        $this->assertFalse($none['handled']);
        $this->assertSame('ignored', $none['status']);
        $this->assertSame(0, $this->httpCalls);
    }

    public function testMalformedRequestsAreRefused(): void
    {
        $bogus = $this->act('POST', $this->post('ap-buttons', null, 'bogus'), $this->adminId);
        $this->assertTrue($bogus['handled']);
        $this->assertSame('bad_request', $bogus['status']);
        $this->assertSame(AP_Admin_Ext_Action::NOTICE_BAD_REQUEST, $bogus['notice']);
        $this->assertSame('error', $bogus['notice_type']);
        $this->assertNull($bogus['redirect_query']);

        $badSlug = $this->post();
        $badSlug['ext_slug'] = '../etc';
        $this->assertSame('bad_request', $this->act('POST', $badSlug, $this->adminId)['status']);
    }

    public function testCapabilityIsCheckedBeforeTheNonce(): void
    {
        $r = $this->act('POST', $this->post('ap-buttons', $this->editorId), $this->editorId);
        $this->assertSame('forbidden', $r['status']);
        $this->assertSame(AP_Admin_Ext_Action::NOTICE_FORBIDDEN, $r['notice']);
        $noNonce = $this->post();
        unset($noNonce['_ap_nonce']);
        $this->assertSame('forbidden', $this->act('POST', $noNonce, $this->editorId)['status']);
        $this->assertSame(0, $this->httpCalls);
        $this->assertDirectoryDoesNotExist($this->pluginsRoot . '/ap-buttons');
    }

    public function testNonceIsRequiredAndBoundToUserActionAndSlug(): void
    {
        $missing = $this->post();
        unset($missing['_ap_nonce']);
        $this->assertSame('bad_nonce', $this->act('POST', $missing, $this->adminId)['status']);

        $otherUser = $this->act('POST', $this->post('ap-buttons', $this->editorId), $this->adminId);
        $this->assertSame('bad_nonce', $otherUser['status']);
        $this->assertSame(AP_Admin_Ext_Action::NOTICE_BAD_NONCE, $otherUser['notice']);

        $otherSlug = $this->post();
        $otherSlug['_ap_nonce'] = AP_Nonce::create('ext-install_plugin_ap-callouts', $this->adminId);
        $this->assertSame('bad_nonce', $this->act('POST', $otherSlug, $this->adminId)['status']);

        $upload = $this->post();
        $upload['_ap_nonce'] = AP_Nonce::create('plugin-upload', $this->adminId);
        $this->assertSame('bad_nonce', $this->act('POST', $upload, $this->adminId)['status']);

        $this->assertSame(0, $this->httpCalls);
        $this->assertDirectoryDoesNotExist($this->pluginsRoot . '/ap-buttons');
    }

    public function testAdminInstallsAndIsRedirectedWithAMessage(): void
    {
        $r = $this->act('POST', $this->post(), $this->adminId);
        $this->assertTrue($r['handled']);
        $this->assertSame('installed', $r['status']);
        $this->assertSame('', $r['notice']);
        $this->assertSame(['message' => 'ext_installed', 'ext_type' => 'plugin', 'ext_name' => 'Buttons', 'ext_version' => '0.1.0'], $r['redirect_query']);
        $this->assertFileExists($this->pluginsRoot . '/ap-buttons/ap-buttons.php');
    }

    public function testSuccessNoticeIsBuiltFromTheQueryAndEscapedByTheCaller(): void
    {
        $text = AP_Admin_Ext_Action::successNotice(['message' => 'ext_installed', 'ext_type' => 'plugin', 'ext_name' => 'Buttons', 'ext_version' => '0.1.0']);
        $this->assertSame('Installed Buttons 0.1.0. Activate it on the Installed Plugins screen.', $text);
        $this->assertSame('', AP_Admin_Ext_Action::successNotice(['message' => 'something_else']));
        $this->assertSame('', AP_Admin_Ext_Action::successNotice([]));
        $long = AP_Admin_Ext_Action::successNotice(['message' => 'ext_installed', 'ext_type' => 'plugin', 'ext_name' => str_repeat('A', 500), 'ext_version' => '1']);
        $this->assertLessThan(200, strlen($long), 'query values are length-capped');
    }

    public function testFailuresBecomeFixedNoticesNeverRawCodes(): void
    {
        $this->writePlugin('ap-buttons', '0.0.1');
        $have = $this->act('POST', $this->post(), $this->adminId);
        $this->assertSame('failed', $have['status']);
        $this->assertSame('That extension is already installed.', $have['notice']);
        $this->assertSame('error', $have['notice_type']);
        $this->assertNull($have['redirect_query']);

        $this->rrmdir($this->pluginsRoot . '/ap-buttons');
        $old = $this->act('POST', $this->post(), $this->adminId, ['ap_version' => '0.3.0-beta']);
        $this->assertSame('That extension needs a newer AgoraPress.', $old['notice']);

        $missing = $this->act('POST', $this->post('ap-nope'), $this->adminId);
        $this->assertSame('That extension is not in the catalog.', $missing['notice']);
    }

    public function testSignatureAndNetworkFailuresHaveTheirOwnWording(): void
    {
        $entry = AP_Ext_Catalog::find($this->catalog, 'plugin', 'ap-buttons') ?? [];
        $tampered = AP_Admin_Ext_Action::handle(
            'POST',
            $this->post(),
            $this->adminId,
            $this->db,
            $this->catalog,
            $this->serveFiles($this->realReleaseMap($entry, 'ap-buttons-0.1.0-tampered.zip')),
            ['plugins_root' => $this->pluginsRoot, 'content_dir' => $this->contentDir, 'tmp_dir' => $this->work . '/tmp']
        );
        $this->assertSame('failed', $tampered['status']);
        $this->assertSame('The download failed its signature check and was not installed.', $tampered['notice']);
        $this->assertStringNotContainsString('sha256', $tampered['notice']);

        $down = AP_Admin_Ext_Action::handle(
            'POST',
            $this->post(),
            $this->adminId,
            $this->db,
            $this->catalog,
            static fn (string $u, array $o): array => ['status' => 0, 'body' => '', 'error' => 'x'],
            ['plugins_root' => $this->pluginsRoot, 'content_dir' => $this->contentDir, 'tmp_dir' => $this->work . '/tmp']
        );
        $this->assertSame('The download could not be fetched. Nothing was installed.', $down['notice']);
        $this->assertDirectoryDoesNotExist($this->pluginsRoot . '/ap-buttons');
    }

    public function testScreenPinRefusesTheOtherType(): void
    {
        $post = $this->post('ap-buttons', null, 'theme');
        $r = $this->act('POST', $post, $this->adminId, ['only_type' => 'plugin']);
        $this->assertSame('bad_request', $r['status']);
        $this->assertSame(AP_Admin_Ext_Action::NOTICE_BAD_REQUEST, $r['notice']);
        $this->assertSame(0, $this->httpCalls);

        $same = $this->act('POST', $this->post(), $this->adminId, ['only_type' => 'plugin']);
        $this->assertSame('installed', $same['status']);
    }

    public function testInstallPluginsAloneDoesNotAllowThemesAndViceVersa(): void
    {
        $installer = $this->createUser('plugger', 'subscriber');
        \AP_Roles::addUserCap($installer, 'install_plugins', true, $this->db);
        \AP_Roles::flushCache();
        $ok = $this->act('POST', $this->post('ap-buttons', $installer), $installer);
        $this->assertSame('installed', $ok['status'], 'install_plugins is enough for plugins');

        $themer = $this->createUser('themer', 'subscriber');
        \AP_Roles::addUserCap($themer, 'install_themes', true, $this->db);
        \AP_Roles::flushCache();
        $no = $this->act('POST', $this->post('ap-callouts', $themer), $themer);
        $this->assertSame('forbidden', $no['status'], 'install_themes does not allow plugins');
        $this->assertSame(2, $this->httpCalls, 'only the first install downloaded anything');
    }

    public function testStaleCatalogAndBusyHaveFixedNotices(): void
    {
        $this->catalog['too_old'] = true;
        $old = $this->act('POST', $this->post(), $this->adminId);
        $this->assertSame('failed', $old['status']);
        $this->assertStringContainsString('too old', $old['notice']);
        $this->assertStringNotContainsString('catalog_too_old', $old['notice']);
        $this->assertSame(0, $this->httpCalls);

        $this->catalog['too_old'] = false;
        $fh = fopen($this->contentDir . '/.ap-ext-lock', 'c');
        $this->assertNotFalse($fh);
        flock($fh, LOCK_EX | LOCK_NB);
        $busy = $this->act('POST', $this->post(), $this->adminId);
        flock($fh, LOCK_UN);
        fclose($fh);
        $this->assertSame('failed', $busy['status']);
        $this->assertStringContainsString('Another install is running', $busy['notice']);

        $locked = $this->act('POST', $this->post(), $this->adminId, ['content_dir' => $this->work . '/no-such-folder/content']);
        $this->assertSame('failed', $locked['status']);
        $this->assertStringContainsString('content folder is not writable', $locked['notice']);
        $this->assertStringNotContainsString('lock_failed', $locked['notice']);
        $this->assertStringNotContainsString('Another install', $locked['notice']);
    }
}
