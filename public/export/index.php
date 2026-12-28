<?php
/**
 * Purpose: Renders the AP Bill export workflow and redirects legacy dashboard links.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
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
$view = $_GET['view'] ?? null;
if (in_array($view, ['overview', 'studio', 'ap', 'chartjs', 'echarts'], true)
    || ($view === null && array_key_exists('engine', $_GET))) {
    $query = array_diff_key($_GET, array_flip(['view', 'engine', 'q']));
    $destination = intelliFlowUrl('/dashboard/index.php');
    header('Location: ' . $destination . ($query ? '?' . http_build_query($query) : ''));
    exit;
}
if ($view !== null && $view !== 'export') {
    http_response_code(404);
    intelliFlowRender('error.tpl', ['title' => 'Page not found', 'user' => $user, 'message' => 'Unknown Export page.']);
    exit;
}
$config = require dirname(__DIR__, 2) . '/app/export/services/dashboard_config.php';
intelliFlowRender('export/workflow.tpl', [
    'user' => $user,
    'title' => 'Ready to export',
    'export_page' => 'export',
    'feeder_config' => json_encode($config, JSON_THROW_ON_ERROR),
    'can_sync_vendors' => intelliFlowCan($user, 'vendors', 'read') && intelliFlowCan($user, 'vendors', 'create'),
]);
