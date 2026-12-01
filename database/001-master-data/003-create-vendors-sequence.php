<?php
/**
 * Purpose: Migration to create vendors sequence for IntelliFlow Hub.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
CREATE SEQUENCE VENDORS_SEQ
    START WITH 1000 INCREMENT BY 1 NOCACHE NOCYCLE
SQL);
    },
];
