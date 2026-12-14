<?php
/**
 * Purpose: Appends approval events to APPROVAL_LOGS using the session user's identity; the caller owns the transaction.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/common/db/class.db.php';

final class ApprovalLogRepository
{
    private const ACTIONS = ['SUBMITTED', 'APPROVED', 'REJECTED'];
    private const LEVELS = [1, 2];

    /** @param OracleDatabase|object $db Any adapter with the OracleDatabase method set (tests use SQLite). */
    public function __construct(private $db)
    {
    }

    /**
     * @param array{id:int, username:string} $user Session user; never request input.
     */
    public function append(array $user, int $invoiceId, string $action, int $level, ?string $comments): void
    {
        if ($invoiceId <= 0 || !in_array($action, self::ACTIONS, true) || !in_array($level, self::LEVELS, true)) {
            throw new InvalidArgumentException('Invalid approval log event.');
        }
        $comments = $comments === null ? null : trim($comments);
        if ($comments === '') {
            $comments = null;
        }
        if ($action === 'REJECTED' && $comments === null) {
            throw new InvalidArgumentException('A rejection requires a reason.');
        }

        $this->db->execute(
            'INSERT INTO APPROVAL_LOGS (APPROVAL_LOG_ID, INVOICE_ID, APPROVAL_LEVEL, ACTION_TYPE, MODIFIED_BY, MODIFIED_BY_USER_ID, MODIFIED_AT, COMMENTS) '
            . 'VALUES (APPROVAL_LOGS_SEQ.NEXTVAL, :invoice_id, :log_level, :action_type, :username, :user_id, SYSTIMESTAMP, :comments)',
            [
                'invoice_id' => $invoiceId,
                'log_level' => $level,
                'action_type' => $action,
                'username' => $user['username'],
                'user_id' => $user['id'],
                'comments' => $comments,
            ]
        );
    }
}

