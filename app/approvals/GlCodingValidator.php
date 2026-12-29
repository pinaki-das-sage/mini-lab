<?php
/**
 * Purpose: Validates that an invoice's vendor and every line's GL account exist in Sage Intacct and are active before approval.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/common/db/class.db.php';
require_once __DIR__ . '/services/ApprovalMasterDataStatus.php';

final class GlCodingValidator
{
    /**
     * @param OracleDatabase|object $db Any adapter with the OracleDatabase method set (tests use SQLite).
     * @param ApprovalMasterData|null $masterData Where activity is read; defaults to Sage Intacct.
     */
    public function __construct(private $db, private ?ApprovalMasterData $masterData = null)
    {
    }

    /**
     * Line 0 is the vendor. Each key is read live from Sage Intacct, so a recent change there blocks approval.
     *
     * @return list<array{line_number:int, error:string}> Empty when the invoice is valid.
     * @throws ApprovalMasterDataUnavailableException When Sage Intacct cannot be reached.
     */
    public function validate(int $invoiceId): array
    {
        if ($invoiceId <= 0) {
            throw new InvalidArgumentException('Invoice ID must be positive.');
        }

        $rows = $this->db->select(
            'SELECT ii.LINE_NUMBER AS LINE_NUMBER, ii.GL_ACCOUNT_ID AS GL_ACCOUNT_ID, ga.GL_ACCOUNT_ID AS MATCHED_GL_ACCOUNT_ID, ga.INTACCT_GL_ACCOUNT_ID AS GL_KEY '
            . 'FROM INVOICE_ITEMS ii LEFT JOIN GL_ACCOUNTS ga ON ga.GL_ACCOUNT_ID = ii.GL_ACCOUNT_ID '
            . 'WHERE ii.INVOICE_ID = :invoice_id ORDER BY ii.LINE_NUMBER',
            ['invoice_id' => $invoiceId]
        );

        if ($rows === []) {
            return [['line_number' => 0, 'error' => 'Invoice has no lines']];
        }

        $errors = [];
        $glLines = [];
        foreach ($rows as $row) {
            $lineNumber = (int) $row['LINE_NUMBER'];
            $key = trim((string) ($row['GL_KEY'] ?? ''));
            if ($row['GL_ACCOUNT_ID'] === null) {
                $errors[$lineNumber] = 'Missing GL account';
            } elseif ($row['MATCHED_GL_ACCOUNT_ID'] === null) {
                $errors[$lineNumber] = 'Unknown GL account';
            } elseif ($key === '') {
                $errors[$lineNumber] = 'GL account is not linked to Sage Intacct';
            } else {
                $glLines[$lineNumber] = $key;
            }
        }

        $vendor = $this->db->selectOne(
            'SELECT v.INTACCT_VENDOR_ID AS VENDOR_KEY FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID WHERE i.INVOICE_ID = :invoice_id',
            ['invoice_id' => $invoiceId]
        );
        $vendorKey = ApprovalMasterDataStatus::vendorKey($vendor['VENDOR_KEY'] ?? null);
        if ($vendorKey === '') {
            $errors[0] = 'Vendor is not linked to Sage Intacct';
        }

        $source = $this->masterData ??= new IntacctApprovalMasterData();
        $glStatuses = $glLines === [] ? [] : $source->glAccountStatuses(array_values(array_unique($glLines)), true);
        foreach ($glLines as $lineNumber => $key) {
            $status = $glStatuses[$key] ?? null;
            if ($status === null) {
                $errors[$lineNumber] = 'GL account was not found in Sage Intacct';
            } elseif (!ApprovalMasterDataStatus::glActive($status)) {
                $errors[$lineNumber] = 'Inactive GL account';
            }
        }
        if ($vendorKey !== '') {
            $status = $source->vendorStatuses([$vendorKey], true)[$vendorKey] ?? null;
            if ($status === null) {
                $errors[0] = 'Vendor was not found in Sage Intacct';
            } elseif (!ApprovalMasterDataStatus::vendorActive($status)) {
                $errors[0] = $status === 'INACTIVE' ? 'Inactive vendor' : 'Vendor is not active in Sage Intacct (' . $status . ')';
            }
        }

        ksort($errors);
        $result = [];
        foreach ($errors as $lineNumber => $error) {
            $result[] = ['line_number' => $lineNumber, 'error' => $error];
        }
        return $result;
    }
}
