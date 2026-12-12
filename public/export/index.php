<?php
/**
 * Purpose: Renders the finance dashboard through the shared Smarty layout.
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
require_once dirname(__DIR__, 2) . '/app/export/services/vendor_spend.php';
$dashboardConfig = require dirname(__DIR__, 2) . '/app/export/services/dashboard_config.php';
$view = $_GET['view'] ?? 'overview';
if ($view === 'ap') {
    intelliFlowRender('export/ap.tpl', [
        'user' => $user,
        'title' => 'Accounts Payable',
        'invoice_statuses' => intelliFlowInvoiceStatuses(),
        'ap_tailwind' => is_file(dirname(__DIR__) . '/assets/export/ap/tailwind.css'),
    ]);
    exit;
}
// Preserve the old Chart.js URL as an alias for its overview.
if ($view === 'chartjs') { $view = 'overview'; }
if (!is_string($view) || !in_array($view, ['overview', 'echarts'], true)) {
    http_response_code(404);
    intelliFlowRender('error.tpl', ['title' => 'Page not found', 'user' => $user, 'message' => 'Unknown finance dashboard page.']);
    exit;
}
$initialLibrary = $view === 'overview' ? $dashboardConfig['default_library'] : $view;
intelliFlowRender('export/export.tpl', [
    'user' => $user,
    'title' => $view === 'overview' ? 'Finance overview' : $dashboardConfig['libraries'][$initialLibrary] . ' analytics',
    'dashboard_view' => $view,
    'initial_library' => $initialLibrary,
    'chart_libraries' => $dashboardConfig['libraries'],
    'feeder_config' => json_encode(require dirname(__DIR__, 2) . '/app/export/services/data_config.php', JSON_THROW_ON_ERROR),
    'invoice_statuses' => intelliFlowInvoiceStatuses(),
]);
