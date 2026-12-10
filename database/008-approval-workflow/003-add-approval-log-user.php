<?php
/**
 * Purpose: Adds the nullable acting-user foreign key to approval logs.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE APPROVAL_LOGS ADD (MODIFIED_BY_USER_ID NUMBER(12), CONSTRAINT FK_APPROVAL_LOGS_USER FOREIGN KEY (MODIFIED_BY_USER_ID) REFERENCES APP_USERS (USER_ID))
SQL);
    },
];
