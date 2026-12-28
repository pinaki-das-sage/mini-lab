<?php
/**
 * Purpose: Registers permission-controlled objects and checks individual CRUD actions.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

/** Add a stable key and label here when a new business object is introduced. */
function intelliFlowObjects(): array
{
    return [
        'vendors' => 'Vendors',
        'gl_accounts' => 'GL accounts',
        'invoices' => 'Invoices',
        'approvals' => 'Approvals',
        'approval_level_1' => 'Approval level 1',
        'approval_level_2' => 'Approval level 2',
        'exports' => 'Exports',
    ];
}

function intelliFlowActions(): array
{
    return ['create', 'read', 'update', 'delete'];
}

/**
 * Approval-level objects are explicit grants for non-admin users, who must be assigned the flag.
 * Admins are approvers at both levels. The flag is the 'update' action.
 */
function intelliFlowApprovalLevelObjects(): array
{
    return [1 => 'approval_level_1', 2 => 'approval_level_2'];
}

function intelliFlowApprovalLevelAction(): string
{
    return 'update';
}

function intelliFlowObjectActions(string $object): array
{
    return match ($object) {
        'vendors' => ['create', 'read'],
        'gl_accounts' => ['read'],
        default => intelliFlowActions(),
    };
}

function intelliFlowCanAccessMasterData(array $user): bool
{
    return intelliFlowCan($user, 'vendors', 'read')
        || intelliFlowCan($user, 'vendors', 'create')
        || intelliFlowCan($user, 'gl_accounts', 'read');
}

/** Admins manage users and can perform every registered action, including approving at any level. */
function intelliFlowCan(array $user, string $object, string $action): bool
{
    if (($user['active'] ?? false) !== true || !in_array($action, intelliFlowActions(), true)) {
        return false;
    }
    if ($object === 'users') {
        return ($user['role'] ?? '') === 'admin';
    }
    if (!array_key_exists($object, intelliFlowObjects()) || !in_array($action, intelliFlowObjectActions($object), true)) {
        return false;
    }
    if (($user['role'] ?? '') === 'admin') {
        return true;
    }
    return ($user['permissions'][$object][$action] ?? false) === true;
}

/** Admins may approve at either level; other users need the stored approval-level flag. */
function intelliFlowCanApproveAtLevel(array $user, int $level): bool
{
    $object = intelliFlowApprovalLevelObjects()[$level] ?? null;
    if ($object === null || ($user['active'] ?? false) !== true) {
        return false;
    }
    return ($user['role'] ?? '') === 'admin' || intelliFlowCan($user, $object, intelliFlowApprovalLevelAction());
}
