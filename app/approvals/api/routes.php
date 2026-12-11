<?php
/**
 * Purpose: Handles the approvals JSON API: the approval queue for a level and approve or reject decisions.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/services/ApprovalService.php';

/** Required levels are set at submit time from app/common/config/approvals.php, so decisions need no threshold. */
function intelliFlowApprovalService(): ApprovalService
{
    return new ApprovalService(intelliFlowDatabase());
}

/**
 * Routes an approvals/... API path and returns [HTTP status, JSON body].
 * The caller has already confirmed the user is signed in; $readBody returns the decoded JSON request body.
 */
function intelliFlowApprovalsApi(ApprovalService $service, string $method, string $path, array $query, array $user, bool $csrfValid, callable $readBody): array
{
    try {
        if ($path === 'approvals/queue') {
            if ($method !== 'GET') { return [405, ['error' => 'Method not allowed.']]; }
            $level = intelliFlowApprovalsApiLevel($query['level'] ?? null);
            return [200, ['level' => $level, 'invoices' => $service->queue($user, $level)]];
        }
        if (preg_match('#^approvals/invoices/([1-9][0-9]{0,11})/decision$#D', $path, $match)) {
            if ($method !== 'POST') { return [405, ['error' => 'Method not allowed.']]; }
            if (!$csrfValid) { return [403, ['error' => 'Invalid CSRF token.']]; }
            $body = $readBody();
            $comment = $body['comment'] ?? '';
            if (!is_string($comment)) { throw new ApprovalValidationException('The comment must be text.'); }
            $invoiceId = (int) $match[1];
            // The invoice's state picks the level; the service refuses users who do not hold that level's flag.
            $level = $service->waitingLevel($invoiceId);
            if ($level === null) {
                return [409, ['error' => 'This invoice is not waiting for a decision.']];
            }
            $decision = $body['decision'] ?? null;
            if ($decision === 'APPROVE') {
                $result = $service->approve($invoiceId, $user, $level - 1);
            } elseif ($decision === 'REJECT') {
                $result = $service->reject($invoiceId, $user, $level - 1, $comment);
            } else {
                throw new ApprovalValidationException('The decision must be APPROVE or REJECT.');
            }
            return [200, ['invoiceId' => $result['invoiceId'], 'status' => $result['status'], 'approvalLogId' => $result['approvalLogId']]];
        }
        return [404, ['error' => 'Endpoint not found.']];
    } catch (ApprovalValidationException $error) {
        return [422, ['error' => $error->getMessage(), 'errors' => $error->errors()]];
    } catch (ApprovalNotFoundException $error) {
        return [404, ['error' => $error->getMessage()]];
    } catch (ApprovalStaleException $error) {
        return [409, ['error' => $error->getMessage()]];
    } catch (ApprovalForbiddenException $error) {
        return [403, ['error' => $error->getMessage()]];
    }
}

/** The level the caller is acting at: 1 or 2, from a query string. */
function intelliFlowApprovalsApiLevel($value): int
{
    if ($value === 1 || $value === '1') { return 1; }
    if ($value === 2 || $value === '2') { return 2; }
    throw new ApprovalValidationException('Provide the approval level: 1 or 2.');
}
