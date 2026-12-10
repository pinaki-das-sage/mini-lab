<?php
/**
 * Purpose: Stores the server's second reading of unclear uploads next to the browser's reading, and which one is used.
 *
 * The existing columns (RAW_TEXT, EXTRACTION_JSON, TEXT_SOURCE, OCR_CONFIDENCE, READ_DURATION_MS) keep the browser's
 * reading unchanged; READING_CHOICE says whether the browser or server reading is the one to use.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE INVOICE_UPLOADS ADD (
    SERVER_SOURCE           VARCHAR2(20 CHAR)
        CONSTRAINT CK_INVOICE_UPLOADS_SRV_SOURCE CHECK (SERVER_SOURCE IS NULL OR SERVER_SOURCE IN ('pdf_text', 'ocr')),
    SERVER_TEXT             CLOB,
    SERVER_CONFIDENCE       NUMBER(5, 2)
        CONSTRAINT CK_INVOICE_UPLOADS_SRV_CONF CHECK (SERVER_CONFIDENCE IS NULL OR SERVER_CONFIDENCE BETWEEN 0 AND 100),
    SERVER_READ_MS          NUMBER(10)
        CONSTRAINT CK_INVOICE_UPLOADS_SRV_MS CHECK (SERVER_READ_MS IS NULL OR SERVER_READ_MS >= 0),
    SERVER_EXTRACTION_JSON  CLOB
        CONSTRAINT CK_INVOICE_UPLOADS_SRV_JSON CHECK (SERVER_EXTRACTION_JSON IS JSON),
    SERVER_ERROR            VARCHAR2(500 CHAR),
    SERVER_READ_AT          TIMESTAMP(6),
    READING_CHOICE          VARCHAR2(10 CHAR) DEFAULT 'browser' NOT NULL
        CONSTRAINT CK_INVOICE_UPLOADS_CHOICE CHECK (READING_CHOICE IN ('browser', 'server'))
)
SQL);
    },
];
