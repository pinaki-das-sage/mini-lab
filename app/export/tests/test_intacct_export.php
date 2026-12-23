<?php
declare(strict_types=1);

require_once __DIR__ . '/ap_fixture.php';
require_once dirname(__DIR__) . '/services/intacct_preview.php';
require_once dirname(__DIR__) . '/services/ap_dashboard.php';

function checkExport(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = new ApFixture();
$resolveVendorId = static fn (string $key): ?string => $key === 'V-1' ? '1099 Int' : null;
checkExport(apIntacctReadyPage($db, 1)['total'] === 0, 'Taxed bills without tax mapping stay out of the queue.');
checkExport((int) apDashboard($db, apFilters(['currency' => 'all']), false)['summary']['READY_COUNT'] === 1,
    'Existing dashboard readiness keeps its original meaning.');
checkExport(apIntacctPreview($db, '1', $resolveVendorId)['payload'] === null, 'Ineligible bills have no payload.');
$db->execute("UPDATE INVOICE_ITEMS SET TAX_CODE = 'SALES_TAX' WHERE INVOICE_ID = 1");
$queue = apIntacctReadyPage($db, 4);
checkExport($queue['total'] === 1 && $queue['page'] === 1 && (int) $queue['invoices'][0]['INVOICE_ID'] === 1,
    'Eligible bills appear in the export queue and excess page numbers are clamped.');
$db->execute("UPDATE INVOICE_ITEMS SET PROJECT_CODE = '8' WHERE INVOICE_ID = 1 AND LINE_NUMBER = 1");
$preview = apIntacctPreview($db, '1', $resolveVendorId);
checkExport($preview['ready'] && $preview['payload']['vendor']['id'] === '1099 Int', 'The preview uses the business ID behind the Intacct key.');
checkExport($preview['payload']['lines'][2]['taxEntries'][0]['txnTaxAmount'] === '6.00',
    'The preview allocates recorded tax.');
checkExport($preview['payload']['referenceNumber'] === 'ref-arc' && $preview['payload']['isTaxInclusive'] === false,
    'Reference and net tax basis are mapped.');
checkExport($preview['payload']['lines'][0]['dimensions'] === ['project' => ['id' => '8']]
    && !isset($preview['payload']['lines'][1]['dimensions']), 'Only recorded project dimensions are emitted.');
$unknownVendor = apIntacctPreview($db, '1', static fn (string $key): ?string => null);
checkExport(!$unknownVendor['ready'] && $unknownVendor['payload'] === null, 'Unverified vendors cannot produce a payload.');
checkExport(apInvoiceDetails($db, '1')['invoice']['STATUS'] === 'APPROVED', 'Preview leaves invoice status unchanged.');
echo "Export queue, validation, payload and unchanged Dashboard readiness checks passed.\n";
