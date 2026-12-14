<?php
/**
 * Purpose: Defines the invoice approval transitions (submit, level 1 and level 2 approve or reject, resubmit) as shared data for approval services and screens.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/common/auth/permissions.php';

/**
 * Invoice arrays passed to these helpers use the keys status, approval_level, required_levels and created_by.
 * approval_level counts the levels already approved in the current cycle (0 after submit or rejection).
 * Locking, stale checks and separation of duties between approvers belong to the approval service.
 */
final class ApprovalTransitions
{
    public const SUBMIT = 'SUBMIT';
    public const APPROVE = 'APPROVE';
    public const REJECT = 'REJECT';

    public static function all(): array
    {
        $levels = intelliFlowApprovalLevelObjects();
        $flag = intelliFlowApprovalLevelAction();
        $submit = ['action' => self::SUBMIT, 'to_status' => 'PENDING_APPROVAL', 'to_level' => 0,
            'permission' => ['invoices', 'update'], 'creator_only' => true, 'reason_required' => false,
            'sets_required_levels' => true, 'log_action' => 'SUBMITTED', 'log_level' => 1];
        $approve = ['action' => self::APPROVE, 'creator_only' => false,
            'reason_required' => false, 'sets_required_levels' => false, 'log_action' => 'APPROVED'];
        $reject = ['action' => self::REJECT, 'to_status' => 'REJECTED', 'to_level' => 0,
            'creator_only' => false, 'reason_required' => true,
            'sets_required_levels' => false, 'log_action' => 'REJECTED'];

        return [
            'submit' => $submit + ['from_status' => 'EXTRACTED', 'from_level' => 0],
            'level1_approve' => $approve + ['from_status' => 'PENDING_APPROVAL', 'from_level' => 0, 'to_status' => 'PARTIALLY_APPROVED', 'to_level' => 1,
                'permission' => [$levels[1], $flag], 'log_level' => 1],
            'level2_approve' => $approve + ['from_status' => 'PARTIALLY_APPROVED', 'from_level' => 1, 'to_status' => 'APPROVED', 'to_level' => 2,
                'permission' => [$levels[2], $flag], 'log_level' => 2],
            'level1_reject' => $reject + ['from_status' => 'PENDING_APPROVAL', 'from_level' => 0, 'permission' => [$levels[1], $flag], 'log_level' => 1],
            'level2_reject' => $reject + ['from_status' => 'PARTIALLY_APPROVED', 'from_level' => 1, 'permission' => [$levels[2], $flag], 'log_level' => 2],
            'resubmit' => $submit + ['from_status' => 'REJECTED', 'from_level' => 0],
        ];
    }

    public static function get(string $id): array
    {
        $transition = self::all()[$id] ?? null;
        if ($transition === null) { throw new InvalidArgumentException('Unknown approval transition.'); }
        return ['id' => $id] + $transition;
    }

    /** Level 1 alone approves invoices up to the threshold; larger invoices also need level 2. */
    public static function requiredLevels(float $totalAmount, float $threshold): int
    {
        if ($totalAmount < 0 || $threshold < 0) { throw new InvalidArgumentException('Amounts must not be negative.'); }
        return $totalAmount <= $threshold ? 1 : 2;
    }

    /** Returns the transition an action would take from the invoice's current state, or null if none applies. */
    public static function find(array $invoice, string $action): ?array
    {
        foreach (self::all() as $id => $transition) {
            if ($transition['action'] === $action && self::startsFrom($transition, $invoice)) {
                return ['id' => $id] + $transition;
            }
        }
        return null;
    }

    /** Resolves the resulting status and level; an approval completes once the required levels are reached. */
    public static function target(array $transition, int $requiredLevels): array
    {
        if (!in_array($requiredLevels, [1, 2], true)) { throw new InvalidArgumentException('Required levels must be 1 or 2.'); }
        if ($transition['action'] === self::APPROVE && $transition['to_level'] >= $requiredLevels) {
            return ['status' => 'APPROVED', 'level' => $transition['to_level']];
        }
        return ['status' => $transition['to_status'], 'level' => $transition['to_level']];
    }

    public static function isPermitted(array $transition, array $user, array $invoice): bool
    {
        [$object, $action] = $transition['permission'];
        $level = array_search($object, intelliFlowApprovalLevelObjects(), true);
        $allowed = $level !== false ? intelliFlowCanApproveAtLevel($user, $level) : intelliFlowCan($user, $object, $action);
        if (!$allowed) { return false; }
        return !$transition['creator_only'] || (isset($invoice['created_by'], $user['id']) && (int) $invoice['created_by'] === (int) $user['id']);
    }

    /** Transitions the user may start from the invoice's current state, for deciding which buttons to show. */
    public static function availableFor(array $invoice, array $user): array
    {
        $available = [];
        foreach (self::all() as $id => $transition) {
            if (self::startsFrom($transition, $invoice) && self::isPermitted($transition, $user, $invoice)) {
                $available[$id] = ['id' => $id] + $transition;
            }
        }
        return $available;
    }

    private static function startsFrom(array $transition, array $invoice): bool
    {
        return ($invoice['status'] ?? null) === $transition['from_status']
            && (int) ($invoice['approval_level'] ?? 0) === $transition['from_level'];
    }
}
