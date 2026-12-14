<?php
/**
 * Purpose: Exercises the approvals API routes (queue and decisions) with an isolated SQLite test adapter.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once __DIR__ . '/support/approval_test_support.php';
require_once dirname(__DIR__) . '/api/routes.php';

$db = new ApprovalTestDatabase();
$service = new ApprovalService($db);
$creator = approvalUser(10, 'creator', []);
$levelOne = approvalUser(20, 'level.one', [1]);
$otherOne = approvalUser(21, 'other.one', [1]);
$levelTwo = approvalUser(30, 'level.two', [2]);
$readOnly = approvalUser(25, 'read.only', [1]);
$readOnly['permissions']['approvals']['update'] = false;
$bothLevels = approvalUser(26, 'both.levels', [1, 2]);
foreach ([$creator, $levelOne, $otherOne, $levelTwo, $readOnly, $bothLevels] as $user) { $db->addUser($user); }

/** Calls the router the way public/api/index.php does, with a pre-decoded JSON body. */
function callApprovalsApi(ApprovalService $service, array $user, string $method, string $path, array $query = [], array $body = [], bool $csrfValid = true): array
{
    return intelliFlowApprovalsApi($service, $method, $path, $query, $user, $csrfValid, fn () => $body);
}

$db->addInvoice(1, 500.00, $creator);
$db->addInvoice(2, 1500.00, $creator);
$db->addInvoice(3, 1500.00, $creator);
$db->addInvoice(4, 1500.00, $creator);
$db->addInvoice(5, 1500.00, $creator);
$service->approve(4, $otherOne, 0);

[$status, $reply] = callApprovalsApi($service, $levelOne, 'GET', 'approvals/queue', ['level' => '1']);
checkApproval($status === 200 && $reply['level'] === 1 && array_column($reply['invoices'], 'invoiceId') === [1, 2, 3], 'GET queue must list the level 1 invoices.');
checkApproval(callApprovalsApi($service, $readOnly, 'GET', 'approvals/queue', ['level' => '1'])[0] === 200, 'Reading the queue must not need Approvals: Update.');
checkApproval(callApprovalsApi($service, $levelOne, 'GET', 'approvals/queue')[0] === 422, 'A queue request without a level must be invalid.');
checkApproval(callApprovalsApi($service, $levelOne, 'GET', 'approvals/queue', ['level' => '2'])[0] === 403, 'A level 1 approver must not read the level 2 queue.');
checkApproval(callApprovalsApi($service, $levelOne, 'POST', 'approvals/queue', ['level' => '1'])[0] === 405, 'The queue must only accept GET.');

$decision = 'approvals/invoices/1/decision';
checkApproval(callApprovalsApi($service, $levelOne, 'POST', $decision, [], ['decision' => 'APPROVE'], false)[0] === 403
    && $db->status(1) === 'PENDING_APPROVAL', 'A decision without a valid CSRF token must be refused.');
checkApproval(callApprovalsApi($service, $bothLevels, 'POST', 'approvals/invoices/5/decision', [], ['decision' => 'APPROVE'])[1]['status'] === 'PARTIALLY_APPROVED'
    && callApprovalsApi($service, $bothLevels, 'POST', 'approvals/invoices/5/decision', [], ['decision' => 'APPROVE'])[1]['status'] === 'APPROVED', 'A user holding both levels must approve at level 1, then at level 2.');
checkApproval(callApprovalsApi($service, $levelOne, 'GET', $decision)[0] === 405, 'Decisions must only accept POST.');
[$status, $reply] = callApprovalsApi($service, $readOnly, 'POST', $decision, [], ['decision' => 'APPROVE']);
checkApproval($status === 200 && $reply['status'] === 'APPROVED' && is_int($reply['approvalLogId'])
    && array_keys($reply) === ['invoiceId', 'status', 'approvalLogId'], 'The approval-level flag alone must approve a one-level invoice and return the contract fields.');
checkApproval(callApprovalsApi($service, $levelOne, 'POST', $decision, [], ['decision' => 'APPROVE'])[0] === 409, 'A repeated decision must be reported as a conflict.');

[$status, $reply] = callApprovalsApi($service, $levelOne, 'POST', 'approvals/invoices/2/decision', [], ['decision' => 'APPROVE']);
checkApproval($status === 200 && $reply['status'] === 'PARTIALLY_APPROVED' && $db->status(2) === 'PARTIALLY_APPROVED',
    'Level 1 approval of a two-level invoice must leave it partially approved.');
checkApproval(callApprovalsApi($service, $levelOne, 'POST', 'approvals/invoices/2/decision', [], ['decision' => 'APPROVE'])[0] === 403,
    'A level 1 approver must be refused once the invoice has moved to level 2.');

$decision = 'approvals/invoices/3/decision';
[$status, $reply] = callApprovalsApi($service, $levelOne, 'POST', $decision, [], ['decision' => 'REJECT', 'comment' => ' ']);
checkApproval($status === 422 && $reply['errors'] === ['A reason is required to reject an invoice.'], 'REJECT without a reason must be invalid.');
checkApproval(callApprovalsApi($service, $levelOne, 'POST', $decision, [], ['decision' => 'REJECT', 'comment' => ['x']])[0] === 422, 'A non-text comment must be invalid.');
checkApproval(callApprovalsApi($service, $levelOne, 'POST', $decision, [], ['decision' => 'MAYBE'])[0] === 422, 'An unknown decision must be invalid.');
[$status, $reply] = callApprovalsApi($service, $levelOne, 'POST', $decision, [], ['decision' => 'REJECT', 'comment' => 'Duplicate bill']);
checkApproval($status === 200 && $reply['status'] === 'REJECTED' && $db->status(3) === 'REJECTED', 'REJECT with a reason must reject the invoice.');

checkApproval(callApprovalsApi($service, $levelTwo, 'POST', 'approvals/invoices/1/decision', [], ['decision' => 'APPROVE'])[0] === 409,
    'A level 2 approver must not act on an invoice that is not waiting at level 2.');
checkApproval(callApprovalsApi($service, $levelTwo, 'POST', 'approvals/invoices/4/decision', [], ['decision' => 'APPROVE'])[1]['status'] === 'APPROVED',
    'The level 2 approver must complete a partially approved invoice.');
checkApproval(callApprovalsApi($service, $levelOne, 'POST', 'approvals/invoices/999/decision', [], ['decision' => 'APPROVE'])[0] === 404, 'An unknown invoice must be not found.');
checkApproval(callApprovalsApi($service, $levelOne, 'GET', 'approvals/unknown')[0] === 404, 'An unknown approvals path must be not found.');

echo "{$approvalChecks} approval API checks passed (SQLite adapter; Oracle not exercised).\n";
