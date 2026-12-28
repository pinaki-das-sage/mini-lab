<?php
declare(strict_types=1);

require_once __DIR__ . '/ap_invoices.php';

function apIntacctPreview($db, string $id, ?callable $resolver = null): ?array
{
    // A single Oracle statement keeps readiness, header and lines on one read snapshot.
    $rows = $db->select('SELECT ' . AP_INVOICE_COLUMNS . ', i.EXTERNAL_REFERENCE, v.VENDOR_CODE, v.INTACCT_VENDOR_ID, v.PAYMENT_TERM_CODE,
        i.SUBTOTAL_AMOUNT, i.TAX_AMOUNT, ' . AP_ITEM_COLUMNS . ", g.INTACCT_GL_ACCOUNT_ID, li.PROJECT_CODE, TRIM(li.TAX_CODE) AS TAX_CODE,
        TO_CHAR(li.LINE_AMOUNT, 'FM9999999999999990D00', 'NLS_NUMERIC_CHARACTERS = ''.,''') AS TXN_AMOUNT,
        CASE WHEN " . AP_APPROVED_UNSENT . ' THEN 1 ELSE 0 END AS APPROVED_UNSENT,
        CASE WHEN ' . AP_EXPORT_AMOUNTS_MATCH . ' THEN 1 ELSE 0 END AS AMOUNTS_MATCH,
        CASE WHEN ' . AP_READY . ' THEN 1 ELSE 0 END AS READY_FOR_EXPORT
        FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID
        LEFT JOIN INVOICE_ITEMS li ON li.INVOICE_ID = i.INVOICE_ID
        LEFT JOIN GL_ACCOUNTS g ON g.GL_ACCOUNT_ID = li.GL_ACCOUNT_ID
        WHERE i.INVOICE_ID = :id ORDER BY li.LINE_NUMBER', ['id' => $id]);
    if ($rows === []) {
        return null;
    }
    $row = $rows[0];
    $resolved = $resolver && (int) $row['APPROVED_UNSENT']
        ? $resolver($row, $rows) : ['vendor' => null, 'lines' => []];
    $row['RESOLVED_INTACCT_VENDOR_ID'] = $resolved['vendor'];
    foreach ($rows as $index => &$line) {
        $line['RESOLVED_INTACCT_GL_ID'] = $resolved['lines'][$index] ?? null;
    }
    unset($line);
    $invoice = array_intersect_key($row, array_flip([
        'INVOICE_NUMBER', 'INVOICE_DATE', 'DUE_DATE', 'VENDOR_NAME', 'VENDOR_CODE',
        'INTACCT_VENDOR_ID', 'STATUS', 'SUBTOTAL_AMOUNT', 'TOTAL_AMOUNT', 'CURRENCY_CODE', 'TAX_AMOUNT',
        'EXTERNAL_REFERENCE', 'PAYMENT_TERM_CODE', 'RESOLVED_INTACCT_VENDOR_ID',
    ]));
    $items = $row['LINE_NUMBER'] === null ? [] : array_map(static fn(array $item): array =>
        array_intersect_key($item, array_flip([
            'LINE_NUMBER', 'DESCRIPTION', 'QUANTITY', 'UNIT_PRICE', 'LINE_AMOUNT',
            'ACCOUNT_NUMBER', 'ACCOUNT_NAME', 'INTACCT_GL_ACCOUNT_ID', 'RESOLVED_INTACCT_GL_ID', 'PROJECT_CODE', 'TAX_CODE',
        ])), $rows);
    $errors = [];
    if (!(int) $row['APPROVED_UNSENT']) {
        $errors[] = $row['STATUS'] === 'APPROVED' ? 'This bill already has an export delivery record.'
            : 'This bill must be approved before export.';
    }
    if (trim((string) $resolved['vendor']) === '') {
        $errors[] = 'Intacct vendor ID is unresolved. Synchronize or reconcile this vendor in Master Data.';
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
        if (trim((string) $item['RESOLVED_INTACCT_GL_ID']) === '') {
            $errors[] = 'Intacct GL ID is unresolved on line ' . $item['LINE_NUMBER'] . '.';
        }
    }
    if ($items !== [] && !(int) $row['AMOUNTS_MATCH']) {
        $errors[] = 'Line amounts must add up to the subtotal.';
    }
    if (!(int) $row['READY_FOR_EXPORT'] && $errors === []) {
        $errors[] = 'This bill is no longer ready for export.';
    }
    $mappingWarnings = [];
    if (trim((string) $row['PAYMENT_TERM_CODE']) !== '') {
        $mappingWarnings[] = 'The local payment term is omitted because its Intacct ID has not been verified.';
    }
    if (array_filter($items, static fn(array $item): bool => trim((string) $item['PROJECT_CODE']) !== '')) {
        $mappingWarnings[] = 'Local project codes are omitted because their Intacct IDs have not been verified.';
    }
    $payload = $errors === [] ? apIntacctBillPayload($invoice, $rows) : null;
    return [
        'invoiceId' => (int) $id,
        'invoice' => $invoice,
        'items' => $items,
        'ready' => $errors === [],
        'vendorMappingResolved' => trim((string) $resolved['vendor']) !== '',
        'validationErrors' => $errors,
        'mappingWarnings' => $mappingWarnings,
        'payload' => $errors === [] ? $payload : null,
        'manualPayload' => null,
    ];
}

/** Build the Create Bill body only from verified Intacct business identifiers. */
function apIntacctBillPayload(array $invoice, array $items): array
{
    $vendorId = trim((string) $invoice['RESOLVED_INTACCT_VENDOR_ID']);
    $header = array_filter([
        'billNumber' => trim((string) $invoice['INVOICE_NUMBER']),
        'referenceNumber' => $invoice['EXTERNAL_REFERENCE'],
        'createdDate' => $invoice['INVOICE_DATE'],
        'dueDate' => $invoice['DUE_DATE'],
    ], static fn($value): bool => $value !== null && trim($value) !== '');
    $header['vendor'] = ['id' => $vendorId];
    if (preg_match('/^[A-Z]{3}$/D', (string) $invoice['CURRENCY_CODE'])) {
        $header['currency'] = ['txnCurrency' => $invoice['CURRENCY_CODE']];
    }
    $header['lines'] = array_map(static function (array $item): array {
        $line = [
            'txnAmount' => $item['TXN_AMOUNT'],
            'memo' => $item['DESCRIPTION'],
        ];
        $account = trim((string) $item['RESOLVED_INTACCT_GL_ID']);
        if ($account !== '') {
            $line = ['glAccount' => ['id' => $account]] + $line;
        }
        if ($line['memo'] === null || trim((string) $line['memo']) === '') { unset($line['memo']); }
        return $line;
    }, $items);
    return $header;
}
