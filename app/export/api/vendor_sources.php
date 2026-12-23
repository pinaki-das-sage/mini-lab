<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/services/vendor_sources.php';
require_once dirname(__DIR__, 2) . '/master_data/api/IntacctClient.php';

function intelliFlowDashboardVendorApi(array $user, string $method): void
{
    if (!intelliFlowCan($user, 'exports', 'read') || !intelliFlowCan($user, 'vendors', 'read')) {
        apiReply(403, ['error' => 'Export and vendor read permissions are required.']);
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        apiReply(405, ['error' => 'Method not allowed.']);
    }
    // The client manages the signed-in user's Intacct token and caches successful reads.
    try {
        $client = new IntacctClient((int) $user['id']);
        $catalog = $client->queryForListing('accounts-payable/vendor', ['key', 'id', 'name'], false);
    } catch (IntacctException $exception) {
        apiReply(503, ['error' => 'Sage Intacct vendors could not be loaded.']);
    }
    apiReply(200, ['vendors' => apIntacctVendorOptions(intelliFlowDatabase(), $catalog)]);
}
