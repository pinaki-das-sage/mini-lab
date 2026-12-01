<?php
/**
 * Purpose: Ends the current local application session.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
intelliFlowStartSession();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !intelliFlowValidCsrf($_POST['csrf'] ?? null)) {
    http_response_code(403);
    exit('Invalid sign-out request.');
}
intelliFlowSignOut();
header('Location: ' . intelliFlowUrl('/login/index.php'));
