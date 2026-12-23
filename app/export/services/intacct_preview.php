<?php
declare(strict_types=1);

require_once __DIR__ . '/ap_invoices.php';

const AP_EXPORT_GL_MISSING = 'EXISTS (SELECT 1 FROM INVOICE_ITEMS export_line
    LEFT JOIN GL_ACCOUNTS export_gl ON export_gl.GL_ACCOUNT_ID = export_line.GL_ACCOUNT_ID
    WHERE export_line.INVOICE_ID = i.INVOICE_ID AND COALESCE(LENGTH(TRIM(export_gl.INTACCT_GL_ACCOUNT_ID)), 0) = 0)';
const AP_EXPORT_AMOUNTS_MATCH = '(SELECT SUM(export_total.LINE_AMOUNT) FROM INVOICE_ITEMS export_total
    WHERE export_total.INVOICE_ID = i.INVOICE_ID) = i.SUBTOTAL_AMOUNT
    AND i.SUBTOTAL_AMOUNT + i.TAX_AMOUNT = i.TOTAL_AMOUNT';
// A single tax detail across the bill allows its recorded tax to be allocated proportionally.
const AP_EXPORT_TAX_SUPPORTED = '(i.TAX_AMOUNT = 0 OR (i.TAX_AMOUNT > 0 AND i.SUBTOTAL_AMOUNT > 0
    AND EXISTS (SELECT 1 FROM INVOICE_ITEMS tax_line
        WHERE tax_line.INVOICE_ID = i.INVOICE_ID AND tax_line.LINE_AMOUNT > 0
        GROUP BY tax_line.INVOICE_ID
        HAVING COUNT(DISTINCT TRIM(tax_line.TAX_CODE)) = 1
            AND COUNT(*) = COUNT(CASE WHEN LENGTH(TRIM(tax_line.TAX_CODE)) > 0 THEN 1 END))))';
const AP_INTACCT_READY = AP_READY
    . ' AND NOT ' . AP_EXPORT_GL_MISSING
    . " AND LENGTH(TRIM(i.INVOICE_NUMBER)) > 0 AND i.INVOICE_DATE IS NOT NULL
    AND i.DUE_DATE IS NOT NULL AND REGEXP_LIKE(TRIM(i.CURRENCY_CODE), '^[A-Z]{3}$', 'c')"
    . ' AND ' . AP_EXPORT_AMOUNTS_MATCH . ' AND ' . AP_EXPORT_TAX_SUPPORTED;
const AP_PREVIEW_ITEM_COLUMNS = 'li.LINE_NUMBER, li.DESCRIPTION, li.QUANTITY, li.UNIT_PRICE, li.LINE_AMOUNT,
    g.ACCOUNT_NUMBER, g.ACCOUNT_NAME';

function apIntacctReadyPage($db, int $requestedPage): array
{
    $scope = ' FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID WHERE ' . AP_INTACCT_READY;
    $total = (int) $db->selectOne('SELECT COUNT(*) AS INVOICE_COUNT' . $scope)['INVOICE_COUNT'];
    $pages = max(1, (int) ceil($total / 15));
    $page = min($requestedPage, $pages);
    $invoices = $db->select('SELECT ' . AP_INVOICE_COLUMNS . ', 1 AS READY_FOR_EXPORT, 0 AS VENDOR_SETUP_REQUIRED'
        . $scope . ' ORDER BY i.INVOICE_DATE DESC NULLS LAST, i.INVOICE_ID DESC OFFSET :row_offset ROWS FETCH NEXT 15 ROWS ONLY',
        ['row_offset' => ($page - 1) * 15]);
    return ['invoices' => $invoices, 'total' => $total, 'page' => $page, 'pages' => $pages];
}

