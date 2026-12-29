<?php
/**
 * Purpose: Reads the level 1 and level 2 approval queues, enriched with a summary of each invoice's lines from INVOICE_ITEMS.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once __DIR__ . '/ApprovalMasterDataStatus.php';

final class ApprovalQueueReader
{
    /** Fixed SQL per level; the level number never reaches the SQL text. */
    private const WAITING = [
        1 => "i.STATUS = 'PENDING_APPROVAL' AND i.CURRENT_APPROVAL_LEVEL = 0 AND i.REQUIRED_APPROVAL_LEVELS IS NOT NULL",
        2 => "i.STATUS = 'PARTIALLY_APPROVED' AND i.CURRENT_APPROVAL_LEVEL = 1 AND i.REQUIRED_APPROVAL_LEVELS = 2",
    ];

    private ApprovalMasterDataStatus $status;

    /**
     * @param OracleDatabase|object $db Any adapter with the OracleDatabase method set (tests use SQLite).
     * @param ApprovalMasterData|null $masterData Where vendor and GL account activity is read; defaults to Sage Intacct.
     */
    public function __construct(private $db, ?ApprovalMasterData $masterData = null)
    {
        $this->status = new ApprovalMasterDataStatus($masterData);
    }

    /** Why vendor and GL activity could not be read from Sage Intacct on the last call, or null. */
    public function masterDataError(): ?string
    {
        return $this->status->error();
    }

    /**
     * Invoices waiting at the level, longest waiting first. Every submitted bill is listed, whoever uploaded or submitted it.
     * A bill with no required approval levels (never submitted through the app) is not listed.
     * The line summary counts the invoice's INVOICE_ITEMS rows; an invoice with no lines shows a line count of 0.
     * For level 2 each row also shows who approved it at level 1 and when.
     *
     * @return list<array<string, mixed>>
     */
    public function listForLevel(int $level): array
    {
        if (!isset(self::WAITING[$level])) {
            throw new InvalidArgumentException('The approval level must be 1 or 2.');
        }

        // One row per invoice: the lines are summed in a sub-select, and a1 is the newest level 1 approval of the invoice.
        $rows = $this->db->select(
            "SELECT i.INVOICE_ID, i.INVOICE_NUMBER, v.VENDOR_NAME, i.TOTAL_AMOUNT, i.CURRENCY_CODE, i.REQUIRED_APPROVAL_LEVELS,
                    sl.MODIFIED_BY AS SUBMITTED_BY, TO_CHAR(i.UPDATED_AT, 'YYYY-MM-DD HH24:MI') AS WAITING_SINCE,
                    a1.MODIFIED_BY AS LEVEL1_BY, TO_CHAR(a1.MODIFIED_AT, 'YYYY-MM-DD HH24:MI') AS LEVEL1_AT,
                    COALESCE(li.LINE_COUNT, 0) AS LINE_COUNT, COALESCE(li.LINES_TOTAL, 0) AS LINES_TOTAL,
                    COALESCE(li.UNCODED_LINES, 0) AS UNCODED_LINES
             FROM INVOICES i
             JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID
             LEFT JOIN APPROVAL_LOGS sl ON sl.APPROVAL_LOG_ID = (SELECT MAX(s.APPROVAL_LOG_ID) FROM APPROVAL_LOGS s
                        WHERE s.INVOICE_ID = i.INVOICE_ID AND s.ACTION_TYPE = 'SUBMITTED')
             LEFT JOIN APPROVAL_LOGS a1 ON a1.APPROVAL_LOG_ID = (SELECT MAX(l.APPROVAL_LOG_ID) FROM APPROVAL_LOGS l
                        WHERE l.INVOICE_ID = i.INVOICE_ID AND l.ACTION_TYPE = 'APPROVED' AND l.APPROVAL_LEVEL = 1)
             LEFT JOIN (SELECT ii.INVOICE_ID,
                               COUNT(*) AS LINE_COUNT,
                               SUM(ii.LINE_AMOUNT) AS LINES_TOTAL,
                               SUM(CASE WHEN ii.GL_ACCOUNT_ID IS NULL THEN 1 ELSE 0 END) AS UNCODED_LINES
                        FROM INVOICE_ITEMS ii
                        GROUP BY ii.INVOICE_ID) li ON li.INVOICE_ID = i.INVOICE_ID
             WHERE " . self::WAITING[$level] . '
             ORDER BY i.UPDATED_AT, i.INVOICE_ID'
        );

        $summaries = $this->status->summarize(
            $this->db,
            array_map(static fn (array $row): int => (int) $row['INVOICE_ID'], $rows)
        );

        return array_map(static function (array $row) use ($level, $summaries): array {
            $lineCount = (int) $row['LINE_COUNT'];
            $uncoded = (int) $row['UNCODED_LINES'];
            $summary = $summaries[(int) $row['INVOICE_ID']];
            $inactive = $summary['bad_lines'];

            return [
                'id' => (int) $row['INVOICE_ID'],
                'invoice_number' => $row['INVOICE_NUMBER'],
                'vendor_name' => $row['VENDOR_NAME'],
                'total_amount' => number_format((float) $row['TOTAL_AMOUNT'], 2, '.', ','),
                'currency_code' => $row['CURRENCY_CODE'],
                'required_levels' => (int) $row['REQUIRED_APPROVAL_LEVELS'],
                'submitted_by' => $row['SUBMITTED_BY'],
                'waiting_since' => $row['WAITING_SINCE'],
                'level1_by' => $level === 2 ? $row['LEVEL1_BY'] : null,
                'level1_at' => $level === 2 ? $row['LEVEL1_AT'] : null,
                'line_count' => $lineCount,
                'lines_total' => number_format((float) $row['LINES_TOTAL'], 2, '.', ','),
                'uncoded_lines' => $uncoded,
                'inactive_lines' => $inactive,
                // Approval needs at least one line and every line coded to an account that is active in Sage Intacct.
                'gl_ready' => $lineCount > 0 && $uncoded === 0 && $inactive === 0,
                'gl_status' => $summary['gl_status'],
                'vendor_status' => $summary['vendor_status'],
                'vendor_ok' => $summary['vendor_ok'],
            ];
        }, $rows);
    }
}
