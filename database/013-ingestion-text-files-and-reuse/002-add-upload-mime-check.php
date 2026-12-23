<?php
/**
 * Purpose: Allows plain-text invoices (text/plain) besides PDF, PNG and JPEG.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE INVOICE_UPLOADS ADD CONSTRAINT CK_INVOICE_UPLOADS_MIME
    CHECK (MIME_TYPE IN ('application/pdf', 'image/png', 'image/jpeg', 'text/plain'))
SQL);
    },
];
