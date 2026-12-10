<?php
/**
 * Purpose: Exercises approve and reject decisions with an isolated SQLite test adapter.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once __DIR__ . '/support/approval_test_support.php';

$db = new ApprovalTestDatabase();
$service = new ApprovalService($db, 1000.00);

$creator = approvalUser('creator', [1]);
$levelOne = approvalUser('level.one', [1]);
$levelTwo = approvalUser('level.two', [2]);
$adminNoFlag = approvalUser('admin', [], 'admin');

// One-level invoice: level 1 approval completes it and writes one APPROVED log at level 1.
$db->addInvoice(1, 1000.00);
$result = $service->approve(1, $levelOne, 0);
checkApproval($result['status'] === 'APPROVED' && $result['transition'] === 'level1_approve', 'Level 1 must complete an invoice at the threshold.');
checkApproval($db->logCount(1) === 2, 'Approval must write exactly one log row.');
expectApprovalFailure(ApprovalStaleException::class, fn () => $service->approve(1, $levelOne, 0), $db, 1, 'A double click must be refused as stale.');

// Two-level invoice: level 1 leaves it pending, then a different level 2 approver completes it.
$db->addInvoice(2, 1500.00);
$result = $service->approve(2, $levelOne, 0);
checkApproval($result['status'] === 'PENDING_APPROVAL' && $result['approvalLevel'] === 1, 'Level 1 must leave a two-level invoice pending.');
checkApproval($service->state(2)['level1_approved_by'] === 'level.one', 'State must report the level 1 approver.');
expectApprovalFailure(ApprovalStaleException::class, fn () => $service->approve(2, $levelOne, 0), $db, 2, 'A level 1 retry after the level moved must be stale.');
expectApprovalFailure(ApprovalForbiddenException::class, fn () => $service->approve(2, $levelOne, 1), $db, 2, 'A level 1 approver must not act at level 2.');
$movedUser = approvalUser('level.one', [2]);
expectApprovalFailure(ApprovalForbiddenException::class, fn () => $service->approve(2, $movedUser, 1), $db, 2, 'The level 1 approver must not also approve at level 2.');
$result = $service->approve(2, $levelTwo, 1);
checkApproval($result['status'] === 'APPROVED' && $result['transition'] === 'level2_approve', 'Level 2 must complete approval.');

// Level order, self-approval and admin without a flag.
$db->addInvoice(3, 1500.00);
expectApprovalFailure(ApprovalForbiddenException::class, fn () => $service->approve(3, $levelTwo, 0), $db, 3, 'Level 2 must not approve before level 1.');
expectApprovalFailure(ApprovalForbiddenException::class, fn () => $service->approve(3, $creator, 0), $db, 3, 'The submitter must not approve their own invoice.');
expectApprovalFailure(ApprovalForbiddenException::class, fn () => $service->approve(3, $adminNoFlag, 0), $db, 3, 'An admin without an approval flag must be refused.');
expectApprovalFailure(ApprovalForbiddenException::class, fn () => $service->approve(3, ['username' => ''] + $levelOne, 0), $db, 3, 'A request without a user must be refused.');

// Rejection needs a reason, resets the cycle, and logs the reason at the rejecting level.
expectApprovalFailure(ApprovalValidationException::class, fn () => $service->reject(3, $levelOne, 0, '   '), $db, 3, 'A rejection without a reason must be refused.');
$result = $service->reject(3, $levelOne, 0, 'Wrong vendor');
checkApproval($result['status'] === 'REJECTED' && $result['transition'] === 'level1_reject', 'Level 1 rejection must reject the invoice.');
$comment = $db->selectOne("SELECT COMMENTS, APPROVAL_LEVEL FROM APPROVAL_LOGS WHERE INVOICE_ID = 3 AND ACTION_TYPE = 'REJECTED'");
checkApproval($comment['COMMENTS'] === 'Wrong vendor' && (int) $comment['APPROVAL_LEVEL'] === 1, 'The rejection reason must be logged at level 1.');
expectApprovalFailure(ApprovalStaleException::class, fn () => $service->approve(3, $levelOne, 0), $db, 3, 'A rejected invoice must not be approvable.');

// After a level 2 rejection and resubmission, the previous level 1 approval no longer counts.
$db->addInvoice(4, 1500.00);
$service->approve(4, $levelOne, 0);
$result = $service->reject(4, $levelTwo, 1, 'Amount mismatch');
checkApproval($result['status'] === 'REJECTED' && $result['transition'] === 'level2_reject', 'Level 2 rejection must reject the invoice.');
$db->execute("UPDATE INVOICES SET STATUS = 'PENDING_APPROVAL' WHERE INVOICE_ID = 4");
$db->log(4, 1, 'SUBMITTED', 'creator');
$state = $service->state(4);
checkApproval($state['approval_level'] === 0 && $state['level1_approved_by'] === null, 'Resubmission must restart approval at level 1.');

// GL coding must be complete and active before approval, but not before rejection.
$db->addInvoice(5, 500.00, 'PENDING_APPROVAL', 'creator', [null, 3]);
try { $service->approve(5, $levelOne, 0); throw new RuntimeException('Invalid GL coding was approved.'); }
catch (ApprovalValidationException $error) {
    checkApproval($error->errors() === ['Line 1: no GL account selected.', 'Line 2: the GL account is inactive.'], 'GL errors must list each line.');
}
checkApproval($db->status(5) === 'PENDING_APPROVAL' && $db->logCount(5) === 1, 'A failed approval must roll back.');
checkApproval($service->reject(5, $levelOne, 0, 'Fix the GL codes')['status'] === 'REJECTED', 'Invalid GL coding must not block rejection.');

// Seed invoices may have no SUBMITTED row; they start at level 0 with no known submitter.
$db->addInvoice(6, 200.00, 'PENDING_APPROVAL', null);
checkApproval($service->approve(6, $levelOne, 0)['status'] === 'APPROVED', 'An invoice without a submission log must still be approvable at level 1.');

expectApprovalFailure(ApprovalNotFoundException::class, fn () => $service->approve(999, $levelOne, 0), $db, 1, 'A missing invoice must be reported as not found.');

// Queues list pending invoices at the caller's level only, and flag invoices the caller may not decide on.
$db->addInvoice(7, 500.00, 'PENDING_APPROVAL', 'level.one');
$db->addInvoice(8, 1500.00);
$service->approve(8, $levelOne, 0);
$levelOneQueue = $service->queue($levelOne, 1);
checkApproval(array_column($levelOneQueue, 'invoiceId') === [4, 7], 'The level 1 queue must list only pending invoices at level 0, oldest first.');
checkApproval($levelOneQueue[0]['invoiceNumber'] === 'INV-4' && $levelOneQueue[0]['vendorName'] === 'Acme Supplies'
    && $levelOneQueue[0]['requiredLevels'] === 2 && $levelOneQueue[0]['submittedBy'] === 'creator' && $levelOneQueue[0]['blockedReason'] === null, 'Queue rows must carry invoice details.');
checkApproval($levelOneQueue[1]['blockedReason'] === 'You submitted this invoice.', 'The submitter must see their own invoice as blocked.');
$levelTwoQueue = $service->queue($levelTwo, 2);
checkApproval(array_column($levelTwoQueue, 'invoiceId') === [8] && $levelTwoQueue[0]['level1ApprovedBy'] === 'level.one', 'The level 2 queue must list invoices approved at level 1.');
checkApproval($service->queue($movedUser, 2)[0]['blockedReason'] === 'You approved level 1 of this invoice.', 'The level 1 approver must see the invoice as blocked at level 2.');
foreach ([[ApprovalForbiddenException::class, $levelOne, 2], [ApprovalForbiddenException::class, $adminNoFlag, 1], [ApprovalValidationException::class, $levelOne, 3]] as [$class, $queueUser, $queueLevel]) {
    try { $service->queue($queueUser, $queueLevel); throw new RuntimeException('Queue access was not refused.'); }
    catch (ApprovalException $error) { checkApproval($error instanceof $class, 'Queue refusal must raise ' . $class . '.'); }
}

echo "{$approvalChecks} approval service checks passed (SQLite adapter; Oracle not exercised).\n";
