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
checkExport(apIntacctReadyPage($db, 1)['total'] === 0, 'Taxed bills without tax mapping stay out of the queue.');
checkExport((int) apDashboard($db, apFilters(['currency' => 'all']), false)['summary']['READY_COUNT'] === 1,
    'Existing dashboard readiness keeps its original meaning.');
checkExport(apIntacctPreview($db, '1')['payload'] === null, 'Ineligible bills have no payload.');
$db->execute("UPDATE INVOICE_ITEMS SET TAX_CODE = 'SALES_TAX' WHERE INVOICE_ID = 1");
$queue = apIntacctReadyPage($db, 4);
checkExport($queue['total'] === 1 && $queue['page'] === 1 && (int) $queue['invoices'][0]['INVOICE_ID'] === 1,
    'Eligible bills appear in the export queue and excess page numbers are clamped.');
$preview = apIntacctPreview($db, '1');
checkExport($preview['ready'] && $preview['payload']['vendor']['id'] === 'V-1', 'The preview uses the Intacct vendor mapping.');
checkExport($preview['payload']['lines'][2]['taxEntries'][0]['txnTaxAmount'] === '6.00',
    'The preview allocates recorded tax.');
checkExport(apInvoiceDetails($db, '1')['invoice']['STATUS'] === 'APPROVED', 'Preview leaves invoice status unchanged.');
echo "Export queue, validation, payload and unchanged Dashboard readiness checks passed.\n";
