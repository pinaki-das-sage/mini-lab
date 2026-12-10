<?php
/**
 * Purpose: Records level 1 and level 2 approve and reject decisions in one Oracle transaction with an audit log entry.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once __DIR__ . '/ApprovalTransitions.php';
require_once dirname(__DIR__) . '/ApprovalLogRepository.php';
require_once dirname(__DIR__) . '/GlCodingValidator.php';

class ApprovalException extends RuntimeException {}
/** The invoice does not exist. */
final class ApprovalNotFoundException extends ApprovalException {}
/** The invoice changed since the user loaded it, or the action does not apply to its current state. */
final class ApprovalStaleException extends ApprovalException {}
/** The user is not allowed to take this decision. */
final class ApprovalForbiddenException extends ApprovalException {}
/** The request or the invoice data is invalid; errors lists one message per problem. */
final class ApprovalValidationException extends ApprovalException
{
    private array $errors;

    public function __construct(string $message, array $errors = [])
    {
        parent::__construct($message);
        $this->errors = $errors === [] ? [$message] : $errors;
    }

    public function errors(): array { return $this->errors; }
}

/**
 * Approval progress lives on INVOICES (CREATED_BY, REQUIRED_APPROVAL_LEVELS, CURRENT_APPROVAL_LEVEL);
 * APPROVAL_LOGS is the audit trail and identifies the level 1 approver of the current cycle.
 * Invoices without CREATED_BY are legacy and read-only.
 */
final class ApprovalService
{
    private const MAX_REASON_LENGTH = 1000;
    /** Log rows after the invoice's latest SUBMITTED row belong to the current approval cycle. */
    private const CURRENT_CYCLE = 'l.APPROVAL_LOG_ID > (SELECT COALESCE(MAX(s.APPROVAL_LOG_ID), 0) FROM APPROVAL_LOGS s WHERE s.INVOICE_ID = l.INVOICE_ID AND s.ACTION_TYPE = \'SUBMITTED\')';

    private $db;
    private ApprovalLogRepository $log;

    /** @param OracleDatabase|object $db Any adapter with the OracleDatabase method set (tests use SQLite). */
    public function __construct($db)
    {
        $this->db = $db;
        $this->log = new ApprovalLogRepository($db);
    }

    /**
     * $expectedLevel is the level the user's screen showed (0 on the level 1 screen, 1 on the level 2 screen).
     * A mismatch means the invoice moved on, so the decision is refused instead of applied to a different state.
     */
    public function approve(int $invoiceId, array $user, int $expectedLevel): array
    {
        return $this->decide($invoiceId, $user, $expectedLevel, ApprovalTransitions::APPROVE, null);
    }

    public function reject(int $invoiceId, array $user, int $expectedLevel, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') { throw new ApprovalValidationException('A reason is required to reject an invoice.'); }
        if (mb_strlen($reason) > self::MAX_REASON_LENGTH) {
            throw new ApprovalValidationException('The rejection reason must be at most ' . self::MAX_REASON_LENGTH . ' characters.');
        }
        return $this->decide($invoiceId, $user, $expectedLevel, ApprovalTransitions::REJECT, $reason);
    }

