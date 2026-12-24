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
$public = dirname(__DIR__);
// Changes whenever a page file changes, so browsers fetch the new version instead of a cached one.
$assetVersion = max(array_map(static fn (string $file) => (int) @filemtime($public . $file),
    ['/assets/js/ingestion.js', '/assets/js/ingestion-review.js', '/assets/css/ingestion.css']));
$batchMaxBytes = 26214400; // 25 MB per batch of files.
intelliFlowRender('ingestion.tpl', [
    'title' => 'Ingestion',
    'user' => $user,
    'can_view' => intelliFlowCan($user, 'invoices', 'read'),
    'can_upload' => intelliFlowCan($user, 'invoices', 'create'),
    'can_edit' => intelliFlowCan($user, 'invoices', 'update'),
    'can_submit' => intelliFlowCan($user, 'invoices', 'create'),
    'user_id' => (int) $user['id'],
    'is_admin' => ($user['role'] ?? '') === 'admin',
    'max_bytes' => intelliFlowUploadMaxBytes(),
    'max_size_label' => InvoiceUploadService::formatBytes(intelliFlowUploadMaxBytes()),
    'batch_max_files' => 20,
    'batch_max_bytes' => $batchMaxBytes,
    'batch_max_label' => InvoiceUploadService::formatBytes($batchMaxBytes),
    'server_read_available' => intelliFlowIngestionService()->serverReadAvailable(),
    'asset_version' => $assetVersion,
]);
