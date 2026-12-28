<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
require_once dirname(__DIR__, 2) . '/app/common/view/openapi.php';

$path = $_SERVER['PATH_INFO'] ?? '';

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

if ($path !== '') {
    $user = intelliFlowCurrentUser();
    session_write_close();
    intelliFlowServeOpenApi($path, $user);
    exit;
}

$user = intelliFlowRequireUser();
$catalog = intelliFlowOpenApiCatalog();
$choices = array_filter($catalog, static fn(array $spec): bool => intelliFlowCan($user, $spec['permission'], 'read'));
$selected = $_GET['spec'] ?? array_key_first($choices);
if (isset($_GET['spec']) && (!is_string($selected) || !isset($catalog[$selected]))) {
    http_response_code(404);
    intelliFlowRender('error.tpl', ['user' => $user, 'title' => 'Page not found', 'message' => 'Unknown API specification.']);
    exit;
}
if ($selected === null || !isset($choices[$selected])) {
    http_response_code(403);
    intelliFlowRender('error.tpl', ['user' => $user, 'title' => 'Access denied', 'message' => 'API documentation requires a corresponding read permission.']);
    exit;
}
intelliFlowRender('api_docs.tpl', [
    'user' => $user, 'title' => 'API documentation', 'specifications' => $choices, 'selected' => $selected,
]);
