<?php
/**
 * Purpose: Adds the link from one bill of a split PDF to the original upload, with its page range.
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
    PARENT_UPLOAD_ID NUMBER(12),
    PAGE_FROM        NUMBER(4),
    PAGE_TO          NUMBER(4),
    CONSTRAINT FK_INVOICE_UPLOADS_PARENT FOREIGN KEY (PARENT_UPLOAD_ID) REFERENCES INVOICE_UPLOADS (UPLOAD_ID),
    CONSTRAINT CK_INVOICE_UPLOADS_PAGES CHECK (
        (PARENT_UPLOAD_ID IS NULL AND PAGE_FROM IS NULL AND PAGE_TO IS NULL)
        OR (PARENT_UPLOAD_ID IS NOT NULL AND PAGE_FROM >= 1 AND PAGE_TO >= PAGE_FROM)
    )
)
SQL);
    },
];
