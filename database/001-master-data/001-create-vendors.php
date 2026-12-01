<?php
/**
 * Purpose: Migration to create vendors for IntelliFlow Hub.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
CREATE TABLE VENDORS (
    VENDOR_ID              NUMBER(12)      NOT NULL,
    VENDOR_CODE            VARCHAR2(30 CHAR)  NOT NULL,
    VENDOR_NAME            VARCHAR2(200 CHAR) NOT NULL,
    LEGAL_NAME             VARCHAR2(200 CHAR),
    EMAIL_ADDRESS          VARCHAR2(254 CHAR),
    PHONE_NUMBER           VARCHAR2(50 CHAR),
    TAX_ID                 VARCHAR2(50 CHAR),
    PAYMENT_TERM_CODE      VARCHAR2(20 CHAR)  DEFAULT 'NET30' NOT NULL,
    CURRENCY_CODE          CHAR(3 CHAR)       DEFAULT 'USD' NOT NULL,
    INTACCT_VENDOR_ID      VARCHAR2(50 CHAR),
    STATUS                 VARCHAR2(20 CHAR)  DEFAULT 'ACTIVE' NOT NULL,
    CREATED_AT             TIMESTAMP(6)       DEFAULT SYSTIMESTAMP NOT NULL,
    UPDATED_AT             TIMESTAMP(6)       DEFAULT SYSTIMESTAMP NOT NULL,
    CONSTRAINT PK_VENDORS PRIMARY KEY (VENDOR_ID),
    CONSTRAINT UQ_VENDORS_CODE UNIQUE (VENDOR_CODE),
    CONSTRAINT UQ_VENDORS_INTACCT_ID UNIQUE (INTACCT_VENDOR_ID),
    CONSTRAINT CK_VENDORS_STATUS CHECK (STATUS IN ('ACTIVE', 'INACTIVE', 'ON_HOLD')),
    CONSTRAINT CK_VENDORS_TERM CHECK (PAYMENT_TERM_CODE IN ('DUE_ON_RECEIPT', 'NET15', 'NET30', 'NET45', 'NET60'))
)
SQL);
    },
];
