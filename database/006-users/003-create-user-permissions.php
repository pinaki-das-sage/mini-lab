<?php
/**
 * Purpose: Stores per-object CRUD permissions for non-admin users.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
return ['type' => 'schema', 'up' => static function ($db): void {
    $db->execute(<<<'SQL'
CREATE TABLE APP_USER_PERMISSIONS (
    USER_ID NUMBER(12) NOT NULL,
    OBJECT_KEY VARCHAR2(100 CHAR) NOT NULL,
    CAN_CREATE CHAR(1 CHAR) DEFAULT 'N' NOT NULL,
    CAN_READ CHAR(1 CHAR) DEFAULT 'N' NOT NULL,
    CAN_UPDATE CHAR(1 CHAR) DEFAULT 'N' NOT NULL,
    CAN_DELETE CHAR(1 CHAR) DEFAULT 'N' NOT NULL,
    CONSTRAINT PK_APP_USER_PERMISSIONS PRIMARY KEY (USER_ID, OBJECT_KEY),
    CONSTRAINT FK_APP_PERMISSIONS_USER FOREIGN KEY (USER_ID) REFERENCES APP_USERS (USER_ID) ON DELETE CASCADE,
    CONSTRAINT CK_APP_PERM_CREATE CHECK (CAN_CREATE IN ('Y', 'N')),
    CONSTRAINT CK_APP_PERM_READ CHECK (CAN_READ IN ('Y', 'N')),
    CONSTRAINT CK_APP_PERM_UPDATE CHECK (CAN_UPDATE IN ('Y', 'N')),
    CONSTRAINT CK_APP_PERM_DELETE CHECK (CAN_DELETE IN ('Y', 'N'))
)
SQL);
}];
