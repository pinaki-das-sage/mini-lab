<?php
/**
 * Purpose: Indexes invoice uploads by uploader and date (recent-uploads list).
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute('CREATE INDEX IX_INVOICE_UPLOADS_USER_DATE ON INVOICE_UPLOADS (UPLOADED_BY, CREATED_AT)');
    },
];
