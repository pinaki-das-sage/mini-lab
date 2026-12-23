<?php
/**
 * Purpose: Adds the invoice-specific vendor location captured from the source invoice.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE INVOICES ADD (
    VENDOR_LOCATION VARCHAR2(1000 CHAR)
)
SQL);
    },
];
