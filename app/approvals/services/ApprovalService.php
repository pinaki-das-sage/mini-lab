<?php
/**
 * Purpose: Exception-based adapter over ApprovalDecisionService for the approvals JSON API, plus the API approval queue.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once __DIR__ . '/ApprovalDecisionService.php';
require_once __DIR__ . '/ApprovalSubmitService.php';
require_once __DIR__ . '/ApprovalInvoiceReader.php';
require_once __DIR__ . '/GlCodingService.php';
require_once dirname(__DIR__) . '/ApprovalAccess.php';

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
 * Decisions run in ApprovalDecisionService, so the screens and the API share one transaction and one set of rules.
 * This class turns its refusal codes into exceptions that the API maps to HTTP statuses.
 */
final class ApprovalService
{
    private $db;
    private ApprovalDecisionService $decisions;

    /** @param OracleDatabase|object $db Any adapter with the OracleDatabase method set (tests use SQLite). */
    public function __construct($db)
    {
        $this->db = $db;
        $this->decisions = new ApprovalDecisionService($db);
    }

    /**
     * $expectedLevel is the level the user's screen showed (0 on the level 1 screen, 1 on the level 2 screen).
     * A mismatch means the invoice moved on, so the decision is refused instead of applied to a different state.
     */
    public function approve(int $invoiceId, array $user, int $expectedLevel): array
    {
        return $this->decide($invoiceId, $user, $expectedLevel, null);
    }

    public function reject(int $invoiceId, array $user, int $expectedLevel, string $reason): array
    {
        return $this->decide($invoiceId, $user, $expectedLevel, $reason);
    }

    /**
     * Invoices waiting for a decision at the given level (1 or 2), oldest first; legacy invoices are excluded.
     * Invoices the user may not decide on (their own invoice) are listed with a blocked reason.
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
                 WHERE {$waiting} AND l.ACTION_TYPE = 'APPROVED' AND l.APPROVAL_LEVEL = 1 AND " . ApprovalDecisionService::CURRENT_CYCLE . '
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
            $blockedReason = (int) $invoice['CREATED_BY'] === $userId ? 'You submitted this invoice.' : null;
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

    /** The level (1 or 2) the invoice is waiting for, or null when it is not waiting for a decision. */
    public function waitingLevel(int $invoiceId): ?int
    {
        $invoice = $this->db->selectOne(
            "SELECT STATUS, CURRENT_APPROVAL_LEVEL, REQUIRED_APPROVAL_LEVELS FROM INVOICES WHERE INVOICE_ID = :id",
            ['id' => $invoiceId]
        );
        if ($invoice === null || $invoice === false) { throw new ApprovalNotFoundException('The invoice does not exist.'); }
        if ($invoice['STATUS'] === 'PENDING_APPROVAL' && (int) $invoice['CURRENT_APPROVAL_LEVEL'] === 0) { return 1; }
        if ($invoice['STATUS'] === 'PARTIALLY_APPROVED' && (int) $invoice['CURRENT_APPROVAL_LEVEL'] === 1 && (int) $invoice['REQUIRED_APPROVAL_LEVELS'] === 2) { return 2; }
        return null;
    }

    /** The invoices the user created, newest first. */
    public function invoices(array $user): array
    {
        $this->requireRead($user);
        return self::camelKeys((new ApprovalInvoiceReader($this->db))->listForOwner((int) $user['id']));
    }

    /**
     * Header, lines, status and submission history. Visible to the creator, to users with a level flag, and to admins.
     * @throws ApprovalNotFoundException When the invoice does not exist.
     * @throws ApprovalForbiddenException When the user may not view the invoice.
     */
    public function invoiceDetail(array $user, int $invoiceId): array
    {
        $this->requireRead($user);
        $detail = (new ApprovalInvoiceReader($this->db))->detail($invoiceId);
        if ($detail === []) { throw new ApprovalNotFoundException('The invoice does not exist.'); }
        if (!ApprovalAccess::canViewInvoice($user, $detail['invoice']['created_by'])) {
            throw new ApprovalForbiddenException('You are not allowed to view this invoice.');
        }
        return self::camelKeys($detail);
    }

