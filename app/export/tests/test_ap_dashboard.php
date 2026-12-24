<?php
declare(strict_types=1);

require_once __DIR__ . '/ap_fixture.php';
require_once dirname(__DIR__) . '/services/ap_dashboard.php';
require_once dirname(__DIR__) . '/services/intacct_preview.php';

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
checkAp($dashboard(['flag' => 'ready'])['summary']['INVOICE_COUNT'] === 0, 'Taxed bills are not payload-ready');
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


$before = $db->queries;
$page = apInvoicePage($db, apFilters(['currency' => 'all', 'page' => '2']), false);
checkAp($db->queries - $before === 2, 'Ordinary pagination uses only count and invoice queries');
checkAp($page['total'] === 22 && $page['page'] === 2 && count($page['invoices']) === 7, 'Table-only response');
checkAp($dashboard(['currency' => 'all', 'stage' => 'exported'])['summary']['INVOICE_COUNT'] === 1, 'Exported segment filters exactly exported bills');
checkAp($dashboard(['currency' => 'all', 'stage' => 'approved'])['summary']['INVOICE_COUNT'] === 1, 'Approved segment is separate from exported');
checkAp($dashboard(['currency' => 'all', 'stage' => 'open'])['summary']['INVOICE_COUNT'] === 20, 'Open segment excludes approved and exported');
$invalidCoding = new ApFixture();
$invalidCoding->execute('UPDATE INVOICE_ITEMS SET GL_ACCOUNT_ID = NULL WHERE INVOICE_ID = 1');
$detail = apInvoiceDetails($invalidCoding, '1');
checkAp((int) $detail['invoice']['READY_FOR_EXPORT'] === 0 && (int) $detail['invoice']['HAS_EXCEPTION'] === 1, 'Missing GL coding cannot also be ready');
checkAp(in_array('One or more line items need a GL account.', $detail['attentionReasons'], true), 'Missing coding has an actionable reason');
$invalidCoding->execute('DELETE FROM INVOICE_ITEMS WHERE INVOICE_ID = 1');
$detail = apInvoiceDetails($invalidCoding, '1');
checkAp((int) $detail['invoice']['READY_FOR_EXPORT'] === 0 && in_array('No line items are recorded.', $detail['attentionReasons'], true), 'Missing lines prevent readiness');
$invalidCoding->execute("UPDATE VENDORS SET INTACCT_VENDOR_ID = '   ' WHERE VENDOR_ID = 1");
checkAp((int) apInvoiceDetails($invalidCoding, '1')['invoice']['VENDOR_SETUP_REQUIRED'] === 1, 'Whitespace vendor mapping is unresolved');
checkAp(apInvoiceDetails($invalidCoding, '1')['invoice']['STATUS'] === 'APPROVED', 'Dashboard checks never change approval status');
$ranked = new ApFixture();
for ($vendorId = 3; $vendorId <= 16; $vendorId++) {
    $ranked->execute('INSERT INTO VENDORS (VENDOR_ID, VENDOR_NAME, VENDOR_CODE, INTACCT_VENDOR_ID)
        VALUES (:id, :name, :code, :external)',
        ['id' => $vendorId, 'name' => sprintf('Vendor %02d', $vendorId), 'code' => 'V' . $vendorId, 'external' => 'MAP' . $vendorId]);
    $ranked->execute("INSERT INTO INVOICES (INVOICE_ID, VENDOR_ID, INVOICE_NUMBER, INVOICE_DATE, CURRENCY_CODE, STATUS, TOTAL_AMOUNT)
        VALUES (:id, :vendor, :number, '2025-05-04', 'USD', 'DRAFT', :amount)",
        ['id' => 100 + $vendorId, 'vendor' => $vendorId, 'number' => 'RANK-' . $vendorId, 'amount' => $vendorId * 1000]);
}
$byValue = apDashboard($ranked, apFilters(['vendor_order' => 'value']), false);
checkAp((int) $byValue['vendors'][0]['VENDOR_ID'] === 16, 'Value ranking searches all vendors before limiting to twelve');
echo "Readiness, segment filtering, global vendor ranking and lightweight pagination regression checks passed.\n";

