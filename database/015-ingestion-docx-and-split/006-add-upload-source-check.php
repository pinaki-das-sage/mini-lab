<?php
/**
 * Purpose: Adds docx as a text source: the text of a Word file, read exactly by the server.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE INVOICE_UPLOADS ADD CONSTRAINT CK_INVOICE_UPLOADS_SOURCE
    CHECK (TEXT_SOURCE IS NULL OR TEXT_SOURCE IN ('pdf_text', 'ocr', 'text_file', 'docx'))
SQL);
    },
];
