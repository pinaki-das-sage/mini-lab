<?php
declare(strict_types=1);

function intelliFlowExportVendorSpendApi(array $user, string $method): void
{
    if (!intelliFlowCan($user, 'exports', 'read')) {
        apiReply(403, ['error' => 'Export read permission required.']);
    }
    if ($method !== 'GET') {
        apiReply(405, ['error' => 'Method not allowed.']);
    }
    require_once __DIR__ . '/vendor_spend.php';
    $status = $_GET['status'] ?? '';
    if (!is_string($status) || ($status !== '' && !array_key_exists($status, intelliFlowInvoiceStatuses()))) {
        apiReply(422, ['error' => 'Invalid invoice status.']);
    }
    apiReply(200, ['currency' => 'USD', 'vendors' => intelliFlowVendorSpend(intelliFlowDatabase(), 'USD', $status === '' ? null : $status)]);
}
