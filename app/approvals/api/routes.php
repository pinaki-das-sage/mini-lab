<?php
/**
 * Purpose: Handles the approvals JSON API: the approval queue for a level and approve or reject decisions.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/services/ApprovalService.php';

/** Builds the service with the configured threshold, or the placeholder default when none is set. */
function intelliFlowApprovalService(): ApprovalService
{
    $threshold = trim(intelliFlowEnv('INTELLIFLOW_APPROVAL_THRESHOLD'));
    if ($threshold === '') { return new ApprovalService(intelliFlowDatabase()); }
    if (!is_numeric($threshold)) { throw new RuntimeException('INTELLIFLOW_APPROVAL_THRESHOLD must be a number.'); }
    return new ApprovalService(intelliFlowDatabase(), (float) $threshold);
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
            if (!intelliFlowCan($user, 'approvals', 'update')) {
                return [403, ['error' => 'You need Approvals: Update to approve or reject invoices.']];
            }
            $level = intelliFlowApprovalsUserLevel($user);
            if ($level === null) {
                return [403, ['error' => 'Your account needs exactly one approval level to approve or reject invoices.']];
            }
            $body = $readBody();
            $comment = $body['comment'] ?? '';
            if (!is_string($comment)) { throw new ApprovalValidationException('The comment must be text.'); }
            $invoiceId = (int) $match[1];
            $decision = $body['decision'] ?? null;
            if ($decision === 'APPROVE') {
                $result = $service->approve($invoiceId, $user, $level - 1);
            } elseif ($decision === 'REJECT') {
                $result = $service->reject($invoiceId, $user, $level - 1, $comment);
            } else {
                throw new ApprovalValidationException('The decision must be APPROVE or REJECT.');
            }
            // The database keeps PENDING_APPROVAL; the API reports a level 1 approval that still needs level 2 as partially approved.
            $status = $result['status'] === 'PENDING_APPROVAL' ? 'PARTIALLY_APPROVED' : $result['status'];
            return [200, ['invoiceId' => $result['invoiceId'], 'status' => $status, 'approvalLogId' => $result['approvalLogId']]];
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

/** A user holds at most one approval level, so decisions act at that level; null when the user holds none or both. */
function intelliFlowApprovalsUserLevel(array $user): ?int
{
    $levels = array_values(array_filter([1, 2], fn (int $level) => intelliFlowCanApproveAtLevel($user, $level)));
    return count($levels) === 1 ? $levels[0] : null;
}
