<?php

/**
 * Add Plugins: browse official plugins from the signed catalog.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

require_once __DIR__ . '/admin-bootstrap.php';
require_once __DIR__ . '/includes/class-ap-admin-ext-browse.php';

AP_Admin::requireCapability('install_plugins');

AP_Admin::consumeQueryNotice();

$userId = ap_get_current_user_id();
$db = ap_db();

$load = AP_Ext_Catalog_Store::load($db);
$rows = AP_Ext_Browse::rows($load['plugins'], AP_Plugin_Installer::listInstalled(), AP_VERSION);

$ap_admin_title = 'Add Plugins';
$ap_admin_screen = 'plugin-install';
require __DIR__ . '/admin-header.php';
?>
<div class="ap-page-header"><h1>Add Plugins</h1></div>
<p class="ap-help">
    Official AgoraPress plugins. Each download is checked against a signature before it is installed.
    Installing never activates a plugin; activate it on the Installed Plugins screen.
</p>
<?php
echo AP_Admin_Ext_Browse::statusNotice($load);
echo AP_Admin_Ext_Browse::render('plugin', $rows, $userId, $db);
?>
<?php require __DIR__ . '/admin-footer.php'; ?>
