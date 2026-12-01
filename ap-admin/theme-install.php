<?php

/**
 * Add Themes: browse official themes from the signed catalog.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

require_once __DIR__ . '/admin-bootstrap.php';
require_once __DIR__ . '/includes/class-ap-admin-ext-browse.php';
require_once __DIR__ . '/includes/class-ap-admin-ext-action.php';

AP_Admin::requireCapability('install_themes');

AP_Admin::consumeQueryNotice();

$userId = ap_get_current_user_id();
$db = ap_db();

$load = AP_Ext_Catalog_Store::load($db);
$extInstall = AP_Admin_Ext_Action::handle(
    (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
    $_POST,
    $userId,
    $db,
    $load,
    null,
    ['only_type' => 'theme']
);
if ($extInstall['handled']) {
    if ($extInstall['redirect_query'] !== null) {
        AP_Admin::redirect(AP_Admin::url('theme-install.php', $extInstall['redirect_query']));
    }
    if ($extInstall['notice'] !== '') {
        AP_Admin::addNotice($extInstall['notice'], $extInstall['notice_type']);
    }
}
$extInstalled = AP_Admin_Ext_Action::successNotice($_GET);
if ($extInstalled !== '') {
    AP_Admin::addNotice($extInstalled, 'success');
}
$rows = AP_Ext_Browse::rows($load['themes'], AP_Ext_Browse::installedThemes(), AP_VERSION);

$ap_admin_title = 'Add Themes';
$ap_admin_screen = 'theme-install';
require __DIR__ . '/admin-header.php';
?>
<div class="ap-page-header"><h1>Add Themes</h1></div>
<p class="ap-help">
    Official AgoraPress themes. Each download is checked against a signature before it is installed.
    Installing never activates a theme; activate it on the Themes screen.
    Theme updates are not offered yet.
</p>
<?php
echo AP_Admin_Ext_Browse::statusNotice($load);
echo AP_Admin_Ext_Browse::render('theme', $rows, $userId, $db);
?>
<?php require __DIR__ . '/admin-footer.php'; ?>
