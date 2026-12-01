<?php
/**
 * Purpose: Migration to comment invoice items for IntelliFlow Hub.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
COMMENT ON TABLE INVOICE_ITEMS IS 'Invoice detail lines with Team 3 GL coding fields.'
SQL);
    },
];
