<?php
/**
 * Purpose: Stores the reviewer's saved draft (corrected values, lines, GL coding) on the upload until it is confirmed
 * into INVOICES and INVOICE_ITEMS.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE INVOICE_UPLOADS ADD (
    REVIEW_JSON      CLOB,
    REVIEW_SAVED_AT  TIMESTAMP(6),
    REVIEW_SAVED_BY  NUMBER(12),
    CONSTRAINT CK_INVOICE_UPLOADS_REVIEW_JSON CHECK (REVIEW_JSON IS JSON)
)
SQL);
    },
];
