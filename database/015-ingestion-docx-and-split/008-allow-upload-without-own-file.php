<?php
/**
 * Purpose: Lets a bill split from a PDF have no file of its own: it shows the original's pages.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE INVOICE_UPLOADS MODIFY (STORED_FILENAME NULL)
SQL);
    },
];
