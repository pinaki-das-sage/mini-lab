<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
$user = intelliFlowRequireUser();
if (!intelliFlowCan($user, 'exports', 'read')) {
    http_response_code(403);
    intelliFlowRender('error.tpl', ['title' => 'Access denied', 'user' => $user, 'message' => 'Export read permission required.']);
    exit;
}
if (($_SERVER['PATH_INFO'] ?? '') !== '') {
    http_response_code(404);
    exit;
}
$config = require dirname(__DIR__, 2) . '/app/export/services/dashboard_config.php';
intelliFlowRender('export/dashboard.tpl', [
    'user' => $user,
    'title' => 'Finance overview',
    'export_page' => 'dashboard',
    'feeder_config' => json_encode($config, JSON_THROW_ON_ERROR),
]);
