<?php
/**
 * Purpose: Creates the sequence for application user identifiers.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
return ['type' => 'schema', 'up' => static function ($db): void {
    $db->execute('CREATE SEQUENCE APP_USERS_SEQ START WITH 1 INCREMENT BY 1 NOCACHE NOCYCLE');
}];
