<?php
/**
 * Purpose: Decides who may open an approval invoice and reads approval-level flags directly from the session user.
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

    /** The creator, any user with a level flag, or an admin may open an invoice. */
    public static function canViewInvoice(array $user, ?int $creatorId): bool
    {
        if (($user['active'] ?? false) !== true) {
            return false;
        }
        return ($user['role'] ?? '') === 'admin'
            || self::hasLevelFlag($user)
            || ($creatorId !== null && $creatorId === (int) $user['id']);
    }
}
