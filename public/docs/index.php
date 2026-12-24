<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
require_once dirname(__DIR__, 2) . '/app/common/view/openapi.php';

$path = $_SERVER['PATH_INFO'] ?? '';
if ($path === '') {
    http_response_code(404);
    exit;
}

$publicDocuments = [
    '/spec/ingestion/openapi.yaml' => 'ingestion/openapi.yaml',
    '/spec/ingestion/upload.yaml' => 'ingestion/upload.yaml',
    '/spec/ingestion/extraction.yaml' => 'ingestion/extraction.yaml',
    '/spec/ingestion/users.yaml' => 'ingestion/users.yaml',
    '/spec/common/security.yaml' => 'common/security.yaml',
    '/spec/common/errors.yaml' => 'common/errors.yaml',
    '/spec/common/starter-api.yaml' => 'common/starter-api.yaml',
];
if (isset($publicDocuments[$path])) {
    header('Cache-Control: public, max-age=300');
    header('X-Content-Type-Options: nosniff');
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
        http_response_code(405);
        header('Allow: GET, HEAD');
        exit;
    }

    $file = dirname(__DIR__, 2) . '/openapi/' . $publicDocuments[$path];
    $document = file_get_contents($file);
    if ($document === false) {
        http_response_code(500);
        exit;
    }

    $configuredBasePath = trim(intelliFlowEnv('APP_BASE_PATH'));
    if ($configuredBasePath !== '') {
        $basePath = intelliFlowBasePath();
    } else {
        $script = $_SERVER['SCRIPT_NAME'] ?? '';
        $suffix = '/docs/index.php';
        $basePath = str_ends_with($script, $suffix)
            ? rtrim(substr($script, 0, -strlen($suffix)), '/')
            : intelliFlowBasePath();
        if ($basePath !== '' && (!preg_match('#^/[a-zA-Z0-9._~/-]+$#D', $basePath) || str_contains($basePath, '..'))) {
            http_response_code(500);
            exit;
        }
    }

    $document = str_replace(
        ['url: /ingestion/index.php/api', 'url: /api/index.php'],
        ['url: ' . $basePath . '/ingestion/index.php/api', 'url: ' . $basePath . '/api/index.php'],
        $document
    );
    header('Content-Type: application/yaml; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $document;
    }
    exit;
}

$user = intelliFlowCurrentUser();
session_write_close();
if ($path !== '/catalog') {
    intelliFlowServeOpenApi($path, $user);
    exit;
}

header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
if ($user === null) {
    http_response_code(401);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}
$choices = array_filter(intelliFlowOpenApiCatalog(), static fn(array $spec): bool => intelliFlowCan($user, $spec['permission'], 'read'));
if ($choices === []) {
    http_response_code(403);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
echo json_encode($choices);