    /** Submits an EXTRACTED invoice or resubmits a REJECTED one; the status picks the action. */
    public function submitInvoice(array $user, int $invoiceId): array
    {
        $this->requireRead($user);
        $status = $this->db->selectOne('SELECT STATUS FROM INVOICES WHERE INVOICE_ID = :id', ['id' => $invoiceId]);
        if ($status === null) { throw new ApprovalNotFoundException('The invoice does not exist.'); }
        $service = new ApprovalSubmitService($this->db);
        $result = match ($status['STATUS']) {
            'EXTRACTED' => $service->submit($user, $invoiceId),
            'REJECTED' => $service->resubmit($user, $invoiceId),
            default => ['ok' => false, 'code' => 'stale', 'message' => 'Stale action: this invoice is ' . $status['STATUS'] . ' and cannot be submitted.'],
        };
        if ($result['ok']) {
            return ['invoiceId' => $invoiceId, 'status' => 'PENDING_APPROVAL', 'requiredLevels' => $result['required_levels'], 'message' => $result['message']];
        }
        throw $this->refusal($result);
    }

    /**
     * $selection maps line item ID to GL account ID ('' clears the line). Returns the saved state and validation warnings.
     * @throws ApprovalValidationException When a line or account is invalid.
     */
    public function saveGlCoding(array $user, int $invoiceId, array $selection): array
    {
        $this->requireRead($user);
        $result = (new GlCodingService($this->db))->save($user, $invoiceId, $selection);
        if (!$result['ok']) { throw $this->refusal($result); }
        return ['invoiceId' => $invoiceId, 'message' => $result['message'], 'warnings' => $result['warnings']];
    }

    private function requireRead(array $user): void
    {
        if (!intelliFlowCan($user, 'approvals', 'read')) {
            throw new ApprovalForbiddenException('You do not have permission to use approvals.');
        }
    }

    /** The reader uses snake_case columns; the JSON API uses camelCase keys. */
    private static function camelKeys(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $name = is_string($key) ? lcfirst(str_replace('_', '', ucwords($key, '_'))) : $key;
            $out[$name] = is_array($item) ? self::camelKeys($item) : $item;
        }
        return $out;
    }

    /** Maps a refusal from a service that returns [ok, code, message] to the exception type the API maps to HTTP. */
    private function refusal(array $result): ApprovalException
    {
        $message = $result['message'];
        return match ($result['code']) {
            'not_found' => new ApprovalNotFoundException($message),
            'stale', 'legacy' => new ApprovalStaleException($message),
            'forbidden', 'not_owner' => new ApprovalForbiddenException($message),
            'invalid' => new ApprovalValidationException($message, $result['warnings'] ?? []),
            default => new RuntimeException('Approval action failed: ' . $message),
        };
    }

    /** A null reason approves; a string reason rejects. */
    private function decide(int $invoiceId, array $user, int $expectedLevel, ?string $reason): array
    {
        if (!intelliFlowCan($user, 'approvals', 'read')) {
            throw new ApprovalForbiddenException('You are not allowed to take this decision at this approval level.');
        }
        $level = $expectedLevel + 1;
        $result = $reason === null
            ? $this->decisions->approve($user, $invoiceId, $level)
            : $this->decisions->reject($user, $invoiceId, $level, $reason);
        if ($result['ok']) {
            return ['invoiceId' => $invoiceId, 'status' => $result['status'], 'approvalLevel' => $result['approval_level'],
                'approvalLogId' => $result['log_id'], 'transition' => $result['transition']];
        }
        throw match ($result['code']) {
            'not_found' => new ApprovalNotFoundException($result['message']),
            'stale', 'legacy' => new ApprovalStaleException($result['message']),
            'forbidden', 'own_invoice' => new ApprovalForbiddenException($result['message']),
            'gl_errors', 'reason_required', 'reason_too_long', 'invalid' => new ApprovalValidationException($result['message'], $result['warnings']),
            default => new RuntimeException('Approval decision failed: ' . $result['message']),
        };
    }
}
