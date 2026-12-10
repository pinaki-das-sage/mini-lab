<?php
/**
 * Purpose: Reads approval invoice data for the My invoices list and the shared invoice detail partial.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

final class ApprovalInvoiceReader
{
    private const LATEST_REJECTION_JOIN =
        'LEFT JOIN (SELECT INVOICE_ID, MAX(APPROVAL_LOG_ID) AS LOG_ID FROM APPROVAL_LOGS WHERE ACTION_TYPE = \'REJECTED\' GROUP BY INVOICE_ID) lr '
        . 'ON lr.INVOICE_ID = i.INVOICE_ID LEFT JOIN APPROVAL_LOGS rl ON rl.APPROVAL_LOG_ID = lr.LOG_ID';

    /** @param OracleDatabase|object $db Any adapter with the OracleDatabase method set. */
    public function __construct(private $db)
    {
    }

    /** User-facing status text; the rejection level and reason come from the latest REJECTED log row. */
    public static function statusText(string $status, int $currentLevel, ?int $rejectedLevel, ?string $reason): string
    {
        return match ($status) {
            'EXTRACTED' => 'Not submitted',
            'PENDING_APPROVAL' => 'Waiting for level 1',
            'PARTIALLY_APPROVED' => 'Waiting for level 2',
            'APPROVED' => 'Approved',
            'REJECTED' => $rejectedLevel === null ? 'Rejected' : 'Rejected at level ' . $rejectedLevel . ': ' . ($reason ?? ''),
            default => $status,
        };
    }

    /**
     * Invoices created by the given user, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function listForOwner(int $userId): array
    {
        $rows = $this->db->select(
            'SELECT i.INVOICE_ID, i.INVOICE_NUMBER, v.VENDOR_NAME, i.TOTAL_AMOUNT, i.CURRENCY_CODE, i.STATUS, '
            . 'i.CURRENT_APPROVAL_LEVEL, i.REQUIRED_APPROVAL_LEVELS, i.UPDATED_AT, rl.APPROVAL_LEVEL AS REJECT_LEVEL, rl.COMMENTS AS REJECT_REASON '
            . 'FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID ' . self::LATEST_REJECTION_JOIN . ' '
            . 'WHERE i.CREATED_BY = :user_id ORDER BY i.CREATED_AT DESC, i.INVOICE_ID DESC',
            ['user_id' => $userId]
        );

        return array_map(fn (array $row): array => [
            'id' => (int) $row['INVOICE_ID'],
            'invoice_number' => $row['INVOICE_NUMBER'],
            'vendor_name' => $row['VENDOR_NAME'],
            'total_amount' => $row['TOTAL_AMOUNT'],
            'currency_code' => $row['CURRENCY_CODE'],
            'status' => $row['STATUS'],
            'status_text' => $this->textFor($row),
            'can_submit' => $row['STATUS'] === 'EXTRACTED',
            'can_resubmit' => $row['STATUS'] === 'REJECTED',
            'updated_at' => $row['UPDATED_AT'],
        ], $rows);
    }

    /**
     * Header, lines with GL account details, and log rows grouped into submissions; [] when the invoice does not exist.
     *
     * @return array{invoice?: array<string, mixed>, lines?: list<array<string, mixed>>, submissions?: list<array<string, mixed>>}
     */
    public function detail(int $invoiceId): array
    {
        $row = $this->db->selectOne(
            'SELECT i.INVOICE_ID, i.INVOICE_NUMBER, v.VENDOR_NAME, i.INVOICE_DATE, i.DUE_DATE, i.CURRENCY_CODE, i.SUBTOTAL_AMOUNT, '
            . 'i.TAX_AMOUNT, i.TOTAL_AMOUNT, i.STATUS, i.CREATED_BY, u.DISPLAY_NAME AS CREATED_BY_NAME, i.REQUIRED_APPROVAL_LEVELS, '
            . 'i.CURRENT_APPROVAL_LEVEL, i.UPDATED_AT, rl.APPROVAL_LEVEL AS REJECT_LEVEL, rl.COMMENTS AS REJECT_REASON '
            . 'FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID LEFT JOIN APP_USERS u ON u.USER_ID = i.CREATED_BY '
            . self::LATEST_REJECTION_JOIN . ' WHERE i.INVOICE_ID = :id',
            ['id' => $invoiceId]
        );
        if ($row === null) {
            return [];
        }

        $lines = $this->db->select(
            'SELECT ii.INVOICE_ITEM_ID, ii.LINE_NUMBER, ii.DESCRIPTION, ii.LINE_AMOUNT, ii.GL_ACCOUNT_ID, '
            . 'ga.ACCOUNT_NUMBER, ga.ACCOUNT_NAME, ga.IS_ACTIVE AS GL_IS_ACTIVE '
            . 'FROM INVOICE_ITEMS ii LEFT JOIN GL_ACCOUNTS ga ON ga.GL_ACCOUNT_ID = ii.GL_ACCOUNT_ID '
            . 'WHERE ii.INVOICE_ID = :id ORDER BY ii.LINE_NUMBER',
            ['id' => $invoiceId]
        );
        $logs = $this->db->select(
            'SELECT APPROVAL_LOG_ID, APPROVAL_LEVEL, ACTION_TYPE, MODIFIED_BY, MODIFIED_AT, COMMENTS '
            . 'FROM APPROVAL_LOGS WHERE INVOICE_ID = :id ORDER BY APPROVAL_LOG_ID',
            ['id' => $invoiceId]
        );

        return [
            'invoice' => [
                'id' => (int) $row['INVOICE_ID'],
                'invoice_number' => $row['INVOICE_NUMBER'],
                'vendor_name' => $row['VENDOR_NAME'],
                'invoice_date' => $row['INVOICE_DATE'],
                'due_date' => $row['DUE_DATE'],
                'currency_code' => $row['CURRENCY_CODE'],
                'subtotal_amount' => $row['SUBTOTAL_AMOUNT'],
                'tax_amount' => $row['TAX_AMOUNT'],
                'total_amount' => $row['TOTAL_AMOUNT'],
                'status' => $row['STATUS'],
                'status_text' => $this->textFor($row),
                'created_by' => $row['CREATED_BY'] === null ? null : (int) $row['CREATED_BY'],
                'created_by_name' => $row['CREATED_BY_NAME'],
                'is_legacy' => $row['CREATED_BY'] === null,
                'required_levels' => $row['REQUIRED_APPROVAL_LEVELS'] === null ? null : (int) $row['REQUIRED_APPROVAL_LEVELS'],
                'current_level' => (int) $row['CURRENT_APPROVAL_LEVEL'],
                'updated_at' => $row['UPDATED_AT'],
            ],
            'lines' => array_map(static fn (array $line): array => [
                'item_id' => (int) $line['INVOICE_ITEM_ID'],
                'line_number' => (int) $line['LINE_NUMBER'],
                'description' => $line['DESCRIPTION'],
                'amount' => $line['LINE_AMOUNT'],
                'gl_account_id' => $line['GL_ACCOUNT_ID'] === null ? null : (int) $line['GL_ACCOUNT_ID'],
                'gl_account_number' => $line['ACCOUNT_NUMBER'],
                'gl_account_name' => $line['ACCOUNT_NAME'],
                'gl_active' => $line['GL_IS_ACTIVE'] === null ? null : $line['GL_IS_ACTIVE'] === 'Y',
            ], $lines),
            'submissions' => $this->groupSubmissions($logs),
        ];
    }

    private function textFor(array $row): string
    {
        return self::statusText(
            (string) $row['STATUS'],
            (int) $row['CURRENT_APPROVAL_LEVEL'],
            $row['REJECT_LEVEL'] === null ? null : (int) $row['REJECT_LEVEL'],
            $row['REJECT_REASON']
        );
    }

    /**
     * Each SUBMITTED row starts "Submission N"; rows before the first one (legacy history) form an unnumbered group.
     * Display only: the approval cycle itself is decided elsewhere.
     *
     * @param list<array<string, mixed>> $logs
     * @return list<array<string, mixed>>
     */
    private function groupSubmissions(array $logs): array
    {
        $groups = [];
        $number = 0;
        foreach ($logs as $log) {
            if ($log['ACTION_TYPE'] === 'SUBMITTED') {
                $number++;
                $groups[] = ['number' => $number, 'expanded' => false, 'entries' => []];
            } elseif ($groups === []) {
                $groups[] = ['number' => null, 'expanded' => false, 'entries' => []];
            }
            $groups[array_key_last($groups)]['entries'][] = [
                'action' => $log['ACTION_TYPE'],
                'level' => (int) $log['APPROVAL_LEVEL'],
                'by' => $log['MODIFIED_BY'],
                'at' => $log['MODIFIED_AT'],
                'comments' => $log['COMMENTS'],
            ];
        }
        if ($groups !== []) {
            $groups[array_key_last($groups)]['expanded'] = true;
        }

        return $groups;
    }
}

/** Loader for the shared detail partial; returns [] when the invoice does not exist. */
function approvalInvoiceDetail(int $invoiceId, $db = null): array
{
    return (new ApprovalInvoiceReader($db ?? intelliFlowDatabase()))->detail($invoiceId);
}
