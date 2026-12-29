<?php
/**
 * Purpose: Entry point for Bill approvals (?view=all|waiting|detail|level1|level2) and its POST actions, including level 1 and 2 decisions.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
require_once dirname(__DIR__, 2) . '/app/approvals/ApprovalAccess.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/ApprovalInvoiceReader.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/ApprovalQueueReader.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/ApprovalDecisionService.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/ApprovalSubmitService.php';

function approvalsFail(array $user, int $status, string $message): void
{
    http_response_code($status);
    intelliFlowRender('error.tpl', ['user' => $user, 'title' => 'Approvals', 'message' => $message]);
    exit;
}

/** Opens an invoice's detail page. The id is kept in the session so it stays out of the URL. */
function approvalsOpenDetail(int $invoiceId, ?array $flash = null): void
{
    $_SESSION['approvals_detail_id'] = $invoiceId;
    if ($flash !== null) {
        $_SESSION['approvals_flash'] = $flash;
    }
    header('Location: ' . intelliFlowUrl('/approvals/index.php?view=detail'));
    exit;
}

/** Approval screens and decisions need Approvals: Read plus the level flag, or the admin role. */
function approvalsCanUseLevel(array $user, int $level): bool
{
    return intelliFlowCan($user, 'approvals', 'read') && ApprovalAccess::hasLevelFlag($user, $level);
}

/** Levels (1 and or 2) the user may decide. Empty for everyone else. */
function approvalsUserLevels(array $user): array
{
    return array_values(array_filter([1, 2], fn (int $level) => approvalsCanUseLevel($user, $level)));
}

$user = intelliFlowRequireUser();

