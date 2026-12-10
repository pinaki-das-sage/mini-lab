<?php
/**
 * Purpose: Records level 1 and level 2 approve and reject decisions in one Oracle transaction with an audit log entry.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once __DIR__ . '/ApprovalTransitions.php';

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
 * The approval state is derived from APPROVAL_LOGS, so no extra INVOICES columns are needed:
 * the current cycle starts at the latest SUBMITTED row, its submitter is treated as the invoice owner,
 * and each APPROVED row after it moves the invoice up one level.
 */
final class ApprovalService
{
    /** Placeholder until the business confirms the amount. */
    public const DEFAULT_THRESHOLD = 1000.00;
    private const MAX_REASON_LENGTH = 1000;

    private $db;
    private float $threshold;

    public function __construct($db, float $threshold = self::DEFAULT_THRESHOLD)
    {
        if ($threshold < 0) { throw new InvalidArgumentException('The approval threshold must not be negative.'); }
        $this->db = $db;
        $this->threshold = $threshold;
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

    /** Read-only view of the current cycle for screens: level, required levels, submitter and level 1 approver. */
    public function state(int $invoiceId): array
    {
        $invoice = $this->db->selectOne('SELECT INVOICE_ID, STATUS, TOTAL_AMOUNT FROM INVOICES WHERE INVOICE_ID = :id', ['id' => $invoiceId]);
        if ($invoice === null) { throw new ApprovalNotFoundException('Invoice not found.'); }
        return $this->buildState($invoice);
    }

    /**
     * Invoices waiting for a decision at the given level (1 or 2), oldest first.
     * Invoices the user may not decide on (own submission, or own level 1 approval) are listed with a blocked reason.
     */
    public function queue(array $user, int $level): array
    {
        if (!in_array($level, [1, 2], true)) { throw new ApprovalValidationException('The approval level must be 1 or 2.'); }
        if (!intelliFlowCan($user, 'approvals', 'read') || !intelliFlowCanApproveAtLevel($user, $level)) {
            throw new ApprovalForbiddenException('You do not have access to the level ' . $level . ' approval queue.');
        }
        $username = (string) ($user['username'] ?? '');

        $invoices = $this->db->select(
            "SELECT i.INVOICE_ID, i.INVOICE_NUMBER, i.STATUS, i.TOTAL_AMOUNT, i.CURRENCY_CODE,
                    TO_CHAR(i.INVOICE_DATE, 'YYYY-MM-DD') AS INVOICE_DATE, TO_CHAR(i.DUE_DATE, 'YYYY-MM-DD') AS DUE_DATE, v.VENDOR_NAME
             FROM INVOICES i JOIN VENDORS v ON v.VENDOR_ID = i.VENDOR_ID
             WHERE i.STATUS = 'PENDING_APPROVAL'
             ORDER BY i.INVOICE_DATE, i.INVOICE_ID"
        );
        $logsByInvoice = [];
        foreach ($this->db->select(
            "SELECT l.INVOICE_ID, l.APPROVAL_LOG_ID, l.APPROVAL_LEVEL, l.ACTION_TYPE, l.ACTED_BY
             FROM APPROVAL_LOGS l JOIN INVOICES i ON i.INVOICE_ID = l.INVOICE_ID
             WHERE i.STATUS = 'PENDING_APPROVAL'
               AND l.APPROVAL_LOG_ID >= (SELECT COALESCE(MAX(s.APPROVAL_LOG_ID), 0) FROM APPROVAL_LOGS s WHERE s.INVOICE_ID = l.INVOICE_ID AND s.ACTION_TYPE = 'SUBMITTED')
             ORDER BY l.INVOICE_ID, l.APPROVAL_LOG_ID"
        ) as $row) {
            $logsByInvoice[(int) $row['INVOICE_ID']][] = $row;
        }

        $items = [];
        foreach ($invoices as $invoice) {
            $state = $this->stateFromLogs($invoice, $logsByInvoice[(int) $invoice['INVOICE_ID']] ?? []);
            if ($state['approval_level'] !== $level - 1) { continue; }
            $blockedReason = null;
            if ($state['submitted_by'] !== null && $state['submitted_by'] === $username) {
                $blockedReason = 'You submitted this invoice.';
            } elseif ($state['level1_approved_by'] !== null && $state['level1_approved_by'] === $username) {
                $blockedReason = 'You approved level 1 of this invoice.';
            }
            $items[] = [
                'invoiceId' => $state['invoice_id'],
                'invoiceNumber' => $invoice['INVOICE_NUMBER'],
                'vendorName' => $invoice['VENDOR_NAME'],
                'invoiceDate' => $invoice['INVOICE_DATE'],
                'dueDate' => $invoice['DUE_DATE'],
                'currencyCode' => $invoice['CURRENCY_CODE'],
                'totalAmount' => (float) $invoice['TOTAL_AMOUNT'],
                'requiredLevels' => $state['required_levels'],
                'submittedBy' => $state['submitted_by'],
                'level1ApprovedBy' => $state['level1_approved_by'],
                'blockedReason' => $blockedReason,
            ];
        }
        return $items;
    }

    private function decide(int $invoiceId, array $user, int $expectedLevel, string $action, ?string $reason): array
    {
        $username = (string) ($user['username'] ?? '');
        if ($username === '') { throw new ApprovalForbiddenException('Sign in to take approval decisions.'); }

        $this->db->beginTransaction();
        try {
            // Locking the invoice row serialises concurrent decisions on the same invoice.
            $invoice = $this->db->selectOne(
                'SELECT INVOICE_ID, STATUS, TOTAL_AMOUNT FROM INVOICES WHERE INVOICE_ID = :id FOR UPDATE',
                ['id' => $invoiceId]
            );
            if ($invoice === null) { throw new ApprovalNotFoundException('Invoice not found.'); }
            $state = $this->buildState($invoice);

            if ($state['status'] !== 'PENDING_APPROVAL' || $state['approval_level'] !== $expectedLevel) {
                throw new ApprovalStaleException('This invoice was changed by someone else. Refresh and try again.');
            }
            $transition = ApprovalTransitions::find($state, $action);
            if ($transition === null) {
                throw new ApprovalStaleException('This action is not available for the invoice in its current state.');
            }
            if (!intelliFlowCan($user, 'approvals', 'read') || !ApprovalTransitions::isPermitted($transition, $user, $state)) {
                throw new ApprovalForbiddenException('You are not allowed to take this decision at this approval level.');
            }
            if ($state['submitted_by'] !== null && $state['submitted_by'] === $username) {
                throw new ApprovalForbiddenException('You cannot approve or reject an invoice you submitted.');
            }
            if ($state['level1_approved_by'] !== null && $state['level1_approved_by'] === $username) {
                throw new ApprovalForbiddenException('The level 2 decision must be taken by a different person from the level 1 approver.');
            }
            if ($action === ApprovalTransitions::APPROVE) {
                $lineErrors = $this->glCodingErrors($invoiceId);
                if ($lineErrors !== []) { throw new ApprovalValidationException('Fix the GL coding before approving.', $lineErrors); }
            }

            $target = ApprovalTransitions::target($transition, $state['required_levels']);
            $this->db->execute(
                'UPDATE INVOICES SET STATUS = :status, UPDATED_AT = SYSTIMESTAMP WHERE INVOICE_ID = :id',
                ['status' => $target['status'], 'id' => $invoiceId]
            );
            $logId = (int) $this->db->selectOne('SELECT APPROVAL_LOGS_SEQ.NEXTVAL AS ID FROM DUAL')['ID'];
            $this->db->execute(
                'INSERT INTO APPROVAL_LOGS (APPROVAL_LOG_ID, INVOICE_ID, APPROVAL_LEVEL, ACTION_TYPE, ACTED_BY, COMMENTS) VALUES (:log_id, :invoice_id, :log_level, :action_type, :acted_by, :comments)',
                ['log_id' => $logId, 'invoice_id' => $invoiceId, 'log_level' => $transition['log_level'],
                    'action_type' => $transition['log_action'], 'acted_by' => $username, 'comments' => $reason]
            );
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollback();
            throw $error;
        }

        return ['invoiceId' => $invoiceId, 'status' => $target['status'], 'approvalLevel' => $target['level'],
            'approvalLogId' => $logId, 'transition' => $transition['id']];
    }

    private function buildState(array $invoice): array
    {
        $cycle = $this->db->select(
            "SELECT APPROVAL_LOG_ID, APPROVAL_LEVEL, ACTION_TYPE, ACTED_BY FROM APPROVAL_LOGS
             WHERE INVOICE_ID = :id
               AND APPROVAL_LOG_ID >= (SELECT COALESCE(MAX(APPROVAL_LOG_ID), 0) FROM APPROVAL_LOGS WHERE INVOICE_ID = :id AND ACTION_TYPE = 'SUBMITTED')
             ORDER BY APPROVAL_LOG_ID",
            ['id' => (int) $invoice['INVOICE_ID']]
        );
        return $this->stateFromLogs($invoice, $cycle);
    }

    /** $cycle holds the invoice's log rows from its latest SUBMITTED row onwards, oldest first. */
    private function stateFromLogs(array $invoice, array $cycle): array
    {
        $submittedBy = null;
        $level1ApprovedBy = null;
        $approvals = 0;
        foreach ($cycle as $row) {
            if ($row['ACTION_TYPE'] === 'SUBMITTED') { $submittedBy = $row['ACTED_BY']; }
            if ($row['ACTION_TYPE'] === 'APPROVED') {
                $approvals++;
                if ((int) $row['APPROVAL_LEVEL'] === 1) { $level1ApprovedBy = $row['ACTED_BY']; }
            }
        }

        return [
            'invoice_id' => (int) $invoice['INVOICE_ID'],
            'status' => $invoice['STATUS'],
            'approval_level' => $invoice['STATUS'] === 'PENDING_APPROVAL' ? $approvals : 0,
            'required_levels' => ApprovalTransitions::requiredLevels((float) $invoice['TOTAL_AMOUNT'], $this->threshold),
            'submitted_by' => $submittedBy,
            'level1_approved_by' => $level1ApprovedBy,
        ];
    }

    private function glCodingErrors(int $invoiceId): array
    {
        $lines = $this->db->select(
            'SELECT i.LINE_NUMBER, i.GL_ACCOUNT_ID, g.IS_ACTIVE FROM INVOICE_ITEMS i
             LEFT JOIN GL_ACCOUNTS g ON g.GL_ACCOUNT_ID = i.GL_ACCOUNT_ID
             WHERE i.INVOICE_ID = :id ORDER BY i.LINE_NUMBER',
            ['id' => $invoiceId]
        );
        if ($lines === []) { return ['The invoice has no lines.']; }

        $errors = [];
        foreach ($lines as $line) {
            if ($line['GL_ACCOUNT_ID'] === null) {
                $errors[] = 'Line ' . $line['LINE_NUMBER'] . ': no GL account selected.';
            } elseif ($line['IS_ACTIVE'] !== 'Y') {
                $errors[] = 'Line ' . $line['LINE_NUMBER'] . ': the GL account is inactive.';
            }
        }
        return $errors;
    }
}
