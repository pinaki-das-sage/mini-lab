<?php
/**
 * Purpose: Displays the authenticated IntelliFlow Hub dashboard.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/common/view/web.php';
$user = intelliFlowRequireUser();
intelliFlowRender('home.tpl', ['title' => 'Dashboard', 'user' => $user]);
