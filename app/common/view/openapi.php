<?php
declare(strict_types=1);

function intelliFlowOpenApiCatalog(): array
{
    return [
        'complete' => ['label' => 'Complete API', 'file' => 'openapi.yaml', 'permission' => 'users'],
        'master-data' => ['label' => 'Master Data', 'file' => 'master_data/openapi.yaml', 'permission' => 'vendors'],
        'ingestion' => ['label' => 'Ingestion', 'file' => 'ingestion/openapi.yaml', 'permission' => 'invoices'],
        'approvals' => ['label' => 'Approvals', 'file' => 'approvals/openapi.yaml', 'permission' => 'approvals'],
        'export' => ['label' => 'Export', 'file' => 'export/openapi.yaml', 'permission' => 'exports'],
    ];
}

function intelliFlowServeOpenApi(string $path, ?array $user): void
{
    $documents = [
        '/spec/openapi.yaml' => ['openapi.yaml', 'users'],
        '/spec/master_data/openapi.yaml' => ['master_data/openapi.yaml', 'vendors'],
        '/spec/master_data/master-data.yaml' => ['master_data/master-data.yaml', 'vendors'],
        '/spec/ingestion/openapi.yaml' => ['ingestion/openapi.yaml', 'invoices'],
        '/spec/ingestion/upload.yaml' => ['ingestion/upload.yaml', 'invoices'],
        '/spec/ingestion/extraction.yaml' => ['ingestion/extraction.yaml', 'invoices'],
        '/spec/approvals/openapi.yaml' => ['approvals/openapi.yaml', 'approvals'],
        '/spec/approvals/approvals.yaml' => ['approvals/approvals.yaml', 'approvals'],
        '/spec/export/openapi.yaml' => ['export/openapi.yaml', 'exports'],
        '/spec/export/ap.yaml' => ['export/ap.yaml', 'exports'],
        '/spec/export/dashboards.yaml' => ['export/dashboards.yaml', 'exports'],
        '/spec/export/intacct-preview.yaml' => ['export/intacct-preview.yaml', 'exports'],
        '/spec/common/starter-api.yaml' => ['common/starter-api.yaml', 'users'],
        '/spec/common/security.yaml' => ['common/security.yaml', null],
        '/spec/common/errors.yaml' => ['common/errors.yaml', null],
    ];
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    if ($user === null) {
        http_response_code(401);
        return;
    }
    if (!isset($documents[$path])) {
        http_response_code(404);
        return;
    }
    [$file, $permission] = $documents[$path];
    if ($permission !== null && !intelliFlowCan($user, $permission, 'read')) {
        http_response_code(403);
        return;
    }
    if ($method !== 'GET' && $method !== 'HEAD') {
        http_response_code(405);
        header('Allow: GET, HEAD');
        return;
    }
    $document = @file_get_contents(dirname(__DIR__, 3) . '/openapi/' . $file);
    if ($document === false) {
        http_response_code(500);
        return;
    }
    header('Content-Type: application/yaml; charset=utf-8');
    if ($method === 'HEAD') {
        return;
    }
    $document = str_replace(
        ['url: /api/index.php', 'url: /ingestion/index.php/api'],
        ['url: ' . intelliFlowUrl('/api/index.php'), 'url: ' . intelliFlowUrl('/ingestion/index.php/api')],
        $document
    );
    echo $document;
}