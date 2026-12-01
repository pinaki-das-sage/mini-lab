<?php
/**
 * Purpose: Migration to comment approval logs for IntelliFlow Hub.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
COMMENT ON TABLE APPROVAL_LOGS IS 'Append-only workflow audit events for invoice approval decisions.'
SQL);
    },
];
