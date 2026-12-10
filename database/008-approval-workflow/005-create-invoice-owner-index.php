<?php
/**
 * Purpose: Indexes invoice ownership and status for the my-invoices view.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
CREATE INDEX IX_INVOICES_CREATED_BY_STATUS ON INVOICES (CREATED_BY, STATUS)
SQL);
    },
];
