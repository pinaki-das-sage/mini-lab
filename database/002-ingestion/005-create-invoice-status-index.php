<?php
/**
 * Purpose: Migration to create invoice status index for IntelliFlow Hub.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
CREATE INDEX IX_INVOICES_STATUS_DATE ON INVOICES (STATUS, INVOICE_DATE)
SQL);
    },
];
