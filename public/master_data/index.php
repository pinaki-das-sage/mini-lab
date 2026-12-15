<?php
/**
 * Purpose: Renders the permission-aware Master Data management interface.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
$user = intelliFlowRequireUser();
intelliFlowRender('master_data/master_data.tpl', [
    'user' => $user,
    'title' => 'Master Data',
    'permissions' => [
        'vendors' => [
            'read' => intelliFlowCan($user, 'vendors', 'read'),
            'create' => intelliFlowCan($user, 'vendors', 'create'),
        ],
        'gl_accounts' => [
            'read' => intelliFlowCan($user, 'gl_accounts', 'read'),
        ],
    ],
]);
