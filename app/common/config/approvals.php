<?php
/**
 * Purpose: Approval settings shared by every screen and service; edit here to change them everywhere.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

return [
    // Invoices with a total at or below this amount need one approval level; larger totals need two.
    'approval_threshold' => '500',
];
