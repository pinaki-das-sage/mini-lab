<?php
declare(strict_types=1);

function intelliFlowServeExportOpenApi(string $path): void
{
    $files = [
        '/spec/export/openapi.yaml' => 'export/openapi.yaml',
        '/spec/export/ap.yaml' => 'export/ap.yaml',
        '/spec/export/dashboards.yaml' => 'export/dashboards.yaml',
        '/spec/common/security.yaml' => 'common/security.yaml',
        '/spec/common/errors.yaml' => 'common/errors.yaml',
    ];
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    if (!isset($files[$path])) {
        http_response_code(404);
        return;
    }
    if ($method !== 'GET' && $method !== 'HEAD') {
        http_response_code(405);
        header('Allow: GET, HEAD');
        return;
    }
    $document = file_get_contents(dirname(__DIR__, 3) . '/openapi/' . $files[$path]);
    if ($document === false) {
        http_response_code(500);
        return;
    }
    header('Content-Type: application/yaml; charset=utf-8');
    if ($method === 'HEAD') {
        return;
    }
    if ($files[$path] === 'export/openapi.yaml') {
        $document = str_replace('url: /api/index.php', 'url: ' . intelliFlowUrl('/api/index.php'), $document);
    }
    echo $document;
}
