<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
require_once dirname(__DIR__, 2) . '/app/common/view/openapi.php';

$path = $_SERVER['PATH_INFO'] ?? '';
if ($path === '') {
    http_response_code(404);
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
$choices = array_filter(intelliFlowOpenApiCatalog(), static fn(array $spec): bool => intelliFlowCanReadOpenApi($user, $spec['permission']));
if ($choices === []) {
    http_response_code(403);
    exit;
}
header('Content-Type: application/json; charset=utf-8');
echo json_encode($choices);
