<?php
/**
 * Purpose: Drops the upload file-type check so it can be re-created with plain-text files (next migration).
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE INVOICE_UPLOADS DROP CONSTRAINT CK_INVOICE_UPLOADS_MIME
SQL);
    },
];
