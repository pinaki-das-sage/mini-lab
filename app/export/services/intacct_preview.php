<?php
declare(strict_types=1);

require_once __DIR__ . '/ap_invoices.php';

function apIntacctPreview($db, string $id): ?array
{
    // Differences between rounded running totals allocate every cent, including the rounding remainder.
    $runningTotal = 'SUM(li.LINE_AMOUNT) OVER (ORDER BY li.LINE_NUMBER ROWS UNBOUNDED PRECEDING)';
    // A single Oracle statement keeps readiness, header and lines on one read snapshot.
    $rows = $db->select('SELECT ' . AP_INVOICE_COLUMNS . ', i.EXTERNAL_REFERENCE, v.VENDOR_CODE, v.INTACCT_VENDOR_ID, v.PAYMENT_TERM_CODE,
        i.SUBTOTAL_AMOUNT, i.TAX_AMOUNT, ' . AP_ITEM_COLUMNS . ", g.INTACCT_GL_ACCOUNT_ID, li.PROJECT_CODE, TRIM(li.TAX_CODE) AS TAX_CODE,
        TO_CHAR(li.LINE_AMOUNT, 'FM9999999999999990D00', 'NLS_NUMERIC_CHARACTERS = ''.,''') AS TXN_AMOUNT,
        TO_CHAR(CASE WHEN i.TAX_AMOUNT > 0 AND li.LINE_AMOUNT > 0 THEN
            ROUND(i.TAX_AMOUNT * ({$runningTotal} * 1.0 / NULLIF(i.SUBTOTAL_AMOUNT, 0)), 2)
            - ROUND(i.TAX_AMOUNT * (({$runningTotal} - li.LINE_AMOUNT) * 1.0 / NULLIF(i.SUBTOTAL_AMOUNT, 0)), 2)
            END, 'FM9999999999999990D00', 'NLS_NUMERIC_CHARACTERS = ''.,''') AS TXN_TAX_AMOUNT,
        CASE WHEN " . AP_APPROVED_UNSENT . ' THEN 1 ELSE 0 END AS APPROVED_UNSENT,
        CASE WHEN ' . AP_EXPORT_AMOUNTS_MATCH . ' THEN 1 ELSE 0 END AS AMOUNTS_MATCH,
        CASE WHEN ' . AP_EXPORT_TAX_SUPPORTED . ' THEN 1 ELSE 0 END AS TAX_SUPPORTED,
        CASE WHEN ' . AP_READY . ' THEN 1 ELSE 0 END AS READY_FOR_EXPORT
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
        'INTACCT_VENDOR_ID', 'STATUS', 'SUBTOTAL_AMOUNT', 'TOTAL_AMOUNT', 'CURRENCY_CODE', 'TAX_AMOUNT',
        'EXTERNAL_REFERENCE', 'PAYMENT_TERM_CODE',
    ]));
    $items = $row['LINE_NUMBER'] === null ? [] : array_map(static fn(array $item): array =>
        array_intersect_key($item, array_flip([
            'LINE_NUMBER', 'DESCRIPTION', 'QUANTITY', 'UNIT_PRICE', 'LINE_AMOUNT',
            'ACCOUNT_NUMBER', 'ACCOUNT_NAME', 'INTACCT_GL_ACCOUNT_ID', 'PROJECT_CODE', 'TAX_CODE',
        ])), $rows);
    $errors = [];
    if (!(int) $row['APPROVED_UNSENT']) {
        $errors[] = $row['STATUS'] === 'APPROVED' ? 'This bill already has an export delivery record.'
            : 'This bill must be approved before export.';
    }
    if (trim((string) $row['INTACCT_VENDOR_ID']) === '') {
        $errors[] = 'Intacct vendor ID is unresolved. The test payload uses local vendor code ' . $row['VENDOR_CODE'] . '.';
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
            $errors[] = 'Intacct GL ID is unresolved on line ' . $item['LINE_NUMBER']
                . ($item['ACCOUNT_NUMBER'] ? '. The test payload uses local account number ' . $item['ACCOUNT_NUMBER'] : '. No source account number is available') . '.';
        }
    }
    if (!(int) $row['TAX_SUPPORTED']) {
        $errors[] = 'Tax allocation is unresolved. Review the recorded tax and line tax codes before adding tax entries to the test payload.';
    }
    if ($items !== [] && !(int) $row['AMOUNTS_MATCH']) {
        $errors[] = 'Line amounts must add up to the subtotal, and the subtotal plus tax must equal the bill total.';
    }
    if (!(int) $row['READY_FOR_EXPORT'] && $errors === []) {
        $errors[] = 'This bill is no longer ready for export.';
    }
    $mappingWarnings = [];
    if (trim((string) $row['PAYMENT_TERM_CODE']) !== '') {
        $mappingWarnings[] = 'Verify the vendor default term code against the target Intacct term ID.';
    }
    if (array_filter($items, static fn(array $item): bool => trim((string) $item['PROJECT_CODE']) !== '')) {
        $mappingWarnings[] = 'Verify the local project codes against the target Intacct project IDs.';
    }
    $allocateTax = (bool) $row['TAX_SUPPORTED'] && (bool) $row['AMOUNTS_MATCH'];
    if ($allocateTax && (float) $row['TAX_AMOUNT'] > 0) {
        $mappingWarnings[] = 'Verify the line tax code against the target Intacct purchasing tax detail ID.';
    }
    $payload = (int) $row['APPROVED_UNSENT'] && $items !== [] ? apIntacctBillPayload($invoice, $rows, $allocateTax) : null;
    return [
        'invoiceId' => (int) $id,
        'invoice' => $invoice,
        'items' => $items,
        'ready' => $errors === [],
        'validationErrors' => $errors,
        'mappingWarnings' => $mappingWarnings,
        'payload' => $errors === [] ? $payload : null,
        'manualPayload' => $errors === [] ? null : $payload,
    ];
}

