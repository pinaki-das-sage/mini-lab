<?php
/**
 * Purpose: Submits (T1) and resubmits (T6) invoices for approval, setting the required levels from the invoice total.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/common/auth/permissions.php';
require_once dirname(__DIR__) . '/ApprovalLogRepository.php';

/** Raised when the approval threshold setting is missing or invalid; an operator must fix the configuration. */
final class ApprovalConfigurationException extends RuntimeException
{
}

final class ApprovalSubmitService
{
    private ApprovalLogRepository $log;

    /**
     * @param OracleDatabase|object $db Any adapter with the OracleDatabase method set.
     * @param string|null $threshold Overrides app/common/config/approvals.php (tests only).
     */
    public function __construct(private $db, private ?string $threshold = null)
    {
        $this->log = new ApprovalLogRepository($db);
    }

    /** T1: EXTRACTED to PENDING_APPROVAL. */
    public function submit(array $user, int $invoiceId): array
    {
        return $this->run($user, $invoiceId, 'EXTRACTED', 'submitted');
    }

    /** T6: REJECTED to PENDING_APPROVAL; required levels are recomputed. */
    public function resubmit(array $user, int $invoiceId): array
    {
        return $this->run($user, $invoiceId, 'REJECTED', 'resubmitted');
    }

    /**
     * @throws ApprovalConfigurationException When the setting is missing or not a non-negative amount.
     */
    public function threshold(): string
    {
        $raw = trim($this->threshold ?? $this->configuredThreshold());
        if ($raw === '') {
            throw new ApprovalConfigurationException('approval_threshold is not set in app/common/config/approvals.php.');
        }
        if (!preg_match('/^\d{1,16}(\.\d{1,2})?$/D', $raw)) {
            throw new ApprovalConfigurationException('approval_threshold in app/common/config/approvals.php must be a non-negative number such as 500 or 500.00.');
        }
        return $raw;
    }

    private function configuredThreshold(): string
    {
        $file = dirname(__DIR__, 2) . '/common/config/approvals.php';
        $settings = is_file($file) ? require $file : [];
        $value = is_array($settings) ? ($settings['approval_threshold'] ?? '') : '';
        return is_int($value) || is_float($value) || is_string($value) ? (string) $value : '';
    }

    private function run(array $user, int $invoiceId, string $expectedStatus, string $code): array
    {
        $verb = $code === 'submitted' ? 'submit' : 'resubmit';
        if (!intelliFlowCan($user, 'invoices', 'update')) {
            return $this->refuse('forbidden', 'You do not have permission to ' . $verb . ' invoices.');
        }
        if ($invoiceId <= 0) {
            return $this->refuse('not_found', 'Invoice not found.');
        }
        $threshold = $this->threshold();

        $this->db->beginTransaction();
        try {
            $invoice = $this->db->selectOne(
                'SELECT INVOICE_ID, STATUS, CREATED_BY, CURRENT_APPROVAL_LEVEL FROM INVOICES WHERE INVOICE_ID = :id FOR UPDATE',
                ['id' => $invoiceId]
            );
            if ($invoice === null) {
                $this->db->rollback();
                return $this->refuse('not_found', 'Invoice not found.');
            }
            if ($invoice['CREATED_BY'] === null) {
                $this->db->rollback();
                return $this->refuse('legacy', 'Legacy invoices are read-only and cannot be ' . $code . '.');
            }
            if ((int) $invoice['CREATED_BY'] !== (int) $user['id']) {
                $this->db->rollback();
                return $this->refuse('not_owner', 'Only the creator of this invoice can ' . $verb . ' it.');
            }
            if ($invoice['STATUS'] !== $expectedStatus || (int) $invoice['CURRENT_APPROVAL_LEVEL'] !== 0) {
                $this->db->rollback();
                return $this->refuse('stale', 'Stale action: this invoice is now ' . $invoice['STATUS'] . '. Refresh the page and check its status.');
            }

            $changed = $this->db->execute(
                'UPDATE INVOICES SET STATUS = \'PENDING_APPROVAL\', CURRENT_APPROVAL_LEVEL = 0, '
                . 'REQUIRED_APPROVAL_LEVELS = CASE WHEN TOTAL_AMOUNT <= :threshold THEN 1 ELSE 2 END, UPDATED_AT = SYSTIMESTAMP '
                . 'WHERE INVOICE_ID = :id AND STATUS = :expected AND CREATED_BY = :owner',
                ['threshold' => $threshold, 'id' => $invoiceId, 'expected' => $expectedStatus, 'owner' => (int) $user['id']]
            );
            if ($changed !== 1) {
                $this->db->rollback();
                return $this->refuse('stale', 'Stale action: this invoice changed. Refresh the page and check its status.');
            }
            $this->log->append($user, $invoiceId, 'SUBMITTED', 1, null);
            $levels = $this->db->selectOne('SELECT REQUIRED_APPROVAL_LEVELS FROM INVOICES WHERE INVOICE_ID = :id', ['id' => $invoiceId]);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->rollbackQuietly();
            error_log('Approval ' . $verb . ' failed for invoice ' . $invoiceId . ' user ' . ($user['id'] ?? '?') . ': ' . $error->getMessage());
            return $this->refuse('error', 'The invoice could not be ' . $code . ' and nothing was changed. Please try again.');
        }

        $required = (int) $levels['REQUIRED_APPROVAL_LEVELS'];
        return [
            'ok' => true,
            'code' => $code,
            'message' => 'Invoice ' . $code . '. It needs ' . ($required === 1 ? 'one approval level.' : 'two approval levels.'),
            'required_levels' => $required,
        ];
    }

    private function refuse(string $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message, 'required_levels' => null];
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
