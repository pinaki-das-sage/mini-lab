<?php
/**
 * Purpose: Requires a non-blank reason on every REJECTED approval log.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE APPROVAL_LOGS ADD CONSTRAINT CK_APPROVAL_LOGS_REJECT_REASON CHECK (ACTION_TYPE <> 'REJECTED' OR TRIM(COMMENTS) IS NOT NULL)
SQL);
    },
];
