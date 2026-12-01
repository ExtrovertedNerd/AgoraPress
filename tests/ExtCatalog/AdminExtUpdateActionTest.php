<?php

/**
 * The Update POST handler: same gates as Install, its own nonce, an installed older version required.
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

final class AdminExtUpdateActionTest extends TestCase
{
    use ExtFixtures;

    private int $adminId = 0;

    private int $editorId = 0;

    /** @var array<string, mixed> */
    private array $catalog = [];

    protected function setUp(): void
    {
        $this->bootAdmin();
        foreach (['class-ap-ext-browse', 'class-ap-ext-download', 'class-ap-ext-installer'] as $f) {
            require_once $this->root . '/ap-includes/' . $f . '.php';
        }
        require_once $this->root . '/ap-admin/includes/class-ap-admin-ext-action.php';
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
    private function post(string $action = 'update', ?string $nonceAction = null, ?int $nonceUser = null): array
    {
        return [
            'ap_ext_action' => $action,
            'ext_type' => 'plugin',
            'ext_slug' => 'ap-buttons',
            '_ap_nonce' => AP_Nonce::create($nonceAction ?? 'ext-' . $action . '_plugin_ap-buttons', $nonceUser ?? $this->adminId),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function act(array $post, int $userId, string $zip = '', array $extra = []): array
    {
        $entry = AP_Ext_Catalog::find($this->catalog, 'plugin', 'ap-buttons') ?? [];
        $opts = $extra + ['plugins_root' => $this->pluginsRoot, 'content_dir' => $this->contentDir, 'tmp_dir' => $this->work . '/tmp'];

        return AP_Admin_Ext_Action::handle('POST', $post, $userId, $this->db, $this->catalog, $this->serveFiles($this->realReleaseMap($entry, $zip)), $opts);
    }

    private function mainFile(): string
    {
        return (string) file_get_contents($this->pluginsRoot . '/ap-buttons/ap-buttons.php');
    }

    public function testAdministratorUpdatesAndIsRedirectedWithAMessage(): void
    {
        $this->writePlugin('ap-buttons', '0.0.9');
        $r = $this->act($this->post(), $this->adminId);
        $this->assertTrue($r['handled']);
        $this->assertSame('updated', $r['status']);
        $this->assertSame(['message' => 'ext_updated', 'ext_type' => 'plugin', 'ext_name' => 'Buttons', 'ext_version' => '0.1.0'], $r['redirect_query']);
        $this->assertStringContainsString('0.1.0', $this->mainFile());
    }

    public function testUpdateNoticeIsBuiltFromTheQuery(): void
    {
        $text = AP_Admin_Ext_Action::successNotice(['message' => 'ext_updated', 'ext_type' => 'plugin', 'ext_name' => 'Buttons', 'ext_version' => '0.1.0']);
        $this->assertSame('Updated Buttons to 0.1.0. The previous version was kept as a backup.', $text);
        $this->assertSame(
            'Installed Buttons 0.1.0. Activate it on the Installed Plugins screen.',
            AP_Admin_Ext_Action::successNotice([
                'message' => 'ext_installed',
                'ext_type' => 'plugin',
                'ext_name' => 'Buttons',
                'ext_version' => '0.1.0',
            ])
        );
    }

    public function testCapabilityThenNonceStillApply(): void
    {
        $this->writePlugin('ap-buttons', '0.0.9');
        $editor = $this->act($this->post('update', null, $this->editorId), $this->editorId);
        $this->assertSame('forbidden', $editor['status']);

        $wrongKind = $this->act($this->post('update', 'ext-install_plugin_ap-buttons'), $this->adminId);
        $this->assertSame('bad_nonce', $wrongKind['status'], 'an install nonce cannot drive an update');
        $reverse = $this->act($this->post('install', 'ext-update_plugin_ap-buttons'), $this->adminId);
        $this->assertSame('bad_nonce', $reverse['status'], 'an update nonce cannot drive an install');

        $this->assertSame(0, $this->httpCalls);
        $this->assertStringContainsString('0.0.9', $this->mainFile());
    }

    public function testRefusedUpdatesGiveFixedNotices(): void
    {
        $none = $this->act($this->post(), $this->adminId);
        $this->assertSame('failed', $none['status']);
        $this->assertSame('That extension is not installed.', $none['notice']);

        $this->writePlugin('ap-buttons', '0.1.0');
        $same = $this->act($this->post(), $this->adminId);
        $this->assertSame('That extension is already up to date.', $same['notice']);
        $this->assertSame('error', $same['notice_type']);
        $this->assertNull($same['redirect_query']);
    }

    public function testFailedVerificationChangesNothingAndSaysSo(): void
    {
        $this->writePlugin('ap-buttons', '0.0.9');
        $before = $this->mainFile();
        $tampered = $this->act($this->post(), $this->adminId, 'ap-buttons-0.1.0-tampered.zip');
        $this->assertSame('failed', $tampered['status']);
        $this->assertSame('The download failed its signature check. Nothing was changed.', $tampered['notice']);
        $this->assertSame($before, $this->mainFile());

        $entry = AP_Ext_Catalog::find($this->catalog, 'plugin', 'ap-buttons') ?? [];
        $down = AP_Admin_Ext_Action::handle(
            'POST',
            $this->post(),
            $this->adminId,
            $this->db,
            $this->catalog,
            static fn (string $u, array $o): array => ['status' => 0, 'body' => '', 'error' => 'x'],
            ['plugins_root' => $this->pluginsRoot, 'content_dir' => $this->contentDir, 'tmp_dir' => $this->work . '/tmp']
        );
        $this->assertSame('The download could not be fetched. Nothing was changed.', $down['notice']);
        $this->assertSame($before, $this->mainFile());
        $this->assertNotSame([], $entry);
    }

    public function testStaleCatalogRefusesAnUpdateWithAFixedNotice(): void
    {
        $this->writePlugin('ap-buttons', '0.0.9');
        $this->catalog['too_old'] = true;
        $r = $this->act($this->post(), $this->adminId);
        $this->assertSame('failed', $r['status']);
        $this->assertStringContainsString('too old', $r['notice']);
        $this->assertSame(0, $this->httpCalls);
        $this->assertStringContainsString('0.0.9', $this->mainFile());
    }

    public function testThemeUpdatesAreNotAnAction(): void
    {
        $post = $this->post();
        $post['ext_type'] = 'theme';
        $post['_ap_nonce'] = AP_Nonce::create('ext-update_theme_ap-buttons', $this->adminId);
        $r = $this->act($post, $this->adminId);
        $this->assertNotSame('bad_request', $r['status'], 'a theme update is an action');
        $this->assertSame('failed', $r['status']);
        $this->assertSame('That extension is not in the catalog.', $r['notice']);
        $this->assertSame(0, $this->httpCalls);

        $this->assertSame(
            'Updated Cedar to 1.1.0. The previous version was kept as a backup.',
            AP_Admin_Ext_Action::successNotice([
                'message' => 'ext_updated',
                'ext_type' => 'theme',
                'ext_name' => 'Cedar',
                'ext_version' => '1.1.0',
            ])
        );
    }
}
