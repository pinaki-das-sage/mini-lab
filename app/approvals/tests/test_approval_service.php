<?php
/**
 * Purpose: Exercises approve and reject decisions and the approval queues with an isolated SQLite test adapter.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once __DIR__ . '/support/approval_test_support.php';

$db = new ApprovalTestDatabase();
$service = new ApprovalService($db, $db->masterData);

$creator = approvalUser(10, 'creator', [1]);
$levelOne = approvalUser(20, 'level.one', [1]);
$otherOne = approvalUser(21, 'other.one', [1]);
$levelTwo = approvalUser(30, 'level.two', [2]);
$admin = approvalUser(40, 'admin', [], 'admin');
// The same person as $levelOne after an administrator moved them to level 2.
$movedUser = approvalUser(20, 'level.one', [2]);
foreach ([$creator, $levelOne, $otherOne, $levelTwo, $admin] as $user) { $db->addUser($user); }

// One-level invoice: level 1 approval completes it and writes one APPROVED row with the session user's identity.
$db->addInvoice(1, 1000.00, $creator);
$result = $service->approve(1, $levelOne, 0);
checkApproval($result['status'] === 'APPROVED' && $result['transition'] === 'level1_approve' && $db->level(1) === 1, 'Level 1 must complete an invoice at the threshold.');
$log = $db->selectOne("SELECT APPROVAL_LOG_ID, MODIFIED_BY, MODIFIED_BY_USER_ID FROM APPROVAL_LOGS WHERE INVOICE_ID = 1 AND ACTION_TYPE = 'APPROVED'");
checkApproval($db->logCount(1) === 2 && (int) $log['APPROVAL_LOG_ID'] === $result['approvalLogId']
    && $log['MODIFIED_BY'] === 'level.one' && (int) $log['MODIFIED_BY_USER_ID'] === 20, 'Approval must write exactly one log row for the session user.');
expectApprovalFailure(ApprovalStaleException::class, fn () => $service->approve(1, $levelOne, 0), $db, 1, 'A double click must be refused as stale.');

// Two-level invoice: level 1 makes it PARTIALLY_APPROVED, then a different level 2 approver completes it.
$db->addInvoice(2, 1500.00, $creator);
$result = $service->approve(2, $levelOne, 0);
checkApproval($result['status'] === 'PARTIALLY_APPROVED' && $result['approvalLevel'] === 1
    && $db->status(2) === 'PARTIALLY_APPROVED' && $db->level(2) === 1, 'Level 1 must leave a two-level invoice partially approved.');
expectApprovalFailure(ApprovalStaleException::class, fn () => $service->approve(2, $levelOne, 0), $db, 2, 'A level 1 retry after the invoice moved must be stale.');
expectApprovalFailure(ApprovalForbiddenException::class, fn () => $service->approve(2, $levelOne, 1), $db, 2, 'A level 1 approver must not act at level 2.');
$result = $service->approve(2, $levelTwo, 1);
checkApproval($result['status'] === 'APPROVED' && $result['transition'] === 'level2_approve' && $db->level(2) === 2, 'Level 2 must complete approval.');

// The same person may approve both levels, and an admin may approve at either level.
$db->addInvoice(10, 1500.00, $creator);
$bothLevels = approvalUser(20, 'level.one', [1, 2]);
$service->approve(10, $bothLevels, 0);
checkApproval($service->approve(10, $bothLevels, 1)['status'] === 'APPROVED', 'The same user must be able to approve both levels.');
$db->addInvoice(11, 1500.00, $creator);
$service->approve(11, $admin, 0);
checkApproval($service->approve(11, $admin, 1)['status'] === 'APPROVED', 'An admin must be able to approve at both levels.');

// Level order and a missing user; the submitter may approve their own bill when they hold the level flag.
$db->addInvoice(3, 1500.00, $creator);
expectApprovalFailure(ApprovalForbiddenException::class, fn () => $service->approve(3, $levelTwo, 0), $db, 3, 'Level 2 must not approve before level 1.');
$db->addInvoice(12, 500.00, $creator);
checkApproval($service->approve(12, $creator, 0)['status'] === 'APPROVED', 'A submitter with the level 1 flag must be able to approve their own bill.');
expectApprovalFailure(ApprovalForbiddenException::class, fn () => $service->approve(3, ['username' => ''] + $levelOne, 0), $db, 3, 'A request without a user must be refused.');

// Rejection needs a reason, resets the level, and logs the reason at the rejecting level.
expectApprovalFailure(ApprovalValidationException::class, fn () => $service->reject(3, $levelOne, 0, '   '), $db, 3, 'A rejection without a reason must be refused.');
$result = $service->reject(3, $levelOne, 0, 'Wrong vendor');
checkApproval($result['status'] === 'REJECTED' && $result['transition'] === 'level1_reject' && $db->level(3) === 0, 'Level 1 rejection must reject the invoice.');
$comment = $db->selectOne("SELECT COMMENTS, APPROVAL_LEVEL FROM APPROVAL_LOGS WHERE INVOICE_ID = 3 AND ACTION_TYPE = 'REJECTED'");
checkApproval($comment['COMMENTS'] === 'Wrong vendor' && (int) $comment['APPROVAL_LEVEL'] === 1, 'The rejection reason must be logged at level 1.');
expectApprovalFailure(ApprovalStaleException::class, fn () => $service->approve(3, $levelOne, 0), $db, 3, 'A rejected invoice must not be approvable.');

// After a level 2 rejection and resubmission, the earlier level 1 approval no longer counts.
$db->addInvoice(4, 1500.00, $creator);
$service->approve(4, $levelOne, 0);
$result = $service->reject(4, $levelTwo, 1, 'Amount mismatch');
checkApproval($result['status'] === 'REJECTED' && $result['transition'] === 'level2_reject' && $db->level(4) === 0, 'Level 2 rejection must reject the invoice and reset the level.');
$db->resubmit(4, $creator);
expectApprovalFailure(ApprovalStaleException::class, fn () => $service->approve(4, $levelTwo, 1), $db, 4, 'Resubmission must restart approval at level 1.');
$service->approve(4, $otherOne, 0);
checkApproval($service->approve(4, $movedUser, 1)['status'] === 'APPROVED', 'An approval from a previous cycle must not block a level 2 decision.');

// GL coding must be complete and active before approval, but not before rejection.
$db->addInvoice(5, 500.00, $creator, 'PENDING_APPROVAL', [null, 3]);
try { $service->approve(5, $levelOne, 0); throw new RuntimeException('Invalid GL coding was approved.'); }
catch (ApprovalValidationException $error) {
    checkApproval($error->errors() === ['Line 1: Missing GL account.', 'Line 2: Inactive GL account.'], 'GL errors must list each line.');
}
checkApproval($db->status(5) === 'PENDING_APPROVAL' && $db->logCount(5) === 1, 'A failed approval must roll back.');
checkApproval($service->reject(5, $levelOne, 0, 'Fix the GL codes')['status'] === 'REJECTED', 'Invalid GL coding must not block rejection.');

// Bills without an uploader or a SUBMITTED row (seed bills) are decided like any other.
$db->addInvoice(6, 200.00, null);
checkApproval($service->approve(6, $levelOne, 0)['status'] === 'APPROVED', 'A bill without an uploader must be approvable.');
expectApprovalFailure(ApprovalNotFoundException::class, fn () => $service->approve(999, $levelOne, 0), $db, 1, 'A missing invoice must be reported as not found.');

// Queues list every bill waiting at the caller's level, oldest first, whoever submitted it.
$db->addInvoice(7, 500.00, $levelOne);
$db->addInvoice(8, 1500.00, $creator);
$service->approve(8, $levelOne, 0);
$db->addInvoice(9, 1500.00, $creator);
$levelOneQueue = $service->queue($levelOne, 1);
checkApproval(array_column($levelOneQueue, 'invoiceId') === [7, 9], 'The level 1 queue must list every invoice waiting at level 1, oldest first.');
checkApproval($levelOneQueue[1]['invoiceNumber'] === 'INV-9' && $levelOneQueue[1]['vendorName'] === 'Acme Supplies'
    && $levelOneQueue[1]['requiredLevels'] === 2 && $levelOneQueue[1]['submittedBy'] === 'creator', 'Queue rows must carry invoice details.');
checkApproval($levelOneQueue[0]['submittedBy'] === 'level.one', 'The submitter must still see their own bill in the queue.');
$levelTwoQueue = $service->queue($levelTwo, 2);
checkApproval(array_column($levelTwoQueue, 'invoiceId') === [8] && $levelTwoQueue[0]['level1ApprovedBy'] === 'level.one', 'The level 2 queue must list invoices approved at level 1.');
checkApproval(array_column($service->queue($movedUser, 2), 'invoiceId') === [8], 'A level 1 approver may approve level 2 of the same invoice.');
foreach ([[ApprovalForbiddenException::class, $levelOne, 2], [ApprovalValidationException::class, $levelOne, 3]] as [$class, $queueUser, $queueLevel]) {
    try { $service->queue($queueUser, $queueLevel); throw new RuntimeException('Queue access was not refused.'); }
    catch (ApprovalException $error) { checkApproval($error instanceof $class, 'Queue refusal must raise ' . $class . '.'); }
}

echo "{$approvalChecks} approval service checks passed (SQLite adapter; Oracle not exercised).\n";
