<?php

/**
 * Dashboard -> Updates (unified core, theme, and plugin updates).
 *
 * @package AgoraPress
 */

declare(strict_types=1);

require_once __DIR__ . '/admin-bootstrap.php';

$userId = (int) ap_get_current_user_id();
$db = ap_db();

if (!AP_Admin_Updates::canAccess($userId, $db)) {
    AP_Admin::requireCapability('update_core');
}

AP_Admin::consumeQueryNotice();

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (strtoupper($method) === 'POST') {
    $outcome = AP_Admin_Updates::handlePost($method, $_POST, $userId, $db);
    if ($outcome['handled']) {
        foreach ($outcome['notices'] as $notice) {
            AP_Admin::addNotice($notice['message'], $notice['type']);
        }
    }
}

$data = AP_Admin_Updates::collect($db, ['user_id' => $userId]);

$ap_admin_title = 'Updates';
$ap_admin_screen = 'updates';
require __DIR__ . '/admin-header.php';

echo AP_Admin_Updates::render($data, $userId, $db);

require __DIR__ . '/admin-footer.php';
