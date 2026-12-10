<?php
/**
 * Purpose: Renders the approval queue for the signed-in approver's level.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
$user = intelliFlowRequireUser();
$levels = array_values(array_filter([1, 2], fn (int $level) => intelliFlowCanApproveAtLevel($user, $level)));
if (!intelliFlowCan($user, 'approvals', 'read') || $levels === []) {
    http_response_code(403);
    intelliFlowRender('error.tpl', ['title' => 'Access denied', 'user' => $user, 'message' => 'You need Approvals: Read and an approval level to use this page.']);
    exit;
}
$requested = (int) ($_GET['level'] ?? $levels[0]);
$level = in_array($requested, $levels, true) ? $requested : $levels[0];
intelliFlowRender('approvals/queue.tpl', ['title' => 'Level ' . $level . ' approvals', 'user' => $user, 'level' => $level,
    'can_decide' => intelliFlowCan($user, 'approvals', 'update')]);
