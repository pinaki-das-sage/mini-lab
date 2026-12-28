<?php
/**
 * Purpose: Displays the administrator-only user management interface.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
$user = intelliFlowRequireUser();
if (!intelliFlowCan($user, 'users', 'read')) {
    http_response_code(403);
    intelliFlowRender('error.tpl', ['title' => 'Access denied', 'user' => $user, 'message' => 'Only administrators can manage users.']);
    exit;
}
$objects = intelliFlowObjects();
$objectActions = [];
foreach (array_keys($objects) as $object) {
    $objectActions[$object] = array_fill_keys(intelliFlowObjectActions($object), true);
}
intelliFlowRender('users.tpl', ['title' => 'Users', 'user' => $user, 'objects' => $objects,
    'actions' => intelliFlowActions(), 'object_actions' => $objectActions,
    'approval_objects' => array_fill_keys(intelliFlowApprovalLevelObjects(), true), 'approval_action' => intelliFlowApprovalLevelAction()]);