function apIntacctPreview($db, string $id, callable $resolveVendorId): ?array
{
    // Differences between rounded running totals allocate every cent, including the rounding remainder.
    $runningTotal = 'SUM(li.LINE_AMOUNT) OVER (ORDER BY li.LINE_NUMBER ROWS UNBOUNDED PRECEDING)';
    // A single Oracle statement keeps readiness, header and lines on one read snapshot.
    $rows = $db->select('SELECT ' . AP_INVOICE_COLUMNS . ', v.VENDOR_CODE, v.INTACCT_VENDOR_ID, i.EXTERNAL_REFERENCE,
        i.SUBTOTAL_AMOUNT, i.TAX_AMOUNT, ' . AP_PREVIEW_ITEM_COLUMNS . ", g.INTACCT_GL_ACCOUNT_ID, li.PROJECT_CODE, TRIM(li.TAX_CODE) AS TAX_CODE,
        TO_CHAR(li.LINE_AMOUNT, 'FM9999999999999990D00', 'NLS_NUMERIC_CHARACTERS = ''.,''') AS TXN_AMOUNT,
        TO_CHAR(CASE WHEN i.TAX_AMOUNT > 0 AND li.LINE_AMOUNT > 0 THEN
            ROUND(i.TAX_AMOUNT * ({$runningTotal} * 1.0 / NULLIF(i.SUBTOTAL_AMOUNT, 0)), 2)
            - ROUND(i.TAX_AMOUNT * (({$runningTotal} - li.LINE_AMOUNT) * 1.0 / NULLIF(i.SUBTOTAL_AMOUNT, 0)), 2)
            END, 'FM9999999999999990D00', 'NLS_NUMERIC_CHARACTERS = ''.,''') AS TXN_TAX_AMOUNT,
        CASE WHEN " . AP_APPROVED_UNSENT . ' THEN 1 ELSE 0 END AS APPROVED_UNSENT,
        CASE WHEN ' . AP_EXPORT_AMOUNTS_MATCH . ' THEN 1 ELSE 0 END AS AMOUNTS_MATCH,
        CASE WHEN ' . AP_EXPORT_TAX_SUPPORTED . ' THEN 1 ELSE 0 END AS TAX_SUPPORTED,
        CASE WHEN ' . AP_INTACCT_READY . ' THEN 1 ELSE 0 END AS READY_FOR_EXPORT
        FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID
        LEFT JOIN INVOICE_ITEMS li ON li.INVOICE_ID = i.INVOICE_ID
        LEFT JOIN GL_ACCOUNTS g ON g.GL_ACCOUNT_ID = li.GL_ACCOUNT_ID
        WHERE i.INVOICE_ID = :id ORDER BY li.LINE_NUMBER', ['id' => $id]);
    if ($rows === []) {
        return null;
    }
    $row = $rows[0];
    $invoice = array_intersect_key($row, array_flip([
        'INVOICE_NUMBER', 'INVOICE_DATE', 'DUE_DATE', 'VENDOR_NAME', 'VENDOR_CODE',
        'INTACCT_VENDOR_ID', 'EXTERNAL_REFERENCE', 'STATUS', 'SUBTOTAL_AMOUNT', 'TOTAL_AMOUNT', 'CURRENCY_CODE', 'TAX_AMOUNT',
    ]));
    $items = $row['LINE_NUMBER'] === null ? [] : array_map(static fn(array $item): array =>
        array_intersect_key($item, array_flip([
            'LINE_NUMBER', 'DESCRIPTION', 'QUANTITY', 'UNIT_PRICE', 'LINE_AMOUNT',
            'ACCOUNT_NUMBER', 'ACCOUNT_NAME', 'INTACCT_GL_ACCOUNT_ID', 'PROJECT_CODE',
        ])), $rows);
    $errors = [];
    if (!(int) $row['APPROVED_UNSENT']) {
        $errors[] = $row['STATUS'] === 'APPROVED' ? 'This bill already has an export delivery record.'
            : 'This bill must be approved before export.';
    }
    if (trim((string) $row['INTACCT_VENDOR_ID']) === '') {
        $errors[] = 'Set an Intacct vendor ID for this vendor.';
    }
    if (trim((string) $row['INVOICE_NUMBER']) === '' || !$row['INVOICE_DATE'] || !$row['DUE_DATE']) {
        $errors[] = 'A bill number, bill date, and due date are required.';
    }
    if (!preg_match('/^[A-Z]{3}$/D', (string) $row['CURRENCY_CODE'])) {
        $errors[] = 'Enter a three-letter transaction currency.';
    }
    if ($items === []) {
        $errors[] = 'Add at least one bill line.';
    }
    foreach ($items as $item) {
        if (trim((string) $item['INTACCT_GL_ACCOUNT_ID']) === '') {
            $errors[] = 'Assign an Intacct GL account to line ' . $item['LINE_NUMBER'] . '.';
        }
    }
    if (!(int) $row['TAX_SUPPORTED']) {
        $errors[] = 'This bill needs a single Intacct tax code on all positive-amount lines for proportional tax allocation.';
    }
    if ($items !== [] && !(int) $row['AMOUNTS_MATCH']) {
        $errors[] = 'Line amounts must add up to the subtotal, and the subtotal plus tax must equal the bill total.';
    }
    if (!(int) $row['READY_FOR_EXPORT'] && $errors === []) {
        $errors[] = 'This bill is no longer ready for export.';
    }
    $vendorId = null;
    if ($errors === []) {
        $vendorId = $resolveVendorId(trim($row['INTACCT_VENDOR_ID']));
        if ($vendorId === null) {
            $errors[] = 'Link this vendor to an existing Sage Intacct vendor in Master Data.';
        }
    }
    return [
        'invoiceId' => (int) $id,
        'invoice' => $invoice,
        'items' => $items,
        'ready' => $errors === [],
        'validationErrors' => $errors,
        'payload' => $errors === [] ? apIntacctBillPayload($invoice, $rows, $vendorId) : null,
    ];
}

/** Transform validated local records into the Sage Intacct AP bill request body. */
function apIntacctBillPayload(array $invoice, array $items, string $vendorId): array
{
    return [
        'billNumber' => trim($invoice['INVOICE_NUMBER']),
        'vendor' => ['id' => $vendorId],
        ...(trim((string) $invoice['EXTERNAL_REFERENCE']) === '' ? [] : [
            'referenceNumber' => trim($invoice['EXTERNAL_REFERENCE']),
        ]),
        'createdDate' => $invoice['INVOICE_DATE'],
        'dueDate' => $invoice['DUE_DATE'],
        'currency' => ['txnCurrency' => $invoice['CURRENCY_CODE']],
        'isTaxInclusive' => false,
        'lines' => array_map(static function (array $item): array {
            $line = [
                'glAccount' => ['id' => trim($item['INTACCT_GL_ACCOUNT_ID'])],
                'txnAmount' => $item['TXN_AMOUNT'],
                'memo' => $item['DESCRIPTION'],
            ];
            $project = trim((string) $item['PROJECT_CODE']);
            if ($project !== '') {
                $line['dimensions'] = ['project' => ['id' => $project]];
            }
            if ($item['TXN_TAX_AMOUNT'] !== null) {
                $line['taxEntries'] = [[
                    'purchasingTaxDetail' => ['id' => $item['TAX_CODE']],
                    'txnTaxAmount' => $item['TXN_TAX_AMOUNT'],
                ]];
            }
            return $line;
        }, $items),
    ];
}
