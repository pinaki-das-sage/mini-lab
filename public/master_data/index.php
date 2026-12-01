<?php
/**
 * Purpose: Renders the Master Data team starter page with the shared Smarty template.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
$user = intelliFlowRequireUser();
intelliFlowRender('module.tpl', [
    'user' => $user,
    'title' => 'Master Data',
    'team' => 'Team 1',
    'heading' => 'Master Data',
    'description' => 'Start with vendors and GL accounts. The baseline schema keeps local IDs separate from Intacct mapping IDs.',
    'exercise' => 'Build a read-only vendor list, then add a search using bound parameters.',
]);
