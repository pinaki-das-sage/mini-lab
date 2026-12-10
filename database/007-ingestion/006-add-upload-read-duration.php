<?php
/**
 * Purpose: Records how long the browser took to read an upload's text (pdf.js now, OCR later).
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute('ALTER TABLE INVOICE_UPLOADS ADD (READ_DURATION_MS NUMBER(10) CONSTRAINT CK_INVOICE_UPLOADS_READ_MS CHECK (READ_DURATION_MS IS NULL OR READ_DURATION_MS BETWEEN 0 AND 600000))');
    },
];
