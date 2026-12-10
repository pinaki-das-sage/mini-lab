<?php
/**
 * Purpose: Serves the Ingestion upload page and, under /index.php/api/…, Team 2's JSON API.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
require_once dirname(__DIR__, 2) . '/app/ingestion/api.php';

$path = trim($_SERVER['PATH_INFO'] ?? '', '/');
if ($path === 'api' || str_starts_with($path, 'api/')) {
    intelliFlowIngestionApi(substr($path, 4));
}

$user = intelliFlowRequireUser();
if ($path !== '' || !intelliFlowCan($user, 'invoices', 'read')) {
    http_response_code($path !== '' ? 404 : 403);
    intelliFlowRender('error.tpl', [
        'title' => 'Ingestion',
        'user' => $user,
        'message' => $path !== '' ? 'Page not found.' : 'You need the invoices read permission to use Ingestion.',
    ]);
    exit;
}
intelliFlowRender('ingestion.tpl', [
    'title' => 'Ingestion',
    'user' => $user,
    'can_upload' => intelliFlowCan($user, 'invoices', 'create'),
    'max_bytes' => intelliFlowUploadMaxBytes(),
    'max_size_label' => InvoiceUploadService::formatBytes(intelliFlowUploadMaxBytes()),
    'server_read_available' => intelliFlowIngestionService()->serverReadAvailable(),
]);