$draft = $dashboard(['status' => 'DRAFT', 'vendor' => '2', 'currency' => 'USD']);
checkAp($draft['summary']['INVOICE_COUNT'] === 17 && array_column($draft['statuses'], 'STATUS') === ['DRAFT'],
    'Draft status combines with vendor and currency in the summary and charts');
checkAp(array_unique(array_column($draft['invoices'], 'STATUS')) === ['DRAFT'], 'Draft status filters the table');

$previewDb = new ApFixture();
$queue = apFilters(['currency' => 'all', 'flag' => 'intacct_ready']);
checkAp(apInvoicePage($previewDb, $queue, false)['total'] === 0, 'Taxed bills without tax codes stay out of the Intacct queue');
$blocked = apIntacctPreview($previewDb, '1');
checkAp(!$blocked['ready'] && $blocked['payload'] === null && str_contains($blocked['validationErrors'][0], 'Tax allocation'),
    'Tax validation suppresses the payload');
checkAp(count($blocked['manualPayload']['lines']) === 3 && !isset($blocked['manualPayload']['lines'][0]['taxEntries']),
    'Manual preview preserves all lines and flags unsupported tax without inventing allocations');
$previewDb->execute("UPDATE INVOICE_ITEMS SET TAX_CODE = 'SALES_TAX' WHERE INVOICE_ID = 1");
$previewDb->execute("UPDATE INVOICE_ITEMS SET PROJECT_CODE = 'TRAINING' WHERE INVOICE_ID = 1 AND LINE_NUMBER = 3");
$previewDb->execute('UPDATE INVOICES SET TAX_AMOUNT = 10.01, TOTAL_AMOUNT = 110.01 WHERE INVOICE_ID = 1');
$taxed = apIntacctPreview($previewDb, '1');
checkAp($taxed['ready'] && apInvoicePage($previewDb, $queue, false)['total'] === 1
    && (int) apDashboard($previewDb, apFilters(['currency' => 'all']), false)['summary']['READY_COUNT'] === 1,
    'A reconciled taxed bill is ready in the preview, dashboard, and queue');
$entries = array_map(static fn(array $line): array => $line['taxEntries'][0], $taxed['payload']['lines']);
checkAp($taxed['payload']['referenceNumber'] === 'ref-arc' && $taxed['payload']['term'] === ['id' => 'NET30']
    && $taxed['payload']['isTaxInclusive'] === false
    && $taxed['payload']['lines'][2]['dimensions'] === ['project' => ['id' => 'TRAINING']]
    && $taxed['manualPayload'] === null, 'Create Bill maps the source reference, vendor term, tax mode and project');
checkAp(array_column($entries, 'txnTaxAmount') === ['2.00', '2.00', '6.01']
    && $entries[2]['purchasingTaxDetail'] === ['id' => 'SALES_TAX'], 'Allocated tax preserves the recorded total to the cent');
$previewDb->execute("UPDATE INVOICE_ITEMS SET TAX_CODE = 'OTHER_TAX' WHERE INVOICE_ID = 1 AND LINE_NUMBER = 1");
checkAp(!apIntacctPreview($previewDb, '1')['ready'] && apInvoicePage($previewDb, $queue, false)['total'] === 0,
    'Mixed tax codes require explicit allocations and remain out of the queue');
$previewDb->execute('UPDATE INVOICES SET TAX_AMOUNT = 0, TOTAL_AMOUNT = 100 WHERE INVOICE_ID = 1');
checkAp(apInvoicePage($previewDb, $queue, false)['total'] === 1, 'The Intacct queue includes eligible approved bills');
$preview = apIntacctPreview($previewDb, '1');
checkAp($preview['ready'] && $preview['payload']['vendor'] === ['id' => 'V-1']
    && $preview['payload']['lines'][2] === ['glAccount' => ['id' => '6200'], 'txnAmount' => '60.00', 'memo' => 'Consulting',
        'dimensions' => ['project' => ['id' => 'TRAINING']]],
    'Payload uses Intacct mappings and decimal amounts');
