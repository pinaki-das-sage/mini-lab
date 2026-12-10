<?php
/**
 * Purpose: Serves only the allowlisted OpenAPI documents to Swagger UI.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/common/view/web.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo "Only GET is supported.\n";
    exit;
}

$documents = [
    'openapi.yaml' => 'openapi/openapi.yaml',
    'common/errors.yaml' => 'openapi/common/errors.yaml',
    'common/security.yaml' => 'openapi/common/security.yaml',
    'common/starter-api.yaml' => 'openapi/common/starter-api.yaml',
    'master_data/master-data.yaml' => 'openapi/master_data/master-data.yaml',
    'ingestion/upload.yaml' => 'openapi/ingestion/upload.yaml',
    'ingestion/extraction.yaml' => 'openapi/ingestion/extraction.yaml',
    'approvals/approvals.yaml' => 'openapi/approvals/approvals.yaml',
    'export/dashboards.yaml' => 'openapi/export/dashboards.yaml',
    'export/intacct-preview.yaml' => 'openapi/export/intacct-preview.yaml',
];
$requested = trim($_SERVER['PATH_INFO'] ?? '', '/');
if (!isset($documents[$requested])) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo "OpenAPI document not found.\n";
    exit;
}

$contents = file_get_contents(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $documents[$requested]));
if ($contents === false) {
    error_log('Unable to read allowlisted OpenAPI document: ' . $requested);
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo "OpenAPI document could not be read.\n";
    exit;
}

if ($requested === 'openapi.yaml') {
    $serverUrl = intelliFlowUrl('/api/index.php');
    $contents = preg_replace_callback(
        '/(^\s*-\s+url:\s*)\/api\/index\.php\s*$/m',
        static fn (array $match): string => $match[1] . $serverUrl,
        $contents,
        1,
        $replacements
    );
    if ($contents === null || $replacements !== 1) {
        error_log('Unable to apply the configured API base path to OpenAPI server definition.');
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo "OpenAPI server configuration could not be prepared.\n";
        exit;
    }
}

header('Content-Type: application/yaml; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
echo $contents;
