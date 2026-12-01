<?php
/**
 * Purpose: Creates application users with a role and a password hash.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
return ['type' => 'schema', 'up' => static function ($db): void {
    $db->execute(<<<'SQL'
CREATE TABLE APP_USERS (
    USER_ID NUMBER(12) NOT NULL,
    USERNAME VARCHAR2(100 CHAR) NOT NULL,
    DISPLAY_NAME VARCHAR2(200 CHAR) NOT NULL,
    PASSWORD_HASH VARCHAR2(255 CHAR) NOT NULL,
    USER_ROLE VARCHAR2(20 CHAR) NOT NULL,
    IS_ACTIVE CHAR(1 CHAR) DEFAULT 'Y' NOT NULL,
    CREATED_AT TIMESTAMP(6) DEFAULT SYSTIMESTAMP NOT NULL,
    UPDATED_AT TIMESTAMP(6) DEFAULT SYSTIMESTAMP NOT NULL,
    CONSTRAINT PK_APP_USERS PRIMARY KEY (USER_ID),
    CONSTRAINT UQ_APP_USERS_USERNAME UNIQUE (USERNAME),
    CONSTRAINT CK_APP_USERS_ROLE CHECK (USER_ROLE IN ('admin', 'non-admin')),
    CONSTRAINT CK_APP_USERS_ACTIVE CHECK (IS_ACTIVE IN ('Y', 'N'))
)
SQL);
}];
