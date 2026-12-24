<?php
/**
 * Purpose: Authenticates local users and renders the Smarty login page.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
intelliFlowStartSession();
$error = '';
$username = '';
$returnTo = intelliFlowSwaggerReturnUrl($_GET['return_to'] ?? null);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $returnTo = intelliFlowSwaggerReturnUrl($_POST['return_to'] ?? null);
    if (!intelliFlowValidCsrf($_POST['csrf'] ?? null)) {
        $error = 'The form expired. Please try again.';
    } else {
        try {
            $user = intelliFlowUserService()->authenticate($username, $password);
            if ($user !== null) {
                intelliFlowSignIn($user);
                header('Location: ' . ($returnTo ?? intelliFlowUrl('/index.php')));
                exit;
            }
            $error = 'Invalid username or password.';
        } catch (Throwable $exception) {
            error_log('Login failed: ' . $exception->getMessage());
            $error = 'Unable to connect. Check that the database and migrations are ready.';
        }
    }
}
intelliFlowRender('login.tpl', [
    'title' => 'Sign in',
    'user' => null,
    'username' => $username,
    'error' => $error,
    'return_to' => $returnTo ?? '',
]);
