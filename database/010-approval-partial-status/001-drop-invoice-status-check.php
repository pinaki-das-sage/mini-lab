<?php
/**
 * Purpose: Migration to drop the INVOICES status check so it can be recreated with PARTIALLY_APPROVED.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE INVOICES DROP CONSTRAINT CK_INVOICES_STATUS
SQL);
    },
];
