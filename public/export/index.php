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
if (($_SERVER['PATH_INFO'] ?? '') !== '') {
    http_response_code(404);
    exit;
}
$view = $_GET['view'] ?? 'overview';
if ($view === 'export') {
    intelliFlowRender('export/workflow.tpl', ['user' => $user, 'title' => 'Export']);
    exit;
}
require_once dirname(__DIR__, 2) . '/app/export/services/vendor_spend.php';
if (!is_string($view) || !in_array($view, ['overview', 'studio', 'ap', 'chartjs', 'echarts'], true)) {
    http_response_code(404);
    intelliFlowRender('error.tpl', ['title' => 'Page not found', 'user' => $user, 'message' => 'Unknown finance dashboard page.']);
    exit;
}
$config = require dirname(__DIR__, 2) . '/app/export/services/dashboard_config.php';
intelliFlowRender('export/export.tpl', [
    'user' => $user,
    'title' => 'Finance overview',
    'feeder_config' => json_encode($config, JSON_THROW_ON_ERROR),
    'can_read_intacct_vendors' => intelliFlowCan($user, 'vendors', 'read'),
    'invoice_statuses' => intelliFlowInvoiceStatuses(),
]);
