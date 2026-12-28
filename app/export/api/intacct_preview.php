<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/services/intacct_preview.php';
require_once dirname(__DIR__) . '/services/intacct_identifiers.php';
require_once dirname(__DIR__, 2) . '/master_data/services/IntacctMasterDataService.php';

function intelliFlowIntacctPreviewApi(array $user, string $method, string $invoiceId): void
{
    if (!intelliFlowCan($user, 'exports', 'read')) {
        apiReply(403, ['error' => 'Export read permission required.']);
    }
    if (!intelliFlowCan($user, 'vendors', 'read') || !intelliFlowCan($user, 'gl_accounts', 'read')) {
        apiReply(403, ['error' => 'Vendor and GL account read permissions are required to verify Intacct identifiers.']);
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        apiReply(405, ['error' => 'Method not allowed.']);
    }
    if (!apValidId($invoiceId)) {
        apiReply(422, ['error' => 'Invalid invoice ID.']);
    }
    $master = new IntacctMasterDataService(intelliFlowMasterDataService(), new IntacctClient((int) $user['id']));
    try {
        $preview = apIntacctPreview(intelliFlowDatabase(), $invoiceId,
            static fn(array $invoice, array $lines): array => apResolveIntacctIdentifiers($invoice, $lines, $master));
    } catch (IntacctException $exception) {
        apiReply(503, ['error' => 'Could not verify Intacct vendor and GL identifiers. Try again when Master Data is available.']);
    }
    if ($preview === null) {
        apiReply(404, ['error' => 'Invoice was not found.']);
    }
    if ($preview['invoice']['STATUS'] !== 'APPROVED') {
        apiReply(409, ['error' => 'This bill must be approved before export.']);
    }
    apiReply(200, $preview);
}
