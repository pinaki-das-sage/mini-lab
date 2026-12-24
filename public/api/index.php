<?php
/**
 * Purpose: Exposes session authentication, administrator-only JSON user CRUD, and team API routes.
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
    // Team routes check their own object permissions.
    if ($path === 'master_data' || str_starts_with($path, 'master_data/')) {
        require_once dirname(__DIR__, 2) . '/app/master_data/api/APIHandler.php';
        [$status, $reply] = APIHandler::handle($method, $path, $user);
        apiReply($status, $reply);
    }

    if (str_starts_with($path, 'approvals/')) {
        $routes = dirname(__DIR__, 2) . '/app/approvals/api/routes.php';
        if (!is_file($routes)) {
            apiReply(404, ['error' => 'Endpoint not found.']);
        }
        require_once $routes;
        [$status, $reply] = intelliFlowApprovalsApi(
            intelliFlowApprovalService(), $method, $path, $_GET, $user,
            intelliFlowValidCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null), 'apiBody'
        );
        apiReply($status, $reply);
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
    if (preg_match('#^users(?:/([1-9][0-9]{0,11})(?:/(update|delete))?)?$#D', $path, $match)) {
        $id = isset($match[1]) ? (int) $match[1] : null;
        $action = $match[2] ?? null;
        $allowedMethods = $id === null ? ['GET', 'POST'] : ($action === null ? ['GET'] : ['POST']);
        if (!in_array($method, $allowedMethods, true)) {
            header('Allow: ' . implode(', ', $allowedMethods));
            apiReply(405, ['error' => 'Method not allowed.']);
        }
        if ($method === 'POST' && !intelliFlowValidCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
            apiReply(403, ['error' => 'Invalid CSRF token.']);
        }

        $service = intelliFlowUserService();
        if ($method === 'GET') {
            if ($id === null) { apiReply(200, ['users' => array_map('apiUser', $service->listUsers())]); }
            apiReply(200, ['user' => apiUser($service->getUser($id))]);
        }
        if ($id === null) { apiReply(201, ['user' => apiUser($service->create(apiBody()))]); }
        if ($action === 'update') { apiReply(200, ['user' => apiUser($service->update($id, apiBody()))]); }
        $service->delete($id);
        apiReply(200, ['message' => 'User deleted.']);
    }
    if (in_array($method, ['POST', 'PUT', 'DELETE'], true) && !intelliFlowValidCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
        apiReply(403, ['error' => 'Invalid CSRF token.']);
    }
    if ($path === 'objects' && $method === 'GET') {
        apiReply(200, ['objects' => intelliFlowObjects(), 'actions' => intelliFlowActions()]);
    }
    if ($path === 'session' || $path === 'objects') { apiReply(405, ['error' => 'Method not allowed.']); }
    apiReply(404, ['error' => 'Endpoint not found.']);
} catch (UserValidationException $exception) {
    apiReply(422, ['error' => $exception->getMessage()]);
} catch (UserNotFoundException $exception) {
    apiReply(404, ['error' => $exception->getMessage()]);
} catch (Throwable $exception) {
    error_log('API request failed: ' . $exception->getMessage());
    apiReply(500, ['error' => 'Request failed. Check the application configuration and server log.']);
}
