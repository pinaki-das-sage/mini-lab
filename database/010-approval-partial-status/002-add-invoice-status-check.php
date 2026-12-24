<?php
/**
 * Purpose: Migration to recreate the INVOICES status check with the PARTIALLY_APPROVED status.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE INVOICES ADD CONSTRAINT CK_INVOICES_STATUS CHECK (STATUS IN (
    'DRAFT', 'EXTRACTED', 'PENDING_REVIEW', 'PENDING_APPROVAL', 'PARTIALLY_APPROVED',
    'APPROVED', 'REJECTED', 'EXPORTED', 'EXPORT_FAILED'))
SQL);
    },
];
