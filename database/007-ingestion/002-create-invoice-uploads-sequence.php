<?php
/**
 * Purpose: Creates the sequence for invoice upload identifiers.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute('CREATE SEQUENCE INVOICE_UPLOADS_SEQ START WITH 6000 INCREMENT BY 1 NOCACHE NOCYCLE');
    },
];