checkAp(apIntacctPreview($previewDb, '6')['payload'] === null, 'Draft invoices cannot generate an AP Bill payload');
checkAp(apIntacctPreview($previewDb, '999') === null, 'Unknown invoices return no preview');
checkAp($previewDb->selectOne('SELECT STATUS, EXPORTED_AT, INTACCT_BILL_ID FROM INVOICES WHERE INVOICE_ID = 1')
    === ['STATUS' => 'APPROVED', 'EXPORTED_AT' => null, 'INTACCT_BILL_ID' => null], 'Preview leaves delivery and approval state untouched');
$previewDb->execute('UPDATE GL_ACCOUNTS SET INTACCT_GL_ACCOUNT_ID = NULL WHERE GL_ACCOUNT_ID = 1');
checkAp(apInvoicePage($previewDb, $queue, false)['total'] === 0 && !apIntacctPreview($previewDb, '1')['ready'],
    'Missing external GL mappings block the queue and preview');
$previewDb->execute('UPDATE VENDORS SET INTACCT_VENDOR_ID = NULL WHERE VENDOR_ID = 1');
$manual = apIntacctPreview($previewDb, '1');
checkAp(!$manual['ready'] && $manual['payload'] === null && $manual['manualPayload']['vendor'] === ['id' => 'APEX']
    && $manual['manualPayload']['lines'][0]['glAccount'] === ['id' => '6100']
    && str_contains(implode(' ', $manual['validationErrors']), 'unresolved'),
    'Manual IDs use the vendor code and account number while readiness stays false');

$readyDb = new ApFixture();
$readyDb->execute('UPDATE INVOICES SET TAX_AMOUNT = 0, TOTAL_AMOUNT = 100 WHERE INVOICE_ID = 1');
$readyDb->execute("UPDATE INVOICES SET VENDOR_ID = 1, STATUS = 'APPROVED', DUE_DATE = '2025-06-01'
    WHERE STATUS = 'DRAFT'");
$readyDb->execute("INSERT INTO INVOICE_ITEMS (INVOICE_ID, LINE_NUMBER, DESCRIPTION, QUANTITY, UNIT_PRICE, LINE_AMOUNT, GL_ACCOUNT_ID)
    SELECT INVOICE_ID, 1, 'Eligible test line', 1, 0, 0, 1 FROM INVOICES WHERE INVOICE_ID >= 6");
$reportScope = ['currency' => 'USD', 'vendor' => '1', 'gl' => '1', 'from' => '2025-03-01', 'to' => '2025-05-04', 'type' => 'invoice'];
$readyCount = (int) apDashboard($readyDb, apFilters($reportScope), false)['summary']['READY_COUNT'];
$first = apInvoicePage($readyDb, apFilters($reportScope + ['ready_only' => '1']), false);
$last = apInvoicePage($readyDb, apFilters($reportScope + ['ready_only' => '1', 'page' => '2']), false);
$queueIds = array_column(array_merge($first['invoices'], $last['invoices']), 'INVOICE_ID');
checkAp($first['pages'] > 1 && $readyCount === $first['total'] && $first['total'] === count(array_unique($queueIds)),
    'Dashboard count equals all paginated ready IDs under the same date, vendor, GL, currency and type');
checkAp(array_column(apInvoicePage($readyDb, apFilters($reportScope + ['flag' => 'ready']), false)['invoices'], 'INVOICE_ID')
    === array_slice($queueIds, 0, 15), 'The readiness flag returns the same ready bills');
checkAp(apInvoicePage($readyDb, apFilters($reportScope + ['ready_only' => '1', 'flag' => 'retry']), false)['total'] === 0,
    'Ready-only selection keeps workflow filters');
foreach ($queueIds as $id) {
    checkAp(apIntacctPreview($readyDb, (string) $id)['ready'], 'Every bill in the queue produces a preview');
}
echo "Draft integration and Intacct preview, queue, validation and read-only checks passed.\n";
