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
if (($_GET['view'] ?? null) === 'vendor') {
    if (!intelliFlowCan($user, 'vendors', 'read')) {
        http_response_code(403);
        intelliFlowRender('error.tpl', [
            'user' => $user,
            'title' => 'Access denied',
            'message' => 'You do not have permission to read vendors.',
        ]);
        return;
    }
    $source = $_GET['source'] ?? 'oracle';
    $key = $_GET['key'] ?? null;
    $pattern = match ($source) {
        'oracle' => '/\A[1-9][0-9]{0,11}\z/',
        'intacct' => '/\A[A-Za-z0-9_-]{1,50}\z/',
        default => null,
    };
    if (!is_string($key) || $pattern === null || preg_match($pattern, $key) !== 1) {
        http_response_code(422);
        intelliFlowRender('error.tpl', [
            'user' => $user,
            'title' => 'Vendor details',
            'message' => 'Provide a valid vendor identifier and source.',
        ]);
        return;
    }
    intelliFlowRender('master_data/vendor_details.tpl', [
        'user' => $user,
        'title' => 'Vendor Details',
        'vendor_source' => $source,
        'vendor_api_url' => intelliFlowUrl('/api/index.php/master_data/vendors/' . rawurlencode($key)) . '?source=' . $source,
    ]);
    return;
}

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
