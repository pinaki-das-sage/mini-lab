<?php
/**
 * Purpose: Renders the Finance Export team starter page with the shared Smarty template.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
$user = intelliFlowRequireUser();
intelliFlowRender('module.tpl', [
    'user' => $user,
    'title' => 'Finance Export',
    'team' => 'Team 4',
    'heading' => 'Finance Dashboard and Export',
    'description' => 'Use development data to explore status, vendor, amount and approval metrics.',
    'exercise' => 'Render approved-invoice metrics, then create a JSON payload preview without sending it.',
]);
