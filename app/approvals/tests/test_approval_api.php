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
$service = new ApprovalService($db, $db->masterData);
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
[$status, $reply] = callApprovalsApi($service, $readOnly, 'GET', 'approvals/invoices');
checkApproval($status === 200 && is_array($reply['invoices']) && count($reply['invoices']) > 0, 'GET invoices must list every bill.');
checkApproval(callApprovalsApi($service, $readOnly, 'POST', 'approvals/invoices')[0] === 405, 'The invoices list must only accept GET.');

checkApproval(callApprovalsApi($service, $levelOne, 'POST', 'approvals/level1/approve/1', [], [], false)[0] === 403
    && $db->status(1) === 'PENDING_APPROVAL', 'A decision without a valid CSRF token must be refused.');
checkApproval(callApprovalsApi($service, $bothLevels, 'POST', 'approvals/level1/approve/5')[1]['status'] === 'PARTIALLY_APPROVED'
    && callApprovalsApi($service, $bothLevels, 'POST', 'approvals/level2/approve/5')[1]['status'] === 'APPROVED', 'A user holding both levels must approve at level 1, then at level 2.');
checkApproval(callApprovalsApi($service, $levelOne, 'GET', 'approvals/level1/approve/1')[0] === 405, 'Level 1 decisions must only accept POST.');
[$status, $reply] = callApprovalsApi($service, $readOnly, 'POST', 'approvals/level1/approve/1');
checkApproval($status === 200 && $reply['status'] === 'APPROVED' && is_int($reply['approvalLogId'])
    && array_keys($reply) === ['invoiceId', 'status', 'approvalLogId'], 'The approval-level flag alone must approve a one-level invoice and return the contract fields.');
checkApproval(callApprovalsApi($service, $levelOne, 'POST', 'approvals/level1/approve/1')[0] === 409, 'A repeated decision must be reported as a conflict.');

[$status, $reply] = callApprovalsApi($service, $levelOne, 'POST', 'approvals/level1/approve/2');
checkApproval($status === 200 && $reply['status'] === 'PARTIALLY_APPROVED' && $db->status(2) === 'PARTIALLY_APPROVED',
    'Level 1 approval of a two-level invoice must leave it partially approved.');
checkApproval(callApprovalsApi($service, $levelOne, 'POST', 'approvals/level1/approve/2')[0] === 409,
    'A level 1 approver must be refused once the invoice has moved to level 2.');

[$status, $reply] = callApprovalsApi($service, $levelOne, 'POST', 'approvals/level1/reject/3', [], ['comment' => ' ']);
checkApproval($status === 422 && $reply['errors'] === ['A reason is required to reject an invoice.'], 'Level 1 reject without a reason must be invalid.');
checkApproval(callApprovalsApi($service, $levelOne, 'POST', 'approvals/level1/reject/3', [], ['comment' => ['x']])[0] === 422, 'A non-text comment must be invalid.');
[$status, $reply] = callApprovalsApi($service, $levelOne, 'POST', 'approvals/level1/reject/3', [], ['comment' => 'Duplicate bill']);
checkApproval($status === 200 && $reply['status'] === 'REJECTED' && $db->status(3) === 'REJECTED', 'Level 1 reject with a reason must reject the invoice.');

checkApproval(callApprovalsApi($service, $levelTwo, 'POST', 'approvals/level1/approve/1')[0] === 409,
    'A level 1 approve of an invoice not waiting at level 1 must be a conflict.');
checkApproval(callApprovalsApi($service, $levelTwo, 'POST', 'approvals/level2/approve/4')[1]['status'] === 'APPROVED',
    'The level 2 approver must complete a partially approved invoice.');
checkApproval(callApprovalsApi($service, $levelOne, 'POST', 'approvals/level1/approve/999')[0] === 404, 'An unknown invoice must be not found.');
checkApproval(callApprovalsApi($service, $levelOne, 'GET', 'approvals/unknown')[0] === 404, 'An unknown approvals path must be not found.');

// Testing endpoints: reads, submit, and level 2 routes.
$submitter = approvalUser(40, 'submitter', []);
$submitter['permissions']['invoices'] = ['read' => true, 'update' => true];
$stranger = approvalUser(41, 'stranger', []);
$stranger['permissions']['invoices'] = ['read' => true, 'update' => true];
$db->addUser($submitter);
$db->addUser($stranger);
$db->addInvoice(6, 600.00, $submitter, 'EXTRACTED');
$db->addInvoice(7, 300.00, $submitter, 'EXTRACTED');

[$status, $reply] = callApprovalsApi($service, $submitter, 'GET', 'approvals/invoices/1');
checkApproval(callApprovalsApi($service, $submitter, 'GET', 'approvals/invoices/999')[0] === 404, 'An unknown invoice detail must be not found.');
[$status, $reply] = callApprovalsApi($service, $levelTwo, 'GET', 'approvals/invoices/1');
checkApproval($status === 200 && $reply['invoice']['id'] === 1 && $reply['invoice']['status'] === 'APPROVED' && is_array($reply['lines']),
    'GET invoice must return the header, status and GL lines for a level flag holder.');
checkApproval(callApprovalsApi($service, $levelTwo, 'GET', 'approvals/invoices/1/logs')[1]['invoiceId'] === 1, 'GET logs must return the invoice submissions.');

[$status, $reply] = callApprovalsApi($service, $submitter, 'POST', 'approvals/invoices/submit/6');
checkApproval($status === 200 && $reply['status'] === 'PENDING_APPROVAL' && $reply['requiredLevels'] === 2 && $db->status(6) === 'PENDING_APPROVAL',
    'Submit of a 600 invoice must move it to PENDING_APPROVAL with two levels.');
checkApproval(callApprovalsApi($service, $stranger, 'POST', 'approvals/invoices/submit/7')[0] === 403, 'Only the creator may submit an invoice.');
checkApproval(callApprovalsApi($service, $submitter, 'POST', 'approvals/invoices/submit/6')[0] === 409, 'Submitting an invoice twice must be a conflict.');

checkApproval(callApprovalsApi($service, $levelOne, 'POST', 'approvals/level2/approve/2')[0] === 403, 'A level 1-only approver must not approve at level 2.');
checkApproval(callApprovalsApi($service, $levelTwo, 'POST', 'approvals/level2/approve/6')[0] === 409, 'Level 2 approve of an invoice not at level 2 must be a conflict.');
[$status, $reply] = callApprovalsApi($service, $levelTwo, 'POST', 'approvals/level2/approve/2');
checkApproval($status === 200 && $reply['status'] === 'APPROVED', 'Level 2 approve must finish a partially approved invoice.');
checkApproval(callApprovalsApi($service, $levelTwo, 'POST', 'approvals/level2/reject/2', [], ['comment' => ''])[0] === 409, 'Level 2 reject on an approved invoice must be a conflict.');
[$status, $reply] = callApprovalsApi($service, $levelOne, 'POST', 'approvals/level1/approve/6');
checkApproval($status === 200 && $reply['status'] === 'PARTIALLY_APPROVED', 'Level 1 approve must move a two-level invoice to PARTIALLY_APPROVED.');
[$status, $reply] = callApprovalsApi($service, $levelTwo, 'POST', 'approvals/level2/reject/6', [], ['comment' => 'Wrong vendor']);
checkApproval($status === 200 && $reply['status'] === 'REJECTED' && $db->status(6) === 'REJECTED', 'Level 2 reject with a reason must reject the invoice.');

echo "{$approvalChecks} approval API checks passed (SQLite adapter; Oracle not exercised).\n";
