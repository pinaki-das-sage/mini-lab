<?php
/**
 * Purpose: Reads approval invoice data for the All bills and Waiting approvals lists and the shared invoice detail partial.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once __DIR__ . '/ApprovalMasterDataStatus.php';

final class ApprovalInvoiceReader
{
    private const LATEST_REJECTION_JOIN =
        'LEFT JOIN (SELECT INVOICE_ID, MAX(APPROVAL_LOG_ID) AS LOG_ID FROM APPROVAL_LOGS WHERE ACTION_TYPE = \'REJECTED\' GROUP BY INVOICE_ID) lr '
        . 'ON lr.INVOICE_ID = i.INVOICE_ID LEFT JOIN APPROVAL_LOGS rl ON rl.APPROVAL_LOG_ID = lr.LOG_ID';

    private ApprovalMasterDataStatus $status;

    /**
     * @param OracleDatabase|object $db Any adapter with the OracleDatabase method set.
     * @param ApprovalMasterData|null $masterData Where vendor and GL account activity is read; defaults to Sage Intacct.
     */
    public function __construct(private $db, ?ApprovalMasterData $masterData = null)
    {
        $this->status = new ApprovalMasterDataStatus($masterData);
    }

    /** Why vendor and GL activity could not be read from Sage Intacct, or null when every lookup worked. */
    public function masterDataError(): ?string
    {
        return $this->status->error();
    }

    /** Label shown in the bill lists. */
    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'EXTRACTED' => 'Extracted',
            'PENDING_APPROVAL' => 'Submitted',
            'PARTIALLY_APPROVED' => 'Partially approved',
            'APPROVED' => 'Approved',
            'REJECTED' => 'Rejected',
            default => $status,
        };
    }

    /**
     * Every bill uploaded through Ingestion (a confirmed upload), newest update first; bills are shared, so there is no owner filter.
     * Seeded bills with no upload are not listed, and neither is a submitted bill with no required approval levels.
     *
     * @return list<array<string, mixed>>
     */
    public function listAll(): array
    {
        $rows = $this->db->select(
            'SELECT i.INVOICE_ID, i.INVOICE_NUMBER, v.VENDOR_NAME, i.INVOICE_DATE, i.TOTAL_AMOUNT, i.CURRENCY_CODE, i.STATUS, '
            . 'sl.MODIFIED_BY AS SUBMITTED_BY, sl.MODIFIED_AT AS SUBMITTED_AT, rl.MODIFIED_BY AS REJECT_BY, rl.COMMENTS AS REJECT_REASON, '
            . '(SELECT MAX(u.UPLOAD_ID) FROM INVOICE_UPLOADS u WHERE u.INVOICE_ID = i.INVOICE_ID AND u.STATUS = \'CONFIRMED\') AS UPLOAD_ID, '
            . '(SELECT u.UPLOADED_BY FROM INVOICE_UPLOADS u WHERE u.UPLOAD_ID = (SELECT MAX(m.UPLOAD_ID) FROM INVOICE_UPLOADS m WHERE m.INVOICE_ID = i.INVOICE_ID AND m.STATUS = \'CONFIRMED\')) AS UPLOAD_OWNER_ID '
            . 'FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID '
            . 'LEFT JOIN (SELECT INVOICE_ID, MAX(APPROVAL_LOG_ID) AS LOG_ID FROM APPROVAL_LOGS WHERE ACTION_TYPE = \'SUBMITTED\' GROUP BY INVOICE_ID) ls ON ls.INVOICE_ID = i.INVOICE_ID '
            . 'LEFT JOIN APPROVAL_LOGS sl ON sl.APPROVAL_LOG_ID = ls.LOG_ID '
            . self::LATEST_REJECTION_JOIN . ' '
            . 'WHERE EXISTS (SELECT 1 FROM INVOICE_UPLOADS cu WHERE cu.INVOICE_ID = i.INVOICE_ID AND cu.STATUS = \'CONFIRMED\') '
            . 'AND NOT (i.STATUS IN (\'PENDING_APPROVAL\', \'PARTIALLY_APPROVED\') AND i.REQUIRED_APPROVAL_LEVELS IS NULL) '
            . 'ORDER BY i.UPDATED_AT DESC, i.INVOICE_ID DESC'
        );

        $summaries = $this->status->summarize($this->db, array_column($rows, 'INVOICE_ID'));

        return array_map(static fn (array $row): array => [
            'id' => (int) $row['INVOICE_ID'],
            'upload_id' => $row['UPLOAD_ID'] === null ? null : (int) $row['UPLOAD_ID'],
            'upload_owner_id' => $row['UPLOAD_OWNER_ID'] === null ? null : (int) $row['UPLOAD_OWNER_ID'],
            'invoice_number' => $row['INVOICE_NUMBER'],
            'vendor_name' => $row['VENDOR_NAME'],
            'invoice_date' => $row['INVOICE_DATE'],
            'total_amount' => $row['TOTAL_AMOUNT'],
            'currency_code' => $row['CURRENCY_CODE'],
            'status' => $row['STATUS'],
            'status_label' => self::statusLabel((string) $row['STATUS']),
            'submitted_by' => $row['SUBMITTED_BY'],
            'submitted_at' => self::dateOnly($row['SUBMITTED_AT']),
            'rejected_by' => $row['STATUS'] === 'REJECTED' ? $row['REJECT_BY'] : null,
            'rejection_reason' => $row['STATUS'] === 'REJECTED' ? (string) $row['REJECT_REASON'] : null,
            'gl_status' => $summaries[(int) $row['INVOICE_ID']]['gl_status'],
            'vendor_status' => $summaries[(int) $row['INVOICE_ID']]['vendor_status'],
            'vendor_ok' => $summaries[(int) $row['INVOICE_ID']]['vendor_ok'],
        ], $rows);
    }

    /**
     * Bills past the Extracted stage, with who submitted them and who decided each level of the latest submission.
     * A submitted bill with no required approval levels is not listed.
     *
     * @return list<array<string, mixed>>
     */
    public function listWaiting(): array
    {
        $rows = $this->db->select(
            'SELECT i.INVOICE_ID, i.INVOICE_NUMBER, v.VENDOR_NAME, i.TOTAL_AMOUNT, i.CURRENCY_CODE, i.STATUS, i.REQUIRED_APPROVAL_LEVELS, '
            . 'sl.MODIFIED_BY AS SUBMITTED_BY, sl.MODIFIED_AT AS SUBMITTED_AT, '
            . 'a1.MODIFIED_BY AS LEVEL1_BY, a1.MODIFIED_AT AS LEVEL1_AT, a2.MODIFIED_BY AS LEVEL2_BY, a2.MODIFIED_AT AS LEVEL2_AT, '
            . 'rj.APPROVAL_LEVEL AS REJECT_LEVEL, rj.MODIFIED_BY AS REJECT_BY, rj.COMMENTS AS REJECT_REASON '
            . 'FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID '
            . 'LEFT JOIN (SELECT INVOICE_ID, MAX(APPROVAL_LOG_ID) AS LOG_ID FROM APPROVAL_LOGS WHERE ACTION_TYPE = \'SUBMITTED\' GROUP BY INVOICE_ID) ls ON ls.INVOICE_ID = i.INVOICE_ID '
            . 'LEFT JOIN APPROVAL_LOGS sl ON sl.APPROVAL_LOG_ID = ls.LOG_ID '
            . 'LEFT JOIN (SELECT INVOICE_ID, MAX(APPROVAL_LOG_ID) AS LOG_ID FROM APPROVAL_LOGS WHERE ACTION_TYPE = \'APPROVED\' AND APPROVAL_LEVEL = 1 GROUP BY INVOICE_ID) la1 '
            . 'ON la1.INVOICE_ID = i.INVOICE_ID AND la1.LOG_ID > ls.LOG_ID '
            . 'LEFT JOIN APPROVAL_LOGS a1 ON a1.APPROVAL_LOG_ID = la1.LOG_ID '
            . 'LEFT JOIN (SELECT INVOICE_ID, MAX(APPROVAL_LOG_ID) AS LOG_ID FROM APPROVAL_LOGS WHERE ACTION_TYPE = \'APPROVED\' AND APPROVAL_LEVEL = 2 GROUP BY INVOICE_ID) la2 '
            . 'ON la2.INVOICE_ID = i.INVOICE_ID AND la2.LOG_ID > ls.LOG_ID '
            . 'LEFT JOIN APPROVAL_LOGS a2 ON a2.APPROVAL_LOG_ID = la2.LOG_ID '
            . 'LEFT JOIN (SELECT INVOICE_ID, MAX(APPROVAL_LOG_ID) AS LOG_ID FROM APPROVAL_LOGS WHERE ACTION_TYPE = \'REJECTED\' GROUP BY INVOICE_ID) lrj ON lrj.INVOICE_ID = i.INVOICE_ID '
            . 'LEFT JOIN APPROVAL_LOGS rj ON rj.APPROVAL_LOG_ID = lrj.LOG_ID '
            . 'WHERE i.STATUS IN (\'PENDING_APPROVAL\', \'PARTIALLY_APPROVED\') AND i.REQUIRED_APPROVAL_LEVELS IS NOT NULL '
            . 'ORDER BY i.UPDATED_AT DESC, i.INVOICE_ID DESC'
        );

        return array_map(static function (array $row): array {
            $status = (string) $row['STATUS'];
            $decided = in_array($status, ['PARTIALLY_APPROVED', 'APPROVED'], true);
            return [
                'id' => (int) $row['INVOICE_ID'],
                'invoice_number' => $row['INVOICE_NUMBER'],
                'vendor_name' => $row['VENDOR_NAME'],
                'total_amount' => $row['TOTAL_AMOUNT'],
                'currency_code' => $row['CURRENCY_CODE'],
                'required_levels' => $row['REQUIRED_APPROVAL_LEVELS'] === null ? null : (int) $row['REQUIRED_APPROVAL_LEVELS'],
                'status' => $status,
                'stage' => self::statusLabel($status),
                'submitted_by' => $row['SUBMITTED_BY'],
                'submitted_at' => self::dateOnly($row['SUBMITTED_AT']),
                'level1_by' => $decided ? $row['LEVEL1_BY'] : null,
                'level1_at' => $decided ? self::dateOnly($row['LEVEL1_AT']) : null,
                'level2_by' => $status === 'APPROVED' ? $row['LEVEL2_BY'] : null,
                'level2_at' => $status === 'APPROVED' ? self::dateOnly($row['LEVEL2_AT']) : null,
                'rejection' => $status === 'REJECTED' && $row['REJECT_LEVEL'] !== null
                    ? ['level' => (int) $row['REJECT_LEVEL'], 'by' => $row['REJECT_BY'], 'reason' => (string) $row['REJECT_REASON']]
                    : null,
            ];
        }, $rows);
    }

    /** Keeps only the date part of an Oracle timestamp, such as 15-DEC-26. */
    private static function dateOnly(?string $timestamp): ?string
    {
        return $timestamp === null ? null : (preg_split('/\s+/', trim($timestamp))[0] ?? null);
    }

    /** One page of All bills; the search matches invoice number, vendor, status and invoice date. */
    public function pageAll(string $search, string $status, int $page, int $perPage): array
    {
        $rows = self::filter($this->listAll(), $search, $status, ['invoice_number', 'vendor_name', 'status_label', 'invoice_date']);
        return self::paginate($rows, $page, $perPage);
    }

    /** One page of Waiting approvals; the search also matches the people who acted. */
    public function pageWaiting(string $search, string $status, int $page, int $perPage): array
    {
        $rows = self::filter($this->listWaiting(), $search, $status, ['invoice_number', 'vendor_name', 'stage', 'submitted_by', 'level1_by', 'level2_by']);
        return self::paginate($rows, $page, $perPage);
    }

    public const PAGE_SIZES = [25, 50];

    /**
     * Slices rows into a page; an unknown page size falls back to 25 and the page is kept within range.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, pages: int, per_page: int, from: int, to: int}
     */
    public static function paginate(array $rows, int $page, int $perPage): array
    {
        $perPage = in_array($perPage, self::PAGE_SIZES, true) ? $perPage : self::PAGE_SIZES[0];
        $total = count($rows);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        $offset = ($page - 1) * $perPage;
        $slice = array_slice($rows, $offset, $perPage);

        return [
            'rows' => $slice,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'per_page' => $perPage,
            'from' => $total === 0 ? 0 : $offset + 1,
            'to' => $offset + count($slice),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $searchKeys
     * @return list<array<string, mixed>>
     */
    private static function filter(array $rows, string $search, string $status, array $searchKeys): array
    {
        $term = mb_strtolower(trim($search));
        return array_values(array_filter($rows, static function (array $row) use ($term, $status, $searchKeys): bool {
            if ($status !== '' && $row['status'] !== $status) {
                return false;
            }
            if ($term === '') {
                return true;
            }
            foreach ($searchKeys as $key) {
                if (isset($row[$key]) && str_contains(mb_strtolower((string) $row[$key]), $term)) {
                    return true;
                }
            }
            return false;
        }));
    }

    /**
     * Header, lines with GL account details, and log rows grouped into submissions; [] when the invoice does not exist.
     *
     * @return array{invoice?: array<string, mixed>, lines?: list<array<string, mixed>>, submissions?: list<array<string, mixed>>}
     */
    public function detail(int $invoiceId): array
    {
        $row = $this->db->selectOne(
            'SELECT i.INVOICE_ID, i.INVOICE_NUMBER, v.VENDOR_NAME, v.INTACCT_VENDOR_ID AS VENDOR_KEY, i.INVOICE_DATE, i.DUE_DATE, i.CURRENCY_CODE, i.SUBTOTAL_AMOUNT, '
            . 'i.TAX_AMOUNT, i.TOTAL_AMOUNT, i.STATUS, i.REQUIRED_APPROVAL_LEVELS, '
            . 'i.CURRENT_APPROVAL_LEVEL, i.UPDATED_AT, rl.APPROVAL_LEVEL AS REJECT_LEVEL, rl.COMMENTS AS REJECT_REASON '
            . 'FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID '
            . self::LATEST_REJECTION_JOIN . ' WHERE i.INVOICE_ID = :id',
            ['id' => $invoiceId]
        );
        if ($row === null) {
            return [];
        }

        $lines = $this->db->select(
            'SELECT ii.INVOICE_ITEM_ID, ii.LINE_NUMBER, ii.DESCRIPTION, ii.LINE_AMOUNT, ii.GL_ACCOUNT_ID, '
            . 'ga.ACCOUNT_NUMBER, ga.ACCOUNT_NAME, ga.INTACCT_GL_ACCOUNT_ID AS GL_KEY '
            . 'FROM INVOICE_ITEMS ii LEFT JOIN GL_ACCOUNTS ga ON ga.GL_ACCOUNT_ID = ii.GL_ACCOUNT_ID '
            . 'WHERE ii.INVOICE_ID = :id ORDER BY ii.LINE_NUMBER',
            ['id' => $invoiceId]
        );
        $logs = $this->db->select(
            'SELECT APPROVAL_LOG_ID, APPROVAL_LEVEL, ACTION_TYPE, MODIFIED_BY, MODIFIED_AT, COMMENTS '
            . 'FROM APPROVAL_LOGS WHERE INVOICE_ID = :id ORDER BY APPROVAL_LOG_ID',
            ['id' => $invoiceId]
        );

        $submitters = array_column(array_filter($logs, static fn (array $log): bool => $log['ACTION_TYPE'] === 'SUBMITTED'), 'MODIFIED_BY');

        $glStatuses = $this->status->glStatuses(array_column($lines, 'GL_KEY'));
        $vendorKey = ApprovalMasterDataStatus::vendorKey($row['VENDOR_KEY'] ?? null);
        $vendorStatuses = $this->status->vendorStatuses([$vendorKey]);
        $unavailable = $this->status->error() !== null;
        if ($vendorKey === '') {
            [$vendorLabel, $vendorOk] = ['Not linked to Sage Intacct', false];
        } elseif ($unavailable) {
            [$vendorLabel, $vendorOk] = ['Unavailable', null];
        } elseif (($vendorStatuses[$vendorKey] ?? null) === null) {
            [$vendorLabel, $vendorOk] = ['Not found in Sage Intacct', false];
        } else {
            $vendorOk = ApprovalMasterDataStatus::vendorActive($vendorStatuses[$vendorKey]);
            $vendorLabel = $vendorOk ? 'Active' : ($vendorStatuses[$vendorKey] === 'INACTIVE' ? 'Inactive' : 'Not active');
        }

        return [
            'invoice' => [
                'id' => (int) $row['INVOICE_ID'],
                'invoice_number' => $row['INVOICE_NUMBER'],
                'vendor_name' => $row['VENDOR_NAME'],
                'vendor_status' => $vendorLabel,
                'vendor_ok' => $vendorOk,
                'master_data_error' => $this->status->error(),
                'invoice_date' => $row['INVOICE_DATE'],
                'due_date' => $row['DUE_DATE'],
                'currency_code' => $row['CURRENCY_CODE'],
                'subtotal_amount' => $row['SUBTOTAL_AMOUNT'],
                'tax_amount' => $row['TAX_AMOUNT'],
                'total_amount' => $row['TOTAL_AMOUNT'],
                'status' => $row['STATUS'],
                'status_label' => self::statusLabel((string) $row['STATUS']),
                'status_text' => $row['STATUS'] === 'REJECTED' && $row['REJECT_LEVEL'] !== null
                    ? 'Rejected at level ' . (int) $row['REJECT_LEVEL'] . ': ' . (string) $row['REJECT_REASON']
                    : self::statusLabel((string) $row['STATUS']),
                'rejection' => $row['STATUS'] === 'REJECTED' && $row['REJECT_LEVEL'] !== null
                    ? ['level' => (int) $row['REJECT_LEVEL'], 'reason' => (string) $row['REJECT_REASON']]
                    : null,
                'submitted_by' => $submitters === [] ? null : end($submitters),
                'required_levels' => $row['REQUIRED_APPROVAL_LEVELS'] === null ? null : (int) $row['REQUIRED_APPROVAL_LEVELS'],
                'current_level' => (int) $row['CURRENT_APPROVAL_LEVEL'],
                'updated_at' => $row['UPDATED_AT'],
            ],
            'lines' => array_map(static function (array $line) use ($glStatuses, $unavailable): array {
                $key = trim((string) ($line['GL_KEY'] ?? ''));
                $status = $glStatuses[$key] ?? null;
                if ($line['ACCOUNT_NUMBER'] === null) {
                    [$state, $active] = [null, null];
                } elseif ($unavailable) {
                    [$state, $active] = ['Unavailable', null];
                } elseif ($key === '') {
                    [$state, $active] = ['Not linked to Sage Intacct', false];
                } elseif ($status === null) {
                    [$state, $active] = ['Not found in Sage Intacct', false];
                } else {
                    $active = ApprovalMasterDataStatus::glActive($status);
                    [$state, $active] = [$active ? 'Active' : 'Inactive', $active];
                }

                return [
                    'item_id' => (int) $line['INVOICE_ITEM_ID'],
                    'line_number' => (int) $line['LINE_NUMBER'],
                    'description' => $line['DESCRIPTION'],
                    'amount' => $line['LINE_AMOUNT'],
                    'gl_account_id' => $line['GL_ACCOUNT_ID'] === null ? null : (int) $line['GL_ACCOUNT_ID'],
                    'gl_account_number' => $line['ACCOUNT_NUMBER'],
                    'gl_account_name' => $line['ACCOUNT_NAME'],
                    'gl_active' => $active,
                    'gl_state' => $state,
                ];
            }, $lines),
            'submissions' => $this->groupSubmissions($logs),
        ];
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
function approvalInvoiceDetail(int $invoiceId, $db = null, ?ApprovalMasterData $masterData = null): array
{
    return (new ApprovalInvoiceReader($db ?? intelliFlowDatabase(), $masterData))->detail($invoiceId);
}
