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
        $isWrite = in_array($method, ['POST', 'PUT'], true);
        if ($isWrite && !$csrfValid) { return [403, ['error' => 'Invalid CSRF token.']]; }

        if ($path === 'approvals/queue') {
            if ($method !== 'GET') { return [405, ['error' => 'Method not allowed.']]; }
            $level = intelliFlowApprovalsApiLevel($query['level'] ?? null);
            return [200, ['level' => $level, 'invoices' => $service->queue($user, $level)]];
        }
        if ($path === 'approvals/invoices') {
            if ($method !== 'GET') { return [405, ['error' => 'Method not allowed.']]; }
            return [200, ['invoices' => $service->invoices($user)]];
        }
        if (preg_match('#^approvals/level1/(approve|reject)/([1-9][0-9]{0,11})$#D', $path, $match)) {
            if ($method !== 'POST') { return [405, ['error' => 'Method not allowed.']]; }
            return intelliFlowApprovalsDecide($service, $user, (int) $match[2], 1, $match[1] === 'approve' ? 'APPROVE' : 'REJECT', $readBody);
        }
        if (preg_match('#^approvals/level2/(approve|reject)/([1-9][0-9]{0,11})$#D', $path, $match)) {
            if ($method !== 'POST') { return [405, ['error' => 'Method not allowed.']]; }
            return intelliFlowApprovalsDecide($service, $user, (int) $match[2], 2, $match[1] === 'approve' ? 'APPROVE' : 'REJECT', $readBody);
        }
        if (preg_match('#^approvals/invoices/(logs|submit)/([1-9][0-9]{0,11})$#D', $path, $match)) {
            $invoiceId = (int) $match[2];
            if ($match[1] === 'submit') {
                return $method === 'POST' ? [200, $service->submitInvoice($user, $invoiceId)] : [405, ['error' => 'Method not allowed.']];
            }
            if ($method !== 'GET') { return [405, ['error' => 'Method not allowed.']]; }
            return [200, ['invoiceId' => $invoiceId, 'submissions' => $service->invoiceDetail($user, $invoiceId)['submissions']]];
        }
        if (preg_match('#^approvals/invoices/([1-9][0-9]{0,11})$#D', $path, $match)) {
            $invoiceId = (int) $match[1];
            return $method === 'GET' ? [200, $service->invoiceDetail($user, $invoiceId)] : [405, ['error' => 'Method not allowed.']];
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
    } catch (ApprovalUnavailableException $error) {
        return [503, ['error' => $error->getMessage()]];
    }
}

/**
 * Approves or rejects an invoice at the level the URL names. A 'comment' body field is required for REJECT.
 */
function intelliFlowApprovalsDecide(ApprovalService $service, array $user, int $invoiceId, int $requiredLevel, string $decision, callable $readBody): array
{
    $level = $service->waitingLevel($invoiceId);
    if ($level !== $requiredLevel) {
        return [409, ['error' => 'This invoice is not waiting for level ' . $requiredLevel . '.']];
    }
    if ($decision === 'APPROVE') {
        $result = $service->approve($invoiceId, $user, $level - 1);
    } else {
        $body = $readBody();
        $comment = $body['comment'] ?? '';
        if (!is_string($comment)) { throw new ApprovalValidationException('The comment must be text.'); }
        $result = $service->reject($invoiceId, $user, $level - 1, $comment);
    }
    return [200, ['invoiceId' => $result['invoiceId'], 'status' => $result['status'], 'approvalLogId' => $result['approvalLogId']]];
}



/** The level the caller is acting at: 1 or 2, from a query string. */
function intelliFlowApprovalsApiLevel($value): int
{
    if ($value === 1 || $value === '1') { return 1; }
    if ($value === 2 || $value === '2') { return 2; }
    throw new ApprovalValidationException('Provide the approval level: 1 or 2.');
}
