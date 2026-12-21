<?php
/**
 * Purpose: Renders Team 4 dashboard and export pages through the shared Smarty layout.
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
$view = $_GET['view'] ?? 'overview';
require_once dirname(__DIR__, 2) . '/app/export/services/vendor_spend.php';
if (in_array($view, ['ap', 'chartjs'], true)) { $view = 'overview'; }
if ($view === 'echarts') { $view = 'studio'; }
if (!is_string($view) || !in_array($view, ['overview', 'studio', 'export'], true)) {
    http_response_code(404);
    intelliFlowRender('error.tpl', ['title' => 'Page not found', 'user' => $user, 'message' => 'Unknown finance dashboard page.']);
    exit;
}
$config = require dirname(__DIR__, 2) . '/app/export/services/dashboard_config.php';
if ($view === 'export') {
    intelliFlowRender('export/workflow.tpl', [
        'user' => $user,
        'title' => 'Ready to export',
        'export_page' => 'export',
        'feeder_config' => json_encode($config, JSON_THROW_ON_ERROR),
    ]);
    exit;
}
intelliFlowRender('export/export.tpl', [
    'user' => $user,
    'title' => $view === 'studio' ? 'ECharts studio' : 'Finance overview',
    'dashboard_view' => $view,
    'export_page' => 'dashboard',
    'feeder_config' => json_encode($config, JSON_THROW_ON_ERROR),
    'invoice_statuses' => intelliFlowInvoiceStatuses(),
]);
