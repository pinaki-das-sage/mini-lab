<?php
/**
 * Purpose: Exercises level 1 approve, reject and bulk approve decisions and the upload-enriched approval queue with an isolated SQLite adapter.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once __DIR__ . '/support/approval_test_support.php';
require_once dirname(__DIR__) . '/services/ApprovalDecisionService.php';
require_once dirname(__DIR__) . '/services/ApprovalQueueReader.php';
require_once dirname(__DIR__) . '/services/ApprovalSubmitService.php';

$db = new ApprovalTestDatabase();
$decisions = new ApprovalDecisionService($db, $db->masterData);
$queue = new ApprovalQueueReader($db, $db->masterData);
// No override: the threshold comes from app/common/config/approvals.php.
$submitter = new ApprovalSubmitService($db);

/** A user who can create and submit invoices, optionally holding approval level flags. */
function invoiceWriter(int $id, string $username, array $levels = []): array
{
    $user = approvalUser($id, $username, $levels);
    $user['permissions']['invoices'] = ['create' => true, 'read' => true, 'update' => true];
    return $user;
}

/** Status, level and log count, to prove a refused decision changed nothing. */
function snapshot(ApprovalTestDatabase $db, int $invoiceId): array
{
    return [$db->status($invoiceId), $db->level($invoiceId), $db->logCount($invoiceId)];
}

function approvedLogs(ApprovalTestDatabase $db, int $invoiceId, int $level): int
{
    return (int) $db->selectOne("SELECT COUNT(*) AS TOTAL FROM APPROVAL_LOGS WHERE INVOICE_ID = :id AND ACTION_TYPE = 'APPROVED' AND APPROVAL_LEVEL = :level",
        ['id' => $invoiceId, 'level' => $level])['TOTAL'];
}

$alice = invoiceWriter(10, 'alice');
$bob = invoiceWriter(11, 'bob');
$carol = invoiceWriter(12, 'carol', [1]);
$approver = approvalUser(20, 'approver', [1]);
$approver['permissions']['approvals']['update'] = false;
$approverTwo = approvalUser(30, 'approver.two', [2]);
$admin = approvalUser(40, 'admin', [], 'admin');
$normal = invoiceWriter(50, 'normal');
foreach ([$alice, $bob, $carol, $approver, $approverTwo, $admin, $normal] as $user) { $db->addUser($user); }

/** Creates an EXTRACTED invoice for the owner and submits it through the real submit service. */
function submitted(ApprovalTestDatabase $db, ApprovalSubmitService $submitter, int $id, float $total, array $owner, array $glAccounts = [1, 2]): array
{
    $db->addInvoice($id, $total, $owner, 'EXTRACTED', $glAccounts);
    $result = $submitter->submit($owner, $id);
    checkApproval($result['ok'] === true, 'Submit failed for invoice ' . $id . ': ' . $result['message']);
    return $result;
}

checkApproval($submitter->threshold() === '500', 'The approval threshold must come from app/common/config/approvals.php.');

// 1. A total of exactly 500.00 needs one level, so level 1 approval completes it.
checkApproval(submitted($db, $submitter, 1, 500.00, $alice)['required_levels'] === 1, 'A total of 500.00 must need one approval level.');
$result = $decisions->approve($approver, 1, 1);
checkApproval($result['ok'] && $result['code'] === 'approved' && $db->status(1) === 'APPROVED' && approvedLogs($db, 1, 1) === 1,
    'Level 1 approval of a 500.00 invoice must make it APPROVED with one level 1 log row.');

// 2. A total of 500.01 needs two levels: level 1 approval makes it PARTIALLY_APPROVED and moves it to the level 2 queue.
checkApproval(submitted($db, $submitter, 2, 500.01, $alice)['required_levels'] === 2, 'A total of 500.01 must need two approval levels.');
checkApproval(in_array(2, array_column($queue->listForLevel(1), 'id'), true), 'A submitted invoice must wait in the level 1 queue.');
$result = $decisions->approve($approver, 2, 1);
checkApproval($result['ok'] && $result['code'] === 'partially_approved' && $db->status(2) === 'PARTIALLY_APPROVED' && $db->level(2) === 1,
    'Level 1 approval of a 500.01 invoice must leave it PARTIALLY_APPROVED at level 1.');
checkApproval(!in_array(2, array_column($queue->listForLevel(1), 'id'), true) && array_column($queue->listForLevel(2), 'id') === [2],
    'A partially approved invoice must leave the level 1 queue and wait in the level 2 queue.');

