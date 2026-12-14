<?php
/**
 * Purpose: Entry point for Bill approvals (?view=all|waiting|detail|level1|level2) and its POST actions.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
require_once dirname(__DIR__, 2) . '/app/approvals/ApprovalAccess.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/ApprovalSubmitService.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/ApprovalInvoiceReader.php';

function approvalsFail(array $user, int $status, string $message): void
{
    http_response_code($status);
    intelliFlowRender('error.tpl', ['user' => $user, 'title' => 'Approvals', 'message' => $message]);
    exit;
}

function approvalsRedirect(string $query, array $flash): void
{
    $_SESSION['approvals_flash'] = $flash;
    header('Location: ' . intelliFlowUrl('/approvals/index.php?' . $query));
    exit;
}

$user = intelliFlowRequireUser();

try {
    $db = intelliFlowDatabase();

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        if (!intelliFlowValidCsrf($_POST['csrf'] ?? null)) {
            approvalsFail($user, 403, 'Invalid request. Reload the page and try again.');
        }
        $action = $_POST['action'] ?? '';
        $invoiceId = filter_var($_POST['invoice_id'] ?? null, FILTER_VALIDATE_INT);
        $invoiceId = $invoiceId === false ? 0 : $invoiceId;

        if ($action === 'submit' || $action === 'resubmit') {
            $service = new ApprovalSubmitService($db);
            try {
                $result = $action === 'submit' ? $service->submit($user, $invoiceId) : $service->resubmit($user, $invoiceId);
            } catch (ApprovalConfigurationException $error) {
                error_log($error->getMessage());
                $result = ['ok' => false, 'message' => $error->getMessage()];
            }
            approvalsRedirect('view=all', $result);
        }
        approvalsFail($user, 400, 'Unknown action.');
    }

    $flash = $_SESSION['approvals_flash'] ?? null;
    unset($_SESSION['approvals_flash']);
    $view = $_GET['view'] ?? 'all';
    $reader = new ApprovalInvoiceReader($db);

    if ($view === 'all' || $view === 'waiting') {
        if (!intelliFlowCan($user, 'invoices', 'read')) {
            approvalsFail($user, 403, 'You do not have permission to view invoices.');
        }
        $statuses = $view === 'all'
            ? ['EXTRACTED', 'PENDING_APPROVAL', 'PARTIALLY_APPROVED', 'APPROVED', 'REJECTED']
            : ['PENDING_APPROVAL', 'PARTIALLY_APPROVED', 'APPROVED', 'REJECTED'];
        $search = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
        $status = is_string($_GET['status'] ?? null) && in_array($_GET['status'], $statuses, true) ? $_GET['status'] : '';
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
            'flash' => $flash,
        ]);
        exit;
    }

    if ($view === 'detail') {
        $invoiceId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        $detail = $invoiceId === false ? [] : $reader->detail($invoiceId);
        if ($detail === []) {
            approvalsFail($user, 404, 'Invoice not found.');
        }
        if (!ApprovalAccess::canViewInvoice($user)) {
            approvalsFail($user, 403, 'You do not have permission to view invoices.');
        }
        intelliFlowRender('approvals/invoice.tpl', [
            'user' => $user,
            'title' => 'Invoice ' . $detail['invoice']['invoice_number'],
            'detail' => $detail,
            'flash' => $flash,
        ]);
        exit;
    }

    // Dev B: replace this stub with the level 1 and level 2 queue screens.
    if ($view === 'level1' || $view === 'level2') {
        approvalsFail($user, 501, 'The ' . ($view === 'level1' ? 'level 1' : 'level 2') . ' approval screen is not available yet.');
    }

    approvalsFail($user, 404, 'Page not found.');
} catch (Throwable $error) {
    error_log('Approvals request failed: ' . $error->getMessage());
    approvalsFail($user, 500, 'Something went wrong. Please try again, and contact support if it continues.');
}
