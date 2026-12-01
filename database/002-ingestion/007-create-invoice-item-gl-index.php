<?php
/**
 * Purpose: Migration to create invoice item gl index for IntelliFlow Hub.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
CREATE INDEX IX_INVOICE_ITEMS_GL_ACCOUNT ON INVOICE_ITEMS (GL_ACCOUNT_ID)
SQL);
    },
];