/** Build the Create Bill body from stored values, including source IDs for manual previews. */
function apIntacctBillPayload(array $invoice, array $items, bool $allocateTax): array
{
    $vendorId = trim((string) $invoice['INTACCT_VENDOR_ID']);
    $header = array_filter([
        'billNumber' => trim((string) $invoice['INVOICE_NUMBER']),
        'referenceNumber' => $invoice['EXTERNAL_REFERENCE'],
        'createdDate' => $invoice['INVOICE_DATE'],
        'dueDate' => $invoice['DUE_DATE'],
    ], static fn($value): bool => $value !== null && trim($value) !== '');
    $header['vendor'] = ['id' => $vendorId !== '' ? $vendorId : $invoice['VENDOR_CODE']];
    $term = trim((string) $invoice['PAYMENT_TERM_CODE']);
    if ($term !== '') {
        $header['term'] = ['id' => $term];
    }
    if (preg_match('/^[A-Z]{3}$/D', (string) $invoice['CURRENCY_CODE'])) {
        $header['currency'] = ['txnCurrency' => $invoice['CURRENCY_CODE']];
    }
    $header['isTaxInclusive'] = false;
    $header['lines'] = array_map(static function (array $item) use ($allocateTax): array {
        $line = [
            'txnAmount' => $item['TXN_AMOUNT'],
            'memo' => $item['DESCRIPTION'],
        ];
        $account = trim((string) $item['INTACCT_GL_ACCOUNT_ID']);
        $account = $account !== '' ? $account : trim((string) $item['ACCOUNT_NUMBER']);
        if ($account !== '') {
            $line = ['glAccount' => ['id' => $account]] + $line;
        }
        $project = trim((string) $item['PROJECT_CODE']);
        if ($project !== '') {
            $line['dimensions'] = ['project' => ['id' => $project]];
        }
        if ($allocateTax && $item['TXN_TAX_AMOUNT'] !== null) {
            $line['taxEntries'] = [[
                'purchasingTaxDetail' => ['id' => $item['TAX_CODE']],
                'txnTaxAmount' => $item['TXN_TAX_AMOUNT'],
            ]];
        }
        return $line;
    }, $items);
    return $header;
}
