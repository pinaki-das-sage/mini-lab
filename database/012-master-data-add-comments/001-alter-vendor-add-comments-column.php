<?php
/**
 * Purpose: Adds a nullable column for the latest vendor processing result.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute('ALTER TABLE VENDORS ADD (COMMENTS VARCHAR2(2000 CHAR))');
    },
];
