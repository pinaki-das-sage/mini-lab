<?php
/**
 * Purpose: Indexes approval logs by acting user to support the foreign key.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
CREATE INDEX IX_APPROVAL_LOGS_USER ON APPROVAL_LOGS (MODIFIED_BY_USER_ID)
SQL);
    },
];
