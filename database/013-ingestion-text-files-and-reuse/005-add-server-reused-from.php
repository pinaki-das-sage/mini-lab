<?php
/**
 * Purpose: Records which earlier upload of the same file a server reading was copied from (no new OCR run).
 *
 * No foreign key: test uploads can be deleted, and the copied reading stays valid without its source row.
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
    SERVER_REUSED_FROM NUMBER(12)
)
SQL);
    },
];
