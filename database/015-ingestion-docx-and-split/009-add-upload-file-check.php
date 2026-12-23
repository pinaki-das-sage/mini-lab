<?php
/**
 * Purpose: Every upload has its own stored file, except a bill split from a PDF (which uses the original's).
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE INVOICE_UPLOADS ADD CONSTRAINT CK_INVOICE_UPLOADS_FILE
    CHECK (STORED_FILENAME IS NOT NULL OR PARENT_UPLOAD_ID IS NOT NULL)
SQL);
    },
];
