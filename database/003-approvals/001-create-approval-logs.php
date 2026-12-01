<?php
/**
 * Purpose: Migration to create approval logs for IntelliFlow Hub.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
CREATE TABLE APPROVAL_LOGS (
    APPROVAL_LOG_ID        NUMBER(12)      NOT NULL,
    INVOICE_ID             NUMBER(12)      NOT NULL,
    APPROVAL_LEVEL         NUMBER(3)       DEFAULT 1 NOT NULL,
    ACTION_TYPE            VARCHAR2(30 CHAR) NOT NULL,
    ACTED_BY               VARCHAR2(100 CHAR) NOT NULL,
    ACTED_AT               TIMESTAMP(6)    DEFAULT SYSTIMESTAMP NOT NULL,
    COMMENTS               VARCHAR2(1000 CHAR),
    CREATED_AT             TIMESTAMP(6)    DEFAULT SYSTIMESTAMP NOT NULL,
    CONSTRAINT PK_APPROVAL_LOGS PRIMARY KEY (APPROVAL_LOG_ID),
    CONSTRAINT FK_APPROVAL_LOGS_INVOICE FOREIGN KEY (INVOICE_ID) REFERENCES INVOICES (INVOICE_ID),
    CONSTRAINT CK_APPROVAL_LOGS_LEVEL CHECK (APPROVAL_LEVEL > 0),
    CONSTRAINT CK_APPROVAL_LOGS_ACTION CHECK (ACTION_TYPE IN (
        'SUBMITTED', 'APPROVED', 'REJECTED', 'RETURNED', 'ESCALATED'
    ))
)
SQL);
    },
];
