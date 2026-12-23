<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/services/intacct_preview.php';
require_once dirname(__DIR__, 2) . '/master_data/api/IntacctClient.php';

function intelliFlowIntacctPreviewApi(array $user, string $method, ?string $invoiceId = null): void
{
    if (!intelliFlowCan($user, 'exports', 'read')) {
        apiReply(403, ['error' => 'Export read permission required.']);
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        apiReply(405, ['error' => 'Method not allowed.']);
    }
    if ($invoiceId === null) {
        $page = $_GET['page'] ?? '1';
        if (!is_string($page) || !preg_match('/^[1-9][0-9]{0,8}$/D', $page)) {
            apiReply(422, ['error' => 'Invalid page number.']);
        }
        apiReply(200, apIntacctReadyPage(intelliFlowDatabase(), (int) $page));
    }
    if (!apValidId($invoiceId)) {
        apiReply(422, ['error' => 'Invalid invoice ID.']);
    }
    $format = $_GET['format'] ?? 'preview';
    if (!in_array($format, ['preview', 'intacct'], true)) {
        apiReply(422, ['error' => 'Invalid export format.']);
    }
    try {
        $preview = apIntacctPreview(intelliFlowDatabase(), $invoiceId, static function (string $key) use ($user): ?string {
            if (!IntacctClient::validKey($key)) {
                return null;
            }
            try {
                $record = (new IntacctClient((int) $user['id']))->get('accounts-payable/vendor', $key);
                return trim((string) $record->id);
            } catch (IntacctException $exception) {
                if ($exception->httpStatus === 404) {
                    return null;
                }
                throw $exception;
            }
        });
    } catch (IntacctException $exception) {
        apiReply(503, ['error' => 'The Sage Intacct vendor ID could not be verified. Try again.']);
    }
    if ($preview === null) {
        apiReply(404, ['error' => 'Invoice was not found.']);
    }
    if ($preview['invoice']['STATUS'] !== 'APPROVED') {
        apiReply(409, ['error' => 'This bill must be approved before export.']);
    }
    if ($format === 'intacct') {
        if (!$preview['ready']) {
            apiReply(409, ['error' => 'The invoice is not ready for export.', 'validationErrors' => $preview['validationErrors']]);
        }
        apiReply(200, $preview['payload']);
    }
    apiReply(200, $preview);
}
