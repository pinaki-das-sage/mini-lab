<?php
/**
 * Purpose: Indexes invoice uploads by hash (duplicate detection).
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute('CREATE INDEX IX_INVOICE_UPLOADS_SHA256 ON INVOICE_UPLOADS (FILE_SHA256)');
    },
];