    /**
     * Invoices waiting for a decision at the given level (1 or 2), oldest first; legacy invoices are excluded.
     * Invoices the user may not decide on (own invoice, or own level 1 approval) are listed with a blocked reason.
     */
    public function queue(array $user, int $level): array
    {
        if (!in_array($level, [1, 2], true)) { throw new ApprovalValidationException('The approval level must be 1 or 2.'); }
        if (!intelliFlowCan($user, 'approvals', 'read') || !intelliFlowCanApproveAtLevel($user, $level)) {
            throw new ApprovalForbiddenException('You do not have access to the level ' . $level . ' approval queue.');
        }
        $waiting = $level === 1
            ? "i.STATUS = 'PENDING_APPROVAL' AND i.CURRENT_APPROVAL_LEVEL = 0"
            : "i.STATUS = 'PARTIALLY_APPROVED' AND i.CURRENT_APPROVAL_LEVEL = 1 AND i.REQUIRED_APPROVAL_LEVELS = 2";

        $invoices = $this->db->select(
            "SELECT i.INVOICE_ID, i.INVOICE_NUMBER, i.TOTAL_AMOUNT, i.CURRENCY_CODE, i.CREATED_BY, i.REQUIRED_APPROVAL_LEVELS,
                    TO_CHAR(i.INVOICE_DATE, 'YYYY-MM-DD') AS INVOICE_DATE, TO_CHAR(i.DUE_DATE, 'YYYY-MM-DD') AS DUE_DATE,
                    v.VENDOR_NAME, u.USERNAME AS CREATED_BY_USERNAME
             FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID LEFT JOIN APP_USERS u ON u.USER_ID = i.CREATED_BY
             WHERE {$waiting} AND i.CREATED_BY IS NOT NULL
             ORDER BY i.INVOICE_DATE, i.INVOICE_ID"
        );
        $level1Approvers = [];
        if ($level === 2) {
            foreach ($this->db->select(
                "SELECT l.INVOICE_ID, l.MODIFIED_BY, l.MODIFIED_BY_USER_ID FROM APPROVAL_LOGS l JOIN INVOICES i ON i.INVOICE_ID = l.INVOICE_ID
                 WHERE {$waiting} AND l.ACTION_TYPE = 'APPROVED' AND l.APPROVAL_LEVEL = 1 AND " . self::CURRENT_CYCLE . '
                 ORDER BY l.APPROVAL_LOG_ID'
            ) as $row) {
                $level1Approvers[(int) $row['INVOICE_ID']] = $row;
            }
        }

        $userId = (int) ($user['id'] ?? 0);
        $items = [];
        foreach ($invoices as $invoice) {
            $invoiceId = (int) $invoice['INVOICE_ID'];
            $approver = $level1Approvers[$invoiceId] ?? null;
            $blockedReason = null;
            if ((int) $invoice['CREATED_BY'] === $userId) {
                $blockedReason = 'You submitted this invoice.';
            } elseif ($approver !== null && $this->isActor($approver, $user)) {
                $blockedReason = 'You approved level 1 of this invoice.';
            }
            $items[] = [
                'invoiceId' => $invoiceId,
                'invoiceNumber' => $invoice['INVOICE_NUMBER'],
                'vendorName' => $invoice['VENDOR_NAME'],
                'invoiceDate' => $invoice['INVOICE_DATE'],
                'dueDate' => $invoice['DUE_DATE'],
                'currencyCode' => $invoice['CURRENCY_CODE'],
                'totalAmount' => (float) $invoice['TOTAL_AMOUNT'],
                'requiredLevels' => (int) $invoice['REQUIRED_APPROVAL_LEVELS'],
                'submittedBy' => $invoice['CREATED_BY_USERNAME'],
                'level1ApprovedBy' => $approver['MODIFIED_BY'] ?? null,
                'blockedReason' => $blockedReason,
            ];
        }
        return $items;
    }

