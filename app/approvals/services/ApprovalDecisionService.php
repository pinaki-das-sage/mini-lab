<?php
/**
 * Purpose: Approves or rejects one invoice at an approval level in a single Oracle transaction with exactly one audit log row.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/common/auth/permissions.php';
require_once __DIR__ . '/ApprovalTransitions.php';
require_once dirname(__DIR__) . '/ApprovalLogRepository.php';
require_once dirname(__DIR__) . '/GlCodingValidator.php';

/**
 * Required levels are read from INVOICES.REQUIRED_APPROVAL_LEVELS (set at submit), never recomputed here.
 * Every method returns ['ok', 'code', 'message', 'warnings', ...] instead of throwing, so screens can show the message.
 */
final class ApprovalDecisionService
{
    public const MAX_REASON_LENGTH = 1000;
    public const MAX_BULK = 200;
    /** Log rows after the invoice's latest SUBMITTED row belong to the current approval cycle (alias the log table as l). */
    public const CURRENT_CYCLE = 'l.APPROVAL_LOG_ID > (SELECT COALESCE(MAX(s.APPROVAL_LOG_ID), 0) FROM APPROVAL_LOGS s WHERE s.INVOICE_ID = l.INVOICE_ID AND s.ACTION_TYPE = \'SUBMITTED\')';

    private ApprovalLogRepository $log;

    /**
     * @param OracleDatabase|object $db Any adapter with the OracleDatabase method set (tests use SQLite).
     * @param ApprovalMasterData|null $masterData Where vendor and GL account activity is read; defaults to Sage Intacct.
     */
    public function __construct(private $db, private ?ApprovalMasterData $masterData = null)
    {
        $this->log = new ApprovalLogRepository($db);
    }

    public function approve(array $user, int $invoiceId, int $level): array
    {
        return $this->decide($user, $invoiceId, $level, ApprovalTransitions::APPROVE, null);
    }