// 3. Rejection needs a reason of 1 to 1000 characters; a valid rejection resets the level and logs the reason.
submitted($db, $submitter, 3, 200.00, $alice);
$before = snapshot($db, 3);
foreach (['', '   ', str_repeat('x', 1001)] as $reason) {
    $result = $decisions->reject($approver, 3, 1, $reason);
    checkApproval(!$result['ok'] && in_array($result['code'], ['reason_required', 'reason_too_long'], true) && snapshot($db, 3) === $before,
        'An empty, blank or too long reason must be refused without changes.');
}
$result = $decisions->reject($approver, 3, 1, '  Duplicate bill  ');
$log = $db->selectOne("SELECT COMMENTS, APPROVAL_LEVEL FROM APPROVAL_LOGS WHERE INVOICE_ID = 3 AND ACTION_TYPE = 'REJECTED'");
checkApproval($result['ok'] && $result['code'] === 'rejected' && $db->status(3) === 'REJECTED' && $db->level(3) === 0
    && $log['COMMENTS'] === 'Duplicate bill' && (int) $log['APPROVAL_LEVEL'] === 1, 'A rejection must reset the level and log the trimmed reason at level 1.');

// 4. Missing, unknown or inactive GL accounts block approval with one error per line.
submitted($db, $submitter, 4, 100.00, $alice, [null, 3, 99]);
$before = snapshot($db, 4);
$result = $decisions->approve($approver, 4, 1);
checkApproval(!$result['ok'] && $result['code'] === 'gl_errors' && snapshot($db, 4) === $before
    && $result['warnings'] === ['Line 1: Missing GL account.', 'Line 2: Inactive GL account.', 'Line 3: Unknown GL account.'],
    'Invalid GL coding must refuse approval with line errors and change nothing.');

// 4b. Vendor and GL activity come from Sage Intacct: an inactive vendor, an unlinked account or an outage blocks approval.
submitted($db, $submitter, 41, 100.00, $alice);
$before = snapshot($db, 41);
$db->masterData->vendorStatuses['V-1'] = 'INACTIVE';
$result = $decisions->approve($approver, 41, 1);
checkApproval(!$result['ok'] && $result['code'] === 'gl_errors' && $result['warnings'] === ['Inactive vendor.'] && snapshot($db, 41) === $before,
    'An inactive vendor must refuse approval and change nothing.');
$row = array_column((new ApprovalQueueReader($db, $db->masterData))->listForLevel(1), null, 'id')[41];
checkApproval($row['vendor_ok'] === false && $row['vendor_status'] === 'Inactive' && $row['gl_ready'] === true,
    'The queue must flag an inactive vendor without touching the GL coding status.');
$db->masterData->vendorStatuses['V-1'] = 'ACTIVE_NON_POSTING';
checkApproval($decisions->approve($approver, 41, 1)['warnings'] === ['Vendor is not active in Sage Intacct (ACTIVE_NON_POSTING).'],
    'A vendor that is not fully active must refuse approval.');
$db->masterData->vendorStatuses['V-1'] = 'ACTIVE';
$db->masterData->glStatuses['GL-2'] = 'ACTIVE_NON_POSTING';
$result = $decisions->approve($approver, 41, 1);
checkApproval($result['ok'] && $db->status(41) === 'APPROVED', 'A GL account that is active but non-posting must still allow approval.');
$db->masterData->glStatuses['GL-2'] = 'ACTIVE';

submitted($db, $submitter, 42, 100.00, $alice);
$before = snapshot($db, 42);
$db->execute('UPDATE GL_ACCOUNTS SET INTACCT_GL_ACCOUNT_ID = NULL WHERE GL_ACCOUNT_ID = 2');
$result = $decisions->approve($approver, 42, 1);
checkApproval(!$result['ok'] && $result['warnings'] === ['Line 2: GL account is not linked to Sage Intacct.'] && snapshot($db, 42) === $before,
    'A GL account without a Sage Intacct key must refuse approval.');
$db->execute("UPDATE GL_ACCOUNTS SET INTACCT_GL_ACCOUNT_ID = 'GL-2' WHERE GL_ACCOUNT_ID = 2");
unset($db->masterData->glStatuses['GL-2']);
checkApproval($decisions->approve($approver, 42, 1)['warnings'] === ['Line 2: GL account was not found in Sage Intacct.'],
    'A GL key that Sage Intacct does not know must refuse approval.');
$db->masterData->glStatuses['GL-2'] = 'ACTIVE';

$db->masterData->down = true;
$result = $decisions->approve($approver, 42, 1);
checkApproval(!$result['ok'] && $result['code'] === 'master_data_unavailable' && snapshot($db, 42) === $before,
    'An unreachable Sage Intacct must refuse approval and change nothing.');
