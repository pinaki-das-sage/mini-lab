<?php
/**
 * Purpose: Adds SPLIT: a PDF holding several bills that was divided into one upload per bill (its parts).
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE INVOICE_UPLOADS ADD CONSTRAINT CK_INVOICE_UPLOADS_STATUS
    CHECK (STATUS IN ('UPLOADED', 'EXTRACTED', 'CONFIRMED', 'DISCARDED', 'SPLIT'))
SQL);
    },
];
