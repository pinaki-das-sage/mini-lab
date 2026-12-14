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
$pathInfo = $_SERVER['PATH_INFO'] ?? '';
if ($pathInfo !== '') {
    if (in_array($pathInfo, [
        '/spec/export/openapi.yaml', '/spec/export/ap.yaml', '/spec/export/dashboards.yaml', '/spec/export/intacct-preview.yaml',
        '/spec/common/security.yaml', '/spec/common/errors.yaml',
    ], true)) {
        header('Location: ' . intelliFlowUrl('/docs/index.php') . $pathInfo, true, 307);
    } else {
        http_response_code(404);
    }
    exit;
}
$view = $_GET['view'] ?? null;
if ($view === 'api-docs') {
    header('Location: ' . intelliFlowUrl('/docs/index.php?spec=export'), true, 302);
    exit;
}
require_once dirname(__DIR__, 2) . '/app/export/services/vendor_spend.php';
if (in_array($view, ['ap', 'overview', 'chartjs', 'echarts'], true)) {
    header('Location: ' . intelliFlowUrl('/export/index.php'), true, 302);
    exit;
}
if ($view !== null) {
    http_response_code(404);
    intelliFlowRender('error.tpl', ['title' => 'Page not found', 'user' => $user, 'message' => 'Unknown finance dashboard page.']);
    exit;
}
intelliFlowRender('export/export.tpl', [
    'user' => $user,
    'title' => 'Finance overview',
    'invoice_statuses' => intelliFlowInvoiceStatuses(),
]);
