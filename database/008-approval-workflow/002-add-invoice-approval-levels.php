<?php
/**
 * Purpose: Adds approval-level tracking columns and checks to invoices.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE INVOICES ADD (REQUIRED_APPROVAL_LEVELS NUMBER(3), CURRENT_APPROVAL_LEVEL NUMBER(3) DEFAULT 0 NOT NULL,
  CONSTRAINT CK_INVOICES_REQUIRED_LEVELS CHECK (REQUIRED_APPROVAL_LEVELS IN (1, 2)),
  CONSTRAINT CK_INVOICES_CURRENT_LEVEL CHECK (CURRENT_APPROVAL_LEVEL BETWEEN 0 AND 2),
  CONSTRAINT CK_INVOICES_APPROVAL_PROGRESS CHECK (REQUIRED_APPROVAL_LEVELS IS NULL OR CURRENT_APPROVAL_LEVEL <= REQUIRED_APPROVAL_LEVELS))
SQL);
    },
];
