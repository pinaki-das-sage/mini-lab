<?php
/**
 * Purpose: Migration to comment gl accounts for IntelliFlow Hub.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
COMMENT ON TABLE GL_ACCOUNTS IS 'Team 1 chart-of-accounts master data used for invoice coding.'
SQL);
    },
];
