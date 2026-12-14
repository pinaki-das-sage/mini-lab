<?php
/**
 * Purpose: Checks the approval transition table and its lookup and permission helpers.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/services/ApprovalTransitions.php';

function checkTransition(bool $value, string $message): void
{
    global $transitionChecks;
    if (!$value) { throw new RuntimeException($message); }
    $transitionChecks++;
}
$transitionChecks = 0;

function transitionUser(int $id, array $permissions, string $role = 'non-admin'): array
{
    return ['id' => $id, 'active' => true, 'role' => $role, 'permissions' => $permissions];
}

$creator = transitionUser(10, ['invoices' => ['update' => true]]);
$otherEditor = transitionUser(11, ['invoices' => ['update' => true]]);
$levelOne = transitionUser(20, ['approvals' => ['read' => true], 'approval_level_1' => ['update' => true]]);
$levelTwo = transitionUser(30, ['approvals' => ['read' => true], 'approval_level_2' => ['update' => true]]);
$admin = transitionUser(40, [], 'admin');

$extracted = ['status' => 'EXTRACTED', 'approval_level' => 0, 'created_by' => 10];
$pendingLevel0 = ['status' => 'PENDING_APPROVAL', 'approval_level' => 0, 'created_by' => 10];
$pendingLevel1 = ['status' => 'PARTIALLY_APPROVED', 'approval_level' => 1, 'created_by' => 10];
$rejected = ['status' => 'REJECTED', 'approval_level' => 0, 'created_by' => 10];

checkTransition(array_keys(ApprovalTransitions::all()) === ['submit', 'level1_approve', 'level2_approve', 'level1_reject', 'level2_reject', 'resubmit'], 'Transition table must define all six transitions.');
checkTransition(ApprovalTransitions::find($extracted, ApprovalTransitions::SUBMIT)['id'] === 'submit', 'Submit from EXTRACTED must be submit.');
checkTransition(ApprovalTransitions::find($pendingLevel0, ApprovalTransitions::APPROVE)['id'] === 'level1_approve', 'Approve at level 0 must be level1_approve.');
checkTransition(ApprovalTransitions::find($pendingLevel1, ApprovalTransitions::APPROVE)['id'] === 'level2_approve', 'Approve at level 1 must be level2_approve.');
checkTransition(ApprovalTransitions::find($pendingLevel0, ApprovalTransitions::REJECT)['id'] === 'level1_reject', 'Reject at level 0 must be level1_reject.');
checkTransition(ApprovalTransitions::find($pendingLevel1, ApprovalTransitions::REJECT)['id'] === 'level2_reject', 'Reject at level 1 must be level2_reject.');
checkTransition(ApprovalTransitions::find($rejected, ApprovalTransitions::SUBMIT)['id'] === 'resubmit', 'Submit from REJECTED must be resubmit.');
checkTransition(ApprovalTransitions::find(['status' => 'APPROVED', 'approval_level' => 2], ApprovalTransitions::REJECT) === null, 'An approved invoice must have no outgoing transition.');
checkTransition(ApprovalTransitions::find($extracted, ApprovalTransitions::APPROVE) === null, 'An unsubmitted invoice must not be approvable.');

checkTransition(ApprovalTransitions::requiredLevels(1000.00, 1000.00) === 1, 'A total equal to the threshold needs one level.');
checkTransition(ApprovalTransitions::requiredLevels(1000.01, 1000.00) === 2, 'A total above the threshold needs two levels.');
checkTransition(ApprovalTransitions::target(ApprovalTransitions::get('level1_approve'), 1) === ['status' => 'APPROVED', 'level' => 1], 'level1_approve must complete a one-level invoice.');
checkTransition(ApprovalTransitions::target(ApprovalTransitions::get('level1_approve'), 2) === ['status' => 'PARTIALLY_APPROVED', 'level' => 1], 'level1_approve must leave a two-level invoice waiting for level 2.');
checkTransition(ApprovalTransitions::target(ApprovalTransitions::get('level2_approve'), 2) === ['status' => 'APPROVED', 'level' => 2], 'level2_approve must complete approval.');
checkTransition(ApprovalTransitions::target(ApprovalTransitions::get('level2_reject'), 2) === ['status' => 'REJECTED', 'level' => 0], 'level2_reject must reset the level to 0.');
checkTransition(ApprovalTransitions::get('level1_reject')['reason_required'] && ApprovalTransitions::get('level2_reject')['reason_required'], 'Rejections must require a reason.');
checkTransition(ApprovalTransitions::get('resubmit')['sets_required_levels'], 'Resubmission must recompute required levels.');

checkTransition(ApprovalTransitions::isPermitted(ApprovalTransitions::get('submit'), $creator, $extracted), 'The creator must be able to submit.');
checkTransition(ApprovalTransitions::isPermitted(ApprovalTransitions::get('resubmit'), $otherEditor, $rejected), 'Any user with invoices update may resubmit.');
checkTransition(!ApprovalTransitions::isPermitted(ApprovalTransitions::get('resubmit'), $levelOne, $rejected), 'A user without invoices update must not resubmit.');
checkTransition(array_keys(ApprovalTransitions::availableFor($pendingLevel0, $levelOne)) === ['level1_approve', 'level1_reject'], 'Level 1 approver must be able to approve or reject at level 0.');
checkTransition(ApprovalTransitions::availableFor($pendingLevel1, $levelOne) === [], 'Level 1 approver must not act at level 1.');
checkTransition(array_keys(ApprovalTransitions::availableFor($pendingLevel1, $levelTwo)) === ['level2_approve', 'level2_reject'], 'Level 2 approver must be able to approve or reject at level 1.');
checkTransition(ApprovalTransitions::availableFor($pendingLevel0, $levelTwo) === [], 'Level 2 approver must not act before level 1.');
checkTransition(isset(ApprovalTransitions::availableFor($pendingLevel0, $admin)['level1_approve']), 'Admin must be able to approve at level 1 without an approval flag.');

foreach ([fn () => ApprovalTransitions::get('unknown'), fn () => ApprovalTransitions::target(ApprovalTransitions::get('level1_approve'), 3), fn () => ApprovalTransitions::requiredLevels(-1, 100)] as $invalid) {
    try { $invalid(); } catch (InvalidArgumentException $expected) { $transitionChecks++; continue; }
    throw new RuntimeException('Invalid input was accepted.');
}

echo "{$transitionChecks} approval transition checks passed.\n";
