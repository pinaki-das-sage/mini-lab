<?php
/**
 * Purpose: Indexes invoice status and approval level for the approver queues.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
CREATE INDEX IX_INVOICES_APPROVAL_QUEUE ON INVOICES (STATUS, CURRENT_APPROVAL_LEVEL, REQUIRED_APPROVAL_LEVELS)
SQL);
    },
];
