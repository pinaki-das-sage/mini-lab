<?php
/**
 * Purpose: Validates that every invoice line has an existing, active GL account before approval.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/common/db/class.db.php';

final class GlCodingValidator
{
    /** @param OracleDatabase|object $db Any adapter with the OracleDatabase method set (tests use SQLite). */
    public function __construct(private $db)
    {
    }

    /**
     * @return list<array{line_number:int, error:string}> Empty when the invoice is valid.
     */
    public function validate(int $invoiceId): array
    {
        if ($invoiceId <= 0) {
            throw new InvalidArgumentException('Invoice ID must be positive.');
        }

        $rows = $this->db->select(
            'SELECT ii.LINE_NUMBER AS LINE_NUMBER, ii.GL_ACCOUNT_ID AS GL_ACCOUNT_ID, ga.GL_ACCOUNT_ID AS MATCHED_GL_ACCOUNT_ID, ga.IS_ACTIVE AS IS_ACTIVE '
            . 'FROM INVOICE_ITEMS ii LEFT JOIN GL_ACCOUNTS ga ON ga.GL_ACCOUNT_ID = ii.GL_ACCOUNT_ID '
            . 'WHERE ii.INVOICE_ID = :invoice_id ORDER BY ii.LINE_NUMBER',
            ['invoice_id' => $invoiceId]
        );

        if ($rows === []) {
            return [['line_number' => 0, 'error' => 'Invoice has no lines']];
        }

        $errors = [];
        foreach ($rows as $row) {
            $lineNumber = (int) $row['LINE_NUMBER'];
            if ($row['GL_ACCOUNT_ID'] === null) {
                $errors[] = ['line_number' => $lineNumber, 'error' => 'Missing GL account'];
            } elseif ($row['MATCHED_GL_ACCOUNT_ID'] === null) {
                $errors[] = ['line_number' => $lineNumber, 'error' => 'Unknown GL account'];
            } elseif ($row['IS_ACTIVE'] !== 'Y') {
                $errors[] = ['line_number' => $lineNumber, 'error' => 'Inactive GL account'];
            }
        }

        return $errors;
    }
}

