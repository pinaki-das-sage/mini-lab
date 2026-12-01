<?php
/**
 * Purpose: Renders the Approvals team starter page with the shared Smarty template.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
$user = intelliFlowRequireUser();
intelliFlowRender('module.tpl', [
    'user' => $user,
    'title' => 'Approvals',
    'team' => 'Team 3',
    'heading' => 'Approval and GL Coding',
    'description' => 'Approval decisions should update the invoice status and audit log in one transaction.',
    'exercise' => 'Implement a guarded approval transition with a matching audit event.',
]);
