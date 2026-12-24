<?php
/**
 * Purpose: Renames the applied APPROVAL_LOGS actor and timestamp columns to MODIFIED_*.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE APPROVAL_LOGS RENAME COLUMN ACTED_BY TO MODIFIED_BY
SQL);
        $db->execute(<<<'SQL'
ALTER TABLE APPROVAL_LOGS RENAME COLUMN ACTED_AT TO MODIFIED_AT
SQL);
    },
];