    private function decide(int $invoiceId, array $user, int $expectedLevel, string $action, ?string $reason): array
    {
        if ((string) ($user['username'] ?? '') === '' || (int) ($user['id'] ?? 0) <= 0) {
            throw new ApprovalForbiddenException('Sign in to take approval decisions.');
        }

        $this->db->beginTransaction();
        try {
            // Locking the invoice row serialises concurrent decisions on the same invoice.
            $invoice = $this->db->selectOne(
                'SELECT INVOICE_ID, STATUS, CREATED_BY, REQUIRED_APPROVAL_LEVELS, CURRENT_APPROVAL_LEVEL FROM INVOICES WHERE INVOICE_ID = :id FOR UPDATE',
                ['id' => $invoiceId]
            );
            if ($invoice === null) { throw new ApprovalNotFoundException('Invoice not found.'); }
            if ($invoice['CREATED_BY'] === null) {
                throw new ApprovalStaleException('Legacy invoices are read-only and cannot be approved or rejected.');
            }
            $state = [
                'status' => $invoice['STATUS'],
                'approval_level' => (int) $invoice['CURRENT_APPROVAL_LEVEL'],
                'required_levels' => $invoice['REQUIRED_APPROVAL_LEVELS'] === null ? null : (int) $invoice['REQUIRED_APPROVAL_LEVELS'],
                'created_by' => (int) $invoice['CREATED_BY'],
            ];

            $transition = ApprovalTransitions::find($state, $action);
            if ($transition === null || $transition['from_level'] !== $expectedLevel || $state['required_levels'] === null) {
                throw new ApprovalStaleException('This invoice was changed by someone else. Refresh and try again.');
            }
            if (!intelliFlowCan($user, 'approvals', 'read') || !ApprovalTransitions::isPermitted($transition, $user, $state)) {
                throw new ApprovalForbiddenException('You are not allowed to take this decision at this approval level.');
            }
            if ($state['created_by'] === (int) $user['id']) {
                throw new ApprovalForbiddenException('You cannot approve or reject an invoice you submitted.');
            }
            if ($state['approval_level'] === 1) {
                $level1 = $this->level1Approver($invoiceId);
                if ($level1 !== null && $this->isActor($level1, $user)) {
                    throw new ApprovalForbiddenException('The level 2 decision must be taken by a different person from the level 1 approver.');
                }
            }
            if ($action === ApprovalTransitions::APPROVE) {
                $lineErrors = array_map(
                    static fn (array $error): string => $error['line_number'] > 0 ? 'Line ' . $error['line_number'] . ': ' . $error['error'] . '.' : $error['error'] . '.',
                    (new GlCodingValidator($this->db))->validate($invoiceId)
                );
                if ($lineErrors !== []) { throw new ApprovalValidationException('Fix the GL coding before approving.', $lineErrors); }
            }

            $target = ApprovalTransitions::target($transition, $state['required_levels']);
            $this->db->execute(
                'UPDATE INVOICES SET STATUS = :status, CURRENT_APPROVAL_LEVEL = :approval_level, UPDATED_AT = SYSTIMESTAMP WHERE INVOICE_ID = :id',
                ['status' => $target['status'], 'approval_level' => $target['level'], 'id' => $invoiceId]
            );
            $this->log->append($user, $invoiceId, $transition['log_action'], $transition['log_level'], $reason);
            // The invoice row is locked, so the newest log row for it is the one just written.
            $logId = (int) $this->db->selectOne('SELECT MAX(APPROVAL_LOG_ID) AS ID FROM APPROVAL_LOGS WHERE INVOICE_ID = :id', ['id' => $invoiceId])['ID'];
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }

        return ['invoiceId' => $invoiceId, 'status' => $target['status'], 'approvalLevel' => $target['level'],
            'approvalLogId' => $logId, 'transition' => $transition['id']];
    }

    /** The level 1 APPROVED row of the invoice's current cycle, or null. */
    private function level1Approver(int $invoiceId): ?array
    {
        $rows = $this->db->select(
            "SELECT l.MODIFIED_BY, l.MODIFIED_BY_USER_ID FROM APPROVAL_LOGS l
             WHERE l.INVOICE_ID = :id AND l.ACTION_TYPE = 'APPROVED' AND l.APPROVAL_LEVEL = 1 AND " . self::CURRENT_CYCLE . '
             ORDER BY l.APPROVAL_LOG_ID',
            ['id' => $invoiceId]
        );
        return $rows === [] ? null : $rows[array_key_last($rows)];
    }

    /** Compares by user ID; seed rows without MODIFIED_BY_USER_ID fall back to the username. */
    private function isActor(array $logRow, array $user): bool
    {
        if ($logRow['MODIFIED_BY_USER_ID'] !== null) { return (int) $logRow['MODIFIED_BY_USER_ID'] === (int) ($user['id'] ?? 0); }
        return $logRow['MODIFIED_BY'] === ($user['username'] ?? null);
    }
}
