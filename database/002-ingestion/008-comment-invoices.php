<?php
/**
 * Purpose: Migration to comment invoices for IntelliFlow Hub.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
COMMENT ON TABLE INVOICES IS 'Invoice header and controlled processing state for the local IntelliFlow Hub workflow.'
SQL);
    },
];
