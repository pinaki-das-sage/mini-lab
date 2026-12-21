<?php
/**
 * Purpose: Exposes session authentication and administrator-only JSON user CRUD.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';

function apiReply(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function apiBody(): array
{
    $raw = file_get_contents('php://input');
    try { $decoded = json_decode($raw === false ? '' : $raw, false, 512, JSON_THROW_ON_ERROR); }
    catch (JsonException $exception) { throw new UserValidationException('Provide a valid JSON object.'); }
    if (!$decoded instanceof stdClass) {
        throw new UserValidationException('Provide a JSON object.');
    }
    return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
}

/** Keep an empty permissions collection as a JSON object for API clients. */
function apiUser(array $user): array
{
    $user['permissions'] = (object) $user['permissions'];
    return $user;
}

try {
    intelliFlowStartSession();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $path = trim($_SERVER['PATH_INFO'] ?? '', '/');

    if ($path === 'session' && $method === 'POST') {
        $body = apiBody();
        if (!is_string($body['username'] ?? null) || !is_string($body['password'] ?? null)) {
            throw new UserValidationException('Provide username and password.');
        }
        $user = intelliFlowUserService()->authenticate($body['username'], $body['password']);
        if ($user === null) { apiReply(401, ['error' => 'Invalid username or password.']); }
        intelliFlowSignIn($user);
        apiReply(200, ['user' => apiUser($user), 'csrf_token' => $_SESSION['csrf']]);
    }

    $user = intelliFlowCurrentUser();
    if ($user === null) { apiReply(401, ['error' => 'Sign in first.']); }
    if ($path === 'session' && $method === 'GET') {
        apiReply(200, ['user' => apiUser($user), 'csrf_token' => $_SESSION['csrf']]);
    }
    if ($path === 'session' && $method === 'DELETE') {
        if (!intelliFlowValidCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) { apiReply(403, ['error' => 'Invalid CSRF token.']); }
        intelliFlowSignOut();
        apiReply(200, ['message' => 'Signed out.']);
    }
    if ($path === 'export/vendor-spend') {
        require_once dirname(__DIR__, 2) . '/app/export/api/vendor_spend.php';
        intelliFlowExportVendorSpendApi($user, $method);
    }
    if (in_array($path, ['export/dashboard', 'export/dashboard/csv'], true)) {
        require_once dirname(__DIR__, 2) . '/app/export/api/ap_dashboard.php';
        intelliFlowApDashboardApi($user, $method, $path === 'export/dashboard' ? 'dashboard' : 'csv');
    }
    if (preg_match('#^export/invoices/([^/]+)/intacct-preview$#D', $path, $invoicePath)) {
        require_once dirname(__DIR__, 2) . '/app/export/api/intacct_preview.php';
        intelliFlowIntacctPreviewApi($user, $method, $invoicePath[1]);
    }
    if (preg_match('#^export/invoices/([^/]+)$#D', $path, $invoicePath)) {
        require_once dirname(__DIR__, 2) . '/app/export/api/ap_dashboard.php';
        intelliFlowApDashboardApi($user, $method, 'invoice', $invoicePath[1]);
    }
    if (!intelliFlowCan($user, 'users', 'read')) { apiReply(403, ['error' => 'Only administrators can manage users.']); }
    if (in_array($method, ['POST', 'PUT', 'DELETE'], true) && !intelliFlowValidCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
        apiReply(403, ['error' => 'Invalid CSRF token.']);
    }
    if ($path === 'objects' && $method === 'GET') {
        apiReply(200, ['objects' => intelliFlowObjects(), 'actions' => intelliFlowActions()]);
    }
    $service = intelliFlowUserService();
    if ($path === 'users' && $method === 'GET') { apiReply(200, ['users' => array_map('apiUser', $service->listUsers())]); }
    if ($path === 'users' && $method === 'POST') { apiReply(201, ['user' => apiUser($service->create(apiBody()))]); }
    if (preg_match('#^users/([1-9][0-9]{0,11})$#D', $path, $match)) {
        $id = (int) $match[1];
        if ($method === 'GET') { apiReply(200, ['user' => apiUser($service->getUser($id))]); }
        if ($method === 'PUT') { apiReply(200, ['user' => apiUser($service->update($id, apiBody()))]); }
        if ($method === 'DELETE') { $service->delete($id); apiReply(200, ['message' => 'User deleted.']); }
        apiReply(405, ['error' => 'Method not allowed.']);
    }
    if ($path === 'users' || $path === 'session' || $path === 'objects') { apiReply(405, ['error' => 'Method not allowed.']); }
    apiReply(404, ['error' => 'Endpoint not found.']);
} catch (UserValidationException $exception) {
    apiReply(422, ['error' => $exception->getMessage()]);
} catch (UserNotFoundException $exception) {
    apiReply(404, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('API request failed: ' . $exception->getMessage());
    apiReply(500, ['error' => 'Request failed. Check the application configuration and server log.']);
}
