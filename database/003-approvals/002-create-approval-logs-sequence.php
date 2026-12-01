<?php
/**
 * Purpose: Migration to create approval logs sequence for IntelliFlow Hub.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
CREATE SEQUENCE APPROVAL_LOGS_SEQ
    START WITH 5000 INCREMENT BY 1 NOCACHE NOCYCLE
SQL);
    },
];
