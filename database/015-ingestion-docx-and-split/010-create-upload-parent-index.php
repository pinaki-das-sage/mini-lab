<?php
/**
 * Purpose: Finds the bills split from a PDF quickly.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
CREATE INDEX IX_INVOICE_UPLOADS_PARENT ON INVOICE_UPLOADS (PARENT_UPLOAD_ID)
SQL);
    },
];
