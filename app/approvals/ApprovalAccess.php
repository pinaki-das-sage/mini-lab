<?php
/**
 * Purpose: Decides who may open an approval invoice and checks approval-level rights through the shared permission helpers.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/common/auth/permissions.php';

final class ApprovalAccess
{
    /** Delegates to intelliFlowCanApproveAtLevel(), which allows admins and users with the stored level flag. */
    public static function hasLevelFlag(array $user, ?int $level = null): bool
    {
        foreach ($level === null ? [1, 2] : [$level] as $number) {
            if (intelliFlowCanApproveAtLevel($user, $number)) {
                return true;
            }
        }
        return false;
    }

    /** Bills are shared: anyone with invoices read may open any of them. */
    public static function canViewInvoice(array $user): bool
    {
        return intelliFlowCan($user, 'invoices', 'read');
    }
}
