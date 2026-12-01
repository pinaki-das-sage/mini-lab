<?php
/**
 * Purpose: Renders the Ingestion team starter page with the shared Smarty template.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
$user = intelliFlowRequireUser();
intelliFlowRender('module.tpl', [
    'user' => $user,
    'title' => 'Ingestion',
    'team' => 'Team 2',
    'heading' => 'Ingestion and AI Engine',
    'description' => 'Build a browser upload flow, keeping provider calls and API credentials on the server.',
    'exercise' => 'Define the extraction JSON contract, then let a reviewer confirm the extracted values.',
]);
