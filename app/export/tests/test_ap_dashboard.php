<?php
declare(strict_types=1);

require_once __DIR__ . '/ap_fixture.php';
require_once dirname(__DIR__) . '/services/ap_dashboard.php';

function checkAp(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = intelliFlowDatabase();
$dashboard = static fn(array $filters = []): array => apDashboard($db, apFilters($filters), !isset($filters['currency']));

$data = $dashboard();
checkAp($data['currency'] === 'USD' && $data['summary']['INVOICE_COUNT'] === 21, 'Default currency and count');
checkAp($data['summary']['TOTAL_VALUE'] === 206, 'Single-currency value');
checkAp($data['summary']['GL_COUNT'] === 2 && $data['summary']['LINE_VALUE'] === 145, 'GL summaries');
checkAp(count($data['invoices']) === 15 && $data['pages'] === 2, 'Pagination');
checkAp($dashboard(['page' => '99'])['page'] === 2, 'Page clamps to result count');
checkAp($dashboard(['currency' => 'EUR'])['summary']['TOTAL_VALUE'] === 800, 'Explicit currency');
$all = $dashboard(['currency' => 'all']);
checkAp($all['summary']['INVOICE_COUNT'] === 22 && $all['summary']['TOTAL_VALUE'] === null
    && array_column($all['currencyMix'], 'TOTAL_VALUE', 'CODE') === ['USD' => 206, 'EUR' => 800], 'Currencies stay separate');
checkAp($dashboard(['type' => 'invoice'])['summary']['INVOICE_COUNT'] === 21, 'Invoice documents');
checkAp($dashboard(['type' => 'expense'])['invoices'] === [], 'No invented expense documents');
checkAp((float) $data['cycle']['MEDIAN_APPROVAL_DAYS'] === 1.0, 'Recorded approval cycle');
checkAp($dashboard(['flag' => 'aging'])['summary']['INVOICE_COUNT'] === 1, 'Approval aging queue');
checkAp($dashboard(['flag' => 'retry'])['summary']['INVOICE_COUNT'] === 1, 'Export retry queue');
checkAp($dashboard(['vendor' => '1'])['summary']['TOTAL_VALUE'] === 126, 'Vendor filter');
checkAp($dashboard(['gl' => '1'])['summary']['TOTAL_VALUE'] === 110, 'GL filter must not duplicate invoice totals');
checkAp($dashboard(['gl' => '1'])['summary']['LINE_VALUE'] === 40, 'GL totals include selected lines only');
checkAp($dashboard(['gl' => 'unassigned'])['summary']['TOTAL_VALUE'] === 45, 'Unassigned GL filter');
checkAp($dashboard(['from' => '2025-05-04', 'to' => '2025-05-04'])['summary']['TOTAL_VALUE'] === 110, 'Inclusive date with time');
checkAp($dashboard(['q' => 'ARC'])['summary']['INVOICE_COUNT'] === 1, 'Case-insensitive reference search');
checkAp($dashboard(['q' => '%'])['summary']['INVOICE_COUNT'] === 0, 'Literal search');
checkAp($dashboard(['status' => 'PENDING_APPROVAL', 'approval' => 'OTHER'])['invoices'] === [], 'Intersecting filters');
checkAp($dashboard(['approval' => 'OTHER'])['summary']['TOTAL_VALUE'] === 16, 'Other workflow states');
checkAp($dashboard(['flag' => 'ready'])['summary']['INVOICE_COUNT'] === 1, 'Export readiness');
checkAp($dashboard(['flag' => 'exceptions'])['summary']['INVOICE_COUNT'] === 20, 'Exception filter');
checkAp($dashboard(['sort' => 'amount', 'direction' => 'asc'])['invoices'][0]['TOTAL_AMOUNT'] === 0, 'Amount sorting');
checkAp($dashboard(['group' => 'week'])['trend'][0]['PERIOD_START'] === '2025-02-24', 'ISO-week grouping');
checkAp($dashboard(['group' => 'day'])['trend'][0]['PERIOD_START'] === '2025-03-01', 'Daily grouping');
checkAp($dashboard(['group' => 'month'])['trend'][0]['PERIOD_START'] === '2025-03-01', 'Monthly grouping');
foreach ([['from' => '2025-02-29'], ['from' => '2025-05-05', 'to' => '2025-05-04'],
    ['status' => ['APPROVED']], ['sort' => 'status SQL'], ['gl' => '1 OR 1=1']] as $invalid) {
    try {
        apFilters($invalid);
        throw new RuntimeException('Invalid filter was accepted.');
    } catch (InvalidArgumentException) {
        // API converts invalid filters to HTTP 422.
    }
}
[$sql, $binds] = apInvoiceListSql(apFilters(['q' => "anything' SQL"]));
checkAp(!str_contains($sql, $binds['search']), 'Search text must remain a bind');
[$sql, $binds] = apInvoiceListSql(apFilters(['status' => 'PENDING_APPROVAL']));
$csv = fopen('php://memory', 'wb+');
apWriteCsv($csv, $db->select($sql, $binds));
rewind($csv);
checkAp(str_contains(stream_get_contents($csv), "'=FORMULA"), 'CSV spreadsheet formula neutralized');
fclose($csv);
$detail = apInvoiceDetails($db, '1');
checkAp(count($detail['items']) === 3 && $detail['history'][0]['ACTION_TYPE'] === 'APPROVED', 'Details and history');
checkAp(apInvoiceDetails($db, '999') === null, 'Missing records remain missing');
$deployedDb = new ApFixture(true);
$deployed = apDashboard($deployedDb, apFilters(['currency' => 'all']), false);
checkAp($deployed === $all, 'Deployed approval-log columns preserve dashboard totals and cycle time');
$aging = apDashboard($deployedDb, apFilters(['flag' => 'aging']), false);
checkAp($aging['summary']['INVOICE_COUNT'] === 1, 'Deployed approval-log columns support aging and pagination');
checkAp(apInvoiceDetails($deployedDb, '1')['history'] === $detail['history'], 'Details preserve the approval history contract');
$exportFilters = apFilters(['flag' => 'exceptions']);
[$sql, $binds] = apInvoiceListSql($exportFilters, null, apApprovalLogColumns($deployedDb)['time']);
checkAp(count($deployedDb->select($sql, $binds)) === 20, 'Deployed approval-log columns support filtered CSV');
echo "AP dashboard filtering, aggregation, drill-down, validation, sorting, pagination and CSV checks passed.\n";

