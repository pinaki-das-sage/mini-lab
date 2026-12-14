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
        if ($path === 'approvals/level2') {
            if ($method !== 'GET') { return [405, ['error' => 'Method not allowed.']]; }
            return [200, ['level' => 2, 'invoices' => $service->queue($user, 2)]];
        }
        if (preg_match('#^approvals/level2/([1-9][0-9]{0,11})/(approve|reject)$#D', $path, $match)) {
            if ($method !== 'POST') { return [405, ['error' => 'Method not allowed.']]; }
            return intelliFlowApprovalsDecide($service, $user, (int) $match[1], 2, $match[2] === 'approve' ? 'APPROVE' : 'REJECT', $readBody);
        }
        if (preg_match('#^approvals/invoices/([1-9][0-9]{0,11})(?:/(decision|approve|reject|submit|logs|lines/gl-coding))?$#D', $path, $match)) {
            $invoiceId = (int) $match[1];
            $action = $match[2] ?? '';
            if ($action === '') {
                return $method === 'GET' ? [200, $service->invoiceDetail($user, $invoiceId)] : [405, ['error' => 'Method not allowed.']];
            }
            if ($action === 'logs') {
                if ($method !== 'GET') { return [405, ['error' => 'Method not allowed.']]; }
                return [200, ['invoiceId' => $invoiceId, 'submissions' => $service->invoiceDetail($user, $invoiceId)['submissions']]];
            }
            if ($action === 'lines/gl-coding') {
                if ($method !== 'PUT') { return [405, ['error' => 'Method not allowed.']]; }
                return [200, $service->saveGlCoding($user, $invoiceId, intelliFlowApprovalsGlSelection($readBody()))];
            }
            if ($method !== 'POST') { return [405, ['error' => 'Method not allowed.']]; }
            if ($action === 'submit') {
                return [200, $service->submitInvoice($user, $invoiceId)];
            }
            // Plain /decision, and /approve or /reject at level 1. The invoice's state picks the level.
            $decision = match ($action) {
                'approve' => 'APPROVE',
                'reject' => 'REJECT',
                default => null,
            };
            if ($decision === null) {
                $decision = $readBody()['decision'] ?? null;
            }
            return intelliFlowApprovalsDecide($service, $user, $invoiceId, $action === 'decision' ? null : 1, $decision, $readBody);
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

/**
 * Approves or rejects an invoice. $requiredLevel (1 or 2) is the level the URL names; null accepts whichever level is waiting.
 * A 'comment' body field is required for REJECT.
 */
function intelliFlowApprovalsDecide(ApprovalService $service, array $user, int $invoiceId, ?int $requiredLevel, ?string $decision, callable $readBody): array
{
    $level = $service->waitingLevel($invoiceId);
    if ($level === null || ($requiredLevel !== null && $level !== $requiredLevel)) {
        $wanted = $requiredLevel === null ? 'a decision' : 'level ' . $requiredLevel;
        return [409, ['error' => 'This invoice is not waiting for ' . $wanted . '.']];
    }
    if ($decision === 'APPROVE') {
        $result = $service->approve($invoiceId, $user, $level - 1);
    } elseif ($decision === 'REJECT') {
        $body = $readBody();
        $comment = $body['comment'] ?? '';
        if (!is_string($comment)) { throw new ApprovalValidationException('The comment must be text.'); }
        $result = $service->reject($invoiceId, $user, $level - 1, $comment);
    } else {
        throw new ApprovalValidationException('The decision must be APPROVE or REJECT.');
    }
    return [200, ['invoiceId' => $result['invoiceId'], 'status' => $result['status'], 'approvalLogId' => $result['approvalLogId']]];
}

/**
 * Turns a PUT body {"lines":[{"itemId":1,"glAccountId":5}]} into the line ID => account map GlCodingService expects.
 * A null glAccountId clears the line.
 */
function intelliFlowApprovalsGlSelection(array $body): array
{
    if (!isset($body['lines']) || !is_array($body['lines'])) {
        throw new ApprovalValidationException('Provide a lines array with itemId and glAccountId.');
    }
    $selection = [];
    foreach ($body['lines'] as $line) {
        if (!is_array($line) || !(is_int($line['itemId'] ?? null) || is_string($line['itemId'] ?? null))) {
            throw new ApprovalValidationException('Each line needs an itemId.');
        }
        $account = $line['glAccountId'] ?? null;
        $selection[$line['itemId']] = $account === null ? '' : $account;
    }
    return $selection;
}


/** The level the caller is acting at: 1 or 2, from a query string. */
function intelliFlowApprovalsApiLevel($value): int
{
    if ($value === 1 || $value === '1') { return 1; }
    if ($value === 2 || $value === '2') { return 2; }
    throw new ApprovalValidationException('Provide the approval level: 1 or 2.');
}
