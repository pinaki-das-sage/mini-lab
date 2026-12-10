<?php
/**
 * Purpose: Adds the nullable invoice owner link; legacy invoices keep CREATED_BY NULL.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    'type' => 'schema',
    'up' => static function ($db): void {
        $db->execute(<<<'SQL'
ALTER TABLE INVOICES ADD (CREATED_BY NUMBER(12), CONSTRAINT FK_INVOICES_CREATED_BY FOREIGN KEY (CREATED_BY) REFERENCES APP_USERS (USER_ID))
SQL);
    },
];
