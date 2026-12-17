<?php
declare(strict_types=1);

/** Read filters also accept statuses found in deployed invoice data. */
function intelliFlowInvoiceStatuses(): array
{
    return [
        'DRAFT' => 'Draft',
        'EXTRACTED' => 'Extracted',
        'PENDING_REVIEW' => 'Pending review',
        'PENDING_APPROVAL' => 'Pending approval',
        'PARTIALLY_APPROVED' => 'Partially approved',
        'APPROVED' => 'Approved',
        'REJECTED' => 'Rejected',
        'EXPORTED' => 'Exported',
        'EXPORT_FAILED' => 'Export failed',
    ];
}

/**
 * Aggregate invoice totals by vendor for one currency and optional status.
 * The database argument supports the shared Oracle wrapper and test stand-ins.
 */
function intelliFlowVendorSpend($db, string $currency, ?string $status = null): array
{
    $rows = $db->select(
        'SELECT v.VENDOR_ID, v.VENDOR_NAME, SUM(i.TOTAL_AMOUNT) AS TOTAL_AMOUNT
         FROM INVOICES i
         JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID
         WHERE i.CURRENCY_CODE = :currency
         AND i.STATUS = COALESCE(:status, i.STATUS)
         GROUP BY v.VENDOR_ID, v.VENDOR_NAME
         ORDER BY v.VENDOR_NAME, v.VENDOR_ID',
        ['currency' => $currency, 'status' => $status]
    );

    return array_map(static function (array $row): array {
        return [
            'vendorId' => (string) $row['VENDOR_ID'],
            'vendor' => $row['VENDOR_NAME'],
            'amount' => (float) $row['TOTAL_AMOUNT'],
        ];
    }, $rows);
}