try {
    $db = intelliFlowDatabase();
    $approvalLevels = approvalsUserLevels($user);

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!intelliFlowValidCsrf($_POST['csrf'] ?? null)) {
            approvalsFail($user, 403, 'Invalid request. Reload the page and try again.');
        }
        $action = $_POST['action'] ?? '';
        $invoiceId = filter_var($_POST['invoice_id'] ?? null, FILTER_VALIDATE_INT);
        $invoiceId = $invoiceId === false ? 0 : $invoiceId;

        if ($action === 'open_detail') {
            approvalsOpenDetail($invoiceId);
        }
        if ($action === 'submit_bill' || $action === 'resubmit_bill') {
            $submitter = new ApprovalSubmitService($db);
            try {
                $result = $action === 'resubmit_bill' ? $submitter->resubmit($user, $invoiceId) : $submitter->submit($user, $invoiceId);
                $flash = ['ok' => $result['ok'], 'message' => $result['message']];
            } catch (ApprovalConfigurationException $error) {
                $flash = ['ok' => false, 'message' => $error->getMessage()];
            }
            $_SESSION['approvals_flash'] = $flash;
            header('Location: ' . intelliFlowUrl('/approvals/index.php?view=all'));
            exit;
        }
        if (preg_match('/^level([12])_(approve|reject)$/', $action, $match) === 1) {
            $level = (int) $match[1];
            $decisions = new ApprovalDecisionService($db);
            if ($match[2] === 'approve') {
                $result = $decisions->approve($user, $invoiceId, $level);
            } else {
                $reason = is_string($_POST['reason'] ?? null) ? $_POST['reason'] : '';
                $result = $decisions->reject($user, $invoiceId, $level, $reason);
            }
            approvalsOpenDetail($invoiceId, $result);
        }
        approvalsFail($user, 400, 'Unknown action.');
    }

    $flash = $_SESSION['approvals_flash'] ?? null;
    unset($_SESSION['approvals_flash']);
    $approverOnly = $approvalLevels !== [] && ($user['role'] ?? '') !== 'admin';
    $view = $_GET['view'] ?? ($approverOnly ? 'waiting' : 'all');
    $reader = new ApprovalInvoiceReader($db);

    if ($view === 'all' || $view === 'waiting') {
        if ($view === 'waiting' && ($user['role'] ?? '') !== 'admin' && $approvalLevels === []) {
            approvalsFail($user, 403, 'Waiting approvals are for approvers only.');
        }
        if (!intelliFlowCan($user, 'invoices', 'read')) {
            approvalsFail($user, 403, 'You do not have permission to view invoices.');
        }
        $statuses = $view === 'all'
            ? ['EXTRACTED', 'PENDING_APPROVAL', 'PARTIALLY_APPROVED', 'APPROVED', 'REJECTED']
            : ['PENDING_APPROVAL', 'PARTIALLY_APPROVED'];
        $search = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
        $status = is_string($_GET['status'] ?? null) && in_array($_GET['status'], $statuses, true) ? $_GET['status'] : '';
        // A level 1 approver only waits on submitted bills; a level 2 approver only on partially approved ones.
        if ($view === 'waiting' && ($user['role'] ?? '') !== 'admin' && $approvalLevels === [1]) {
            $statuses = ['PENDING_APPROVAL'];
            $status = 'PENDING_APPROVAL';
        } elseif ($view === 'waiting' && ($user['role'] ?? '') !== 'admin' && $approvalLevels === [2]) {
            $statuses = ['PARTIALLY_APPROVED'];
            $status = 'PARTIALLY_APPROVED';
        }
        $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT);
        $perPage = filter_var($_GET['per_page'] ?? ApprovalInvoiceReader::PAGE_SIZES[0], FILTER_VALIDATE_INT);
        $result = $view === 'all'
            ? $reader->pageAll($search, $status, $page === false ? 1 : $page, $perPage === false ? 0 : $perPage)
            : $reader->pageWaiting($search, $status, $page === false ? 1 : $page, $perPage === false ? 0 : $perPage);

        $link = static fn (int $number): string => intelliFlowUrl('/approvals/index.php?' . http_build_query([
            'view' => $view, 'q' => $search, 'status' => $status, 'per_page' => $result['per_page'], 'page' => $number,
        ]));
        $numbers = array_values(array_unique(array_filter(
            [1, $result['page'] - 2, $result['page'] - 1, $result['page'], $result['page'] + 1, $result['page'] + 2, $result['pages']],
            static fn (int $n): bool => $n >= 1 && $n <= $result['pages']
        )));
        sort($numbers);
        $pageLinks = [];
        foreach ($numbers as $index => $number) {
            if ($index > 0 && $number - $numbers[$index - 1] > 1) {
                $pageLinks[] = ['gap' => true];
            }
            $pageLinks[] = ['gap' => false, 'number' => $number, 'url' => $link($number), 'current' => $number === $result['page']];
        }

        intelliFlowRender($view === 'all' ? 'approvals/all_bills.tpl' : 'approvals/waiting.tpl', [
            'user' => $user,
            'title' => $view === 'all' ? 'All bills' : 'Waiting approvals',
            'invoices' => $result['rows'],
            'pager' => $result + [
                'links' => $pageLinks,
                'prev_url' => $result['page'] > 1 ? $link($result['page'] - 1) : null,
                'next_url' => $result['page'] < $result['pages'] ? $link($result['page'] + 1) : null,
            ],
            'filters' => ['q' => $search, 'status' => $status, 'view' => $view],
            'status_options' => array_combine($statuses, array_map([ApprovalInvoiceReader::class, 'statusLabel'], $statuses)),
            'page_sizes' => ApprovalInvoiceReader::PAGE_SIZES,
            'can_submit' => intelliFlowCan($user, 'invoices', 'update'),
            'can_send_bill' => intelliFlowCan($user, 'invoices', 'create'),
            'approval_levels' => $approvalLevels,
            'master_data_error' => $reader->masterDataError(),
            'flash' => $flash,
        ]);
        exit;
    }

    if ($view === 'detail') {
        $invoiceId = filter_var($_GET['id'] ?? $_SESSION['approvals_detail_id'] ?? null, FILTER_VALIDATE_INT);
        $detail = $invoiceId === false ? [] : $reader->detail($invoiceId);
        if ($detail === []) {
            approvalsFail($user, 404, 'Invoice not found.');
        }
        if (!ApprovalAccess::canViewInvoice($user)) {
            approvalsFail($user, 403, 'You do not have permission to view invoices.');
        }
        $invoice = $detail['invoice'];
        // Decision form: level 1 for a bill waiting at level 1, level 2 for one level 1 has approved.
        $decideLevel = null;
        if ($invoice['status'] === 'PENDING_APPROVAL' && $invoice['current_level'] === 0 && approvalsCanUseLevel($user, 1)) {
            $decideLevel = 1;
        } elseif ($invoice['status'] === 'PARTIALLY_APPROVED' && $invoice['current_level'] === 1 && approvalsCanUseLevel($user, 2)) {
            $decideLevel = 2;
        }
        intelliFlowRender('approvals/invoice.tpl', [
            'user' => $user,
            'title' => 'Invoice ' . $invoice['invoice_number'],
            'detail' => $detail,
            'decide_level' => $decideLevel,
            'approval_levels' => $approvalLevels,
            'flash' => $flash,
        ]);
        exit;
    }

    if ($view === 'level1' || $view === 'level2') {
        $level = $view === 'level1' ? 1 : 2;
        if (!in_array($level, $approvalLevels, true)) {
            approvalsFail($user, 403, 'You do not have access to level ' . $level . ' approvals.');
        }
        $queueReader = new ApprovalQueueReader($db);
        $queueInvoices = $queueReader->listForLevel($level);
        intelliFlowRender('approvals/queue.tpl', [
            'user' => $user,
            'title' => 'Awaiting level ' . $level,
            'sections' => [['level' => $level, 'invoices' => $queueInvoices]],
            'active_view' => $view,
            'approval_levels' => $approvalLevels,
            'master_data_error' => $queueReader->masterDataError(),
            'flash' => $flash,
        ]);
        exit;
    }

    approvalsFail($user, 404, 'Page not found.');
} catch (Throwable $error) {
    error_log('Approvals request failed: ' . $error->getMessage());
    approvalsFail($user, 500, 'Something went wrong. Please try again, and contact support if it continues.');
}