$outage = new ApprovalQueueReader($db, $db->masterData);
$row = array_column($outage->listForLevel(1), null, 'id')[42];
checkApproval($outage->masterDataError() !== null && $row['gl_ready'] === false && $row['vendor_ok'] === null && $row['gl_status'] === 'Unavailable',
    'The queue must report unknown status, not inactive, during an outage.');
$db->masterData->down = false;
checkApproval($decisions->approve($approver, 42, 1)['ok'] === true, 'Approval must work again once Sage Intacct answers.');

// 5. A second decision on the same invoice is refused as stale and writes no second log row.
$result = $decisions->approve($approver, 1, 1);
checkApproval(!$result['ok'] && $result['code'] === 'stale' && approvedLogs($db, 1, 1) === 1, 'A repeated approval must be stale with only one log row.');

// 6. Every bill is in the queue for every level 1 approver, including the one who submitted it, and that approver may decide it.
submitted($db, $submitter, 6, 50.00, $carol);
checkApproval(in_array(6, array_column($queue->listForLevel(1), 'id'), true), 'A submitted invoice must be in the queue for everyone with the level 1 flag.');
submitted($db, $submitter, 60, 50.00, $carol);
$result = $decisions->approve($carol, 60, 1);
checkApproval($result['ok'] && $db->status(60) === 'APPROVED', 'A submitter with the level 1 flag must be able to approve their own bill.');
$before = snapshot($db, 6);

// 7. Users without the level 1 flag are refused, admins included; a level 2 approver cannot act at level 1.
foreach ([$normal, $admin, $approverTwo] as $outsider) {
    $result = $decisions->approve($outsider, 6, 1);
    checkApproval(!$result['ok'] && $result['code'] === 'forbidden' && snapshot($db, 6) === $before, $outsider['username'] . ' must not approve at level 1.');
}
checkApproval($decisions->approve($approver, 6, 3)['code'] === 'invalid', 'An unknown approval level must be refused.');

// 8. The queue shows one row per invoice with the submitter from the SUBMITTED log and a line summary, even for a bill nobody submitted.
$db->addInvoice(7, 300.00, $bob);
$db->addInvoice(8, 300.00, $bob);
$db->addInvoice(9, 300.00, $bob);
$db->addInvoice(10, 300.00, null);
$rows = array_column($queue->listForLevel(1), null, 'id');
checkApproval(count(array_keys(array_column($queue->listForLevel(1), 'id'), 7)) === 1, 'An invoice must appear once in the queue.');
checkApproval(isset($rows[7], $rows[8], $rows[9], $rows[10]) && $rows[7]['submitted_by'] === 'bob' && $rows[10]['submitted_by'] === null
    && $rows[7]['total_amount'] === '300.00' && $rows[7]['required_levels'] === 1 && $rows[7]['line_count'] === 2,
    'The queue must show the submitter from the log, the totals and the line summary, and include bills nobody submitted.');

// 8b. A bill with no required approval levels is not shown in the queue, even when its status is PENDING_APPROVAL.
$db->addInvoice(70, 300.00, $bob);
$db->execute('UPDATE INVOICES SET REQUIRED_APPROVAL_LEVELS = NULL WHERE INVOICE_ID = 70');
checkApproval(!in_array(70, array_column($queue->listForLevel(1), 'id'), true), 'A bill with no required approval levels must not be in the level 1 queue.');

// 9. Bulk approve runs one transaction per invoice and reports each result.
submitted($db, $submitter, 11, 120.00, $bob);
submitted($db, $submitter, 12, 120.00, $bob, [null]);
submitted($db, $submitter, 13, 900.00, $bob);
$result = $decisions->approveMany($approver, [11, 12, 13, 12, 0], 1);
checkApproval(!$result['ok'] && $result['code'] === 'bulk_partial' && count($result['results']) === 3 && count($result['warnings']) === 3
    && $result['message'] === 'Approved 2 of 3 selected invoices; 1 could not be approved.', 'Bulk approve must report each invoice once.');
checkApproval($db->status(11) === 'APPROVED' && $db->status(12) === 'PENDING_APPROVAL' && $db->status(13) === 'PARTIALLY_APPROVED',
    'Bulk approve must approve the valid invoices and leave the failing one untouched.');
checkApproval($result['warnings'][1] === 'INV-12: not approved. Fix the GL coding before approving invoice INV-12. Line 1: Missing GL account.',
    'A bulk failure must name the invoice and the reason.');
checkApproval($decisions->approveMany($approver, [], 1)['code'] === 'none_selected', 'Bulk approve without a selection must be refused.');

echo "{$approvalChecks} level 1 decision and queue checks passed (SQLite adapter; Oracle not exercised).\n";