    public function reject(array $user, int $invoiceId, int $level, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            return $this->refuse($invoiceId, null, 'reason_required', 'A reason is required to reject an invoice.');
        }
        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            return $this->refuse($invoiceId, null, 'reason_too_long', 'The rejection reason must be at most ' . self::MAX_REASON_LENGTH . ' characters.');
        }
        return $this->decide($user, $invoiceId, $level, ApprovalTransitions::REJECT, $reason);
    }

    /**
     * Approves each invoice in its own transaction, so one failure does not undo the others.
     *
     * @param list<int> $invoiceIds
     * @return array{ok: bool, code: string, message: string, warnings: list<string>, results: list<array<string, mixed>>}
     */
    public function approveMany(array $user, array $invoiceIds, int $level): array
    {
        $invoiceIds = array_values(array_unique(array_filter($invoiceIds, static fn ($id): bool => is_int($id) && $id > 0)));
        if ($invoiceIds === []) {
            return ['ok' => false, 'code' => 'none_selected', 'message' => 'Select at least one invoice to approve.', 'warnings' => [], 'results' => []];
        }
        if (count($invoiceIds) > self::MAX_BULK) {
            return ['ok' => false, 'code' => 'too_many', 'message' => 'Approve at most ' . self::MAX_BULK . ' invoices at a time.', 'warnings' => [], 'results' => []];
        }

        $results = [];
        $lines = [];
        $approved = 0;
        foreach ($invoiceIds as $invoiceId) {
            $result = $this->approve($user, $invoiceId, $level);
            $results[] = $result;
            $approved += $result['ok'] ? 1 : 0;
            $name = $result['invoice_number'] ?? ('#' . $invoiceId);
            $lines[] = $result['ok']
                ? $name . ': ' . ($result['status'] === 'PARTIALLY_APPROVED' ? 'approved at level 1, now waits for level 2.' : 'approved.')
                : $name . ': not approved. ' . $result['message'] . ($result['warnings'] === [] ? '' : ' ' . implode(' ', $result['warnings']));
        }
        $failed = count($invoiceIds) - $approved;

        return [
            'ok' => $failed === 0,
            'code' => $failed === 0 ? 'bulk_approved' : 'bulk_partial',
            'message' => 'Approved ' . $approved . ' of ' . count($invoiceIds) . ' selected invoice' . (count($invoiceIds) === 1 ? '' : 's') . ($failed === 0 ? '.' : '; ' . $failed . ' could not be approved.'),
            'warnings' => $lines,
            'results' => $results,
        ];
    }

    private function decide(array $user, int $invoiceId, int $level, string $action, ?string $reason): array
    {
        if (!in_array($level, [1, 2], true)) {
            return $this->refuse($invoiceId, null, 'invalid', 'The approval level must be 1 or 2.');
        }
        $userId = (int) ($user['id'] ?? 0);
        if ($userId <= 0 || (string) ($user['username'] ?? '') === '') {
            return $this->refuse($invoiceId, null, 'forbidden', 'Sign in to take approval decisions.');
        }
        if ($invoiceId <= 0) {
            return $this->refuse($invoiceId, null, 'not_found', 'Invoice not found.');
        }

        $this->db->beginTransaction();
        try {
            // Locking the invoice row serialises concurrent decisions on the same invoice.
            $invoice = $this->db->selectOne(
                'SELECT INVOICE_ID, INVOICE_NUMBER, STATUS, REQUIRED_APPROVAL_LEVELS, CURRENT_APPROVAL_LEVEL FROM INVOICES WHERE INVOICE_ID = :id FOR UPDATE',
                ['id' => $invoiceId]
            );
            if ($invoice === null) {
                return $this->abort($invoiceId, null, 'not_found', 'Invoice not found.');
            }
            $number = (string) $invoice['INVOICE_NUMBER'];
            $state = [
                'status' => (string) $invoice['STATUS'],
                'approval_level' => (int) $invoice['CURRENT_APPROVAL_LEVEL'],
                'required_levels' => $invoice['REQUIRED_APPROVAL_LEVELS'] === null ? null : (int) $invoice['REQUIRED_APPROVAL_LEVELS'],
            ];

            $transition = ApprovalTransitions::find($state, $action);
            if ($transition === null || $transition['from_level'] !== $level - 1 || $state['required_levels'] === null) {
                return $this->abort($invoiceId, $number, 'stale', 'Stale action: invoice ' . $number . ' is now ' . $state['status']
                    . ' and no longer waiting for this level ' . $level . ' decision. Refresh the page and check its status.');
            }
            if (!intelliFlowCanApproveAtLevel($user, $level)) {
                return $this->abort($invoiceId, $number, 'forbidden', 'You do not have permission to decide at approval level ' . $level . '.');
            }
            if ($action === ApprovalTransitions::APPROVE) {
                try {
                    $problems = (new GlCodingValidator($this->db, $this->masterData))->validate($invoiceId);
                } catch (ApprovalMasterDataUnavailableException $error) {
                    error_log('Approval blocked for invoice ' . $invoiceId . ': ' . $error->getMessage());
                    return $this->abort($invoiceId, $number, 'master_data_unavailable',
                        'Sage Intacct could not be reached to check the vendor and GL accounts of invoice ' . $number . '. Try again shortly.');
                }
                $lineErrors = array_map(
                    static fn (array $error): string => $error['line_number'] > 0 ? 'Line ' . $error['line_number'] . ': ' . $error['error'] . '.' : $error['error'] . '.',
                    $problems
                );
                if ($lineErrors !== []) {
                    return $this->abort($invoiceId, $number, 'gl_errors', 'Fix the GL coding before approving invoice ' . $number . '.', $lineErrors);
                }
            }

            $target = ApprovalTransitions::target($transition, $state['required_levels']);
            $changed = $this->db->execute(
                'UPDATE INVOICES SET STATUS = :new_status, CURRENT_APPROVAL_LEVEL = :new_level, UPDATED_AT = SYSTIMESTAMP '
                . 'WHERE INVOICE_ID = :id AND STATUS = :old_status AND CURRENT_APPROVAL_LEVEL = :old_level',
                ['new_status' => $target['status'], 'new_level' => $target['level'], 'id' => $invoiceId,
                    'old_status' => $state['status'], 'old_level' => $state['approval_level']]
            );
            if ($changed !== 1) {
                return $this->abort($invoiceId, $number, 'stale', 'Stale action: invoice ' . $number . ' changed. Refresh the page and check its status.');
            }
            $this->log->append($user, $invoiceId, $transition['log_action'], $transition['log_level'], $reason);
            // The invoice row is locked, so the newest log row for it is the one just written.
            $logId = (int) $this->db->selectOne('SELECT MAX(APPROVAL_LOG_ID) AS ID FROM APPROVAL_LOGS WHERE INVOICE_ID = :id', ['id' => $invoiceId])['ID'];
            $this->db->commit();
        } catch (Throwable $error) {
            $this->rollbackQuietly();
            error_log('Approval ' . strtolower($action) . ' failed for invoice ' . $invoiceId . ' level ' . $level . ' user ' . $userId . ': ' . $error->getMessage());
            return $this->refuse($invoiceId, $number ?? null, 'error', 'The decision could not be saved and nothing was changed. Please try again.');
        }

        [$code, $message] = match ($target['status']) {
            'APPROVED' => ['approved', 'Invoice ' . $number . ' approved.'],
            'PARTIALLY_APPROVED' => ['partially_approved', 'Invoice ' . $number . ' approved at level 1. It now waits for level 2 approval.'],
            default => ['rejected', 'Invoice ' . $number . ' rejected. It goes back to the submitter to fix and resubmit.'],
        };
        return [
            'ok' => true, 'code' => $code, 'message' => $message, 'warnings' => [],
            'invoice_id' => $invoiceId, 'invoice_number' => $number, 'status' => $target['status'],
            'approval_level' => $target['level'], 'log_id' => $logId, 'transition' => $transition['id'],
        ];
    }

    /** Rolls back the open transaction and returns a refusal. */
    private function abort(int $invoiceId, ?string $number, string $code, string $message, array $warnings = []): array
    {
        $this->rollbackQuietly();
        return $this->refuse($invoiceId, $number, $code, $message, $warnings);
    }

    /** @param list<string> $warnings */
    private function refuse(int $invoiceId, ?string $number, string $code, string $message, array $warnings = []): array
    {
        return [
            'ok' => false, 'code' => $code, 'message' => $message, 'warnings' => $warnings,
            'invoice_id' => $invoiceId, 'invoice_number' => $number, 'status' => null,
            'approval_level' => null, 'log_id' => null, 'transition' => null,
        ];
    }

    private function rollbackQuietly(): void
    {
        try {
            $this->db->rollback();
        } catch (Throwable $ignored) {
            // No transaction was active, so there is nothing to undo.
        }
    }
}
