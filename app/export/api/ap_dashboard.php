<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/services/ap_dashboard.php';

function intelliFlowApDashboardApi(array $user, string $method, string $operation, string $invoiceId = ''): void
{
    if (!intelliFlowCan($user, 'exports', 'read')) {
        apiReply(403, ['error' => 'Export read permission required.']);
    }
    if ($method !== 'GET') {
        header('Allow: GET');
        apiReply(405, ['error' => 'Method not allowed.']);
    }
    if ($operation === 'invoice') {
        if (!apValidId($invoiceId)) {
            apiReply(422, ['error' => 'Invalid invoice ID.']);
        }
        $details = apInvoiceDetails(intelliFlowDatabase(), $invoiceId);
        if ($details === null) {
            apiReply(404, ['error' => 'Invoice was not found.']);
        }
        apiReply(200, $details);
    }
    try {
        $filters = apFilters($_GET);
        $section = $_GET['section'] ?? 'report';
        if (!is_string($section) || !in_array($section, ['report', 'invoices'], true)) {
            throw new InvalidArgumentException('Invalid report section.');
        }
    } catch (InvalidArgumentException $exception) {
        apiReply(422, ['error' => $exception->getMessage()]);
    }
    $db = intelliFlowDatabase();
    if ($operation === 'dashboard') {
        apiReply(200, $section === 'invoices'
            ? apInvoicePage($db, $filters, !array_key_exists('currency', $_GET))
            : apDashboard($db, $filters, !array_key_exists('currency', $_GET)));
    }

    // Read before writing headers so query failures still use the shared JSON error path.
    if (!array_key_exists('currency', $_GET)) {
        $preferred = $db->selectOne("SELECT TRIM(CURRENCY_CODE) AS CODE FROM INVOICES
            ORDER BY CASE WHEN CURRENCY_CODE = 'USD' THEN 0 ELSE 1 END, CURRENCY_CODE FETCH FIRST 1 ROW ONLY");
        $filters['currency'] = $preferred['CODE'] ?? $filters['currency'];
    }
    $approvalTime = in_array($filters['flag'], ['aging', 'exceptions'], true)
        ? apApprovalLogColumns($db)['time'] : null;
    [$sql, $binds] = apInvoiceListSql($filters, null, $approvalTime);
    $rows = $db->select($sql . ' FETCH FIRST 50001 ROWS ONLY', $binds);
    if (count($rows) > 50000) {
        apiReply(422, ['error' => 'CSV is limited to 50,000 invoices. Narrow the filters and try again.']);
    }
    $stream = fopen('php://output', 'wb');
    if ($stream === false) {
        throw new RuntimeException('Could not open CSV output.');
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ap-invoices.csv"');
    header('Cache-Control: no-store');
    apWriteCsv($stream, $rows);
    fclose($stream);
    exit;
}
