<?php
/**
 * Purpose: Migration to create gl accounts for IntelliFlow Hub.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
CREATE TABLE GL_ACCOUNTS (
    GL_ACCOUNT_ID          NUMBER(12)      NOT NULL,
    ACCOUNT_NUMBER         VARCHAR2(30 CHAR)  NOT NULL,
    ACCOUNT_NAME           VARCHAR2(200 CHAR) NOT NULL,
    ACCOUNT_TYPE           VARCHAR2(30 CHAR)  NOT NULL,
    INTACCT_GL_ACCOUNT_ID  VARCHAR2(50 CHAR),
    IS_ACTIVE              CHAR(1 CHAR)       DEFAULT 'Y' NOT NULL,
    CREATED_AT             TIMESTAMP(6)       DEFAULT SYSTIMESTAMP NOT NULL,
    UPDATED_AT             TIMESTAMP(6)       DEFAULT SYSTIMESTAMP NOT NULL,
    CONSTRAINT PK_GL_ACCOUNTS PRIMARY KEY (GL_ACCOUNT_ID),
    CONSTRAINT UQ_GL_ACCOUNTS_NUMBER UNIQUE (ACCOUNT_NUMBER),
    CONSTRAINT UQ_GL_ACCOUNTS_INTACCT_ID UNIQUE (INTACCT_GL_ACCOUNT_ID),
    CONSTRAINT CK_GL_ACCOUNTS_TYPE CHECK (ACCOUNT_TYPE IN ('ASSET', 'LIABILITY', 'EQUITY', 'REVENUE', 'EXPENSE')),
    CONSTRAINT CK_GL_ACCOUNTS_ACTIVE CHECK (IS_ACTIVE IN ('Y', 'N'))
)
SQL);
    },
];
