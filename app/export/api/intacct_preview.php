<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/services/intacct_preview.php';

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
    $preview = apIntacctPreview(intelliFlowDatabase(), $invoiceId);
    if ($preview === null) {
        apiReply(404, ['error' => 'Invoice was not found.']);
    }
    if ($preview['invoice']['STATUS'] !== 'APPROVED') {
        apiReply(409, ['error' => 'This bill must be approved before export.']);
    }
    apiReply(200, $preview);
}
