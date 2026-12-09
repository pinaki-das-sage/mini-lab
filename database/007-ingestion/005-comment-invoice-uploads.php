<?php
/**
 * Purpose: Documents the invoice upload staging table.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute("COMMENT ON TABLE INVOICE_UPLOADS IS 'Team 2 uploaded documents, extracted text and draft extraction JSON before confirmation into INVOICES.'");
    },
];
