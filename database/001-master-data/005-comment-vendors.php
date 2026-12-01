<?php
/**
 * Purpose: Migration to comment vendors for IntelliFlow Hub.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
COMMENT ON TABLE VENDORS IS 'Team 1 vendor master data, including the value used to map to Sage Intacct vendors.'
SQL);
    },
];
