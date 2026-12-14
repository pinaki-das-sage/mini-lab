<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
require_once dirname(__DIR__, 2) . '/app/common/view/openapi.php';

$path = $_SERVER['PATH_INFO'] ?? '';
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
