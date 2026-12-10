<?php
/**
 * Purpose: Entry point for the Approvals screens (?view=my|detail|level1|level2) and their POST actions.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
require_once dirname(__DIR__, 2) . '/app/approvals/ApprovalAccess.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/ApprovalSubmitService.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/ApprovalInvoiceReader.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/GlCodingService.php';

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
            approvalsRedirect('view=my', $result);
        }
        if ($action === 'save_gl') {
            $selection = is_array($_POST['gl'] ?? null) ? $_POST['gl'] : [];
            approvalsRedirect('view=detail&id=' . $invoiceId, (new GlCodingService($db))->save($user, $invoiceId, $selection));
        }
        approvalsFail($user, 400, 'Unknown action.');
    }

    $flash = $_SESSION['approvals_flash'] ?? null;
    unset($_SESSION['approvals_flash']);
    $view = $_GET['view'] ?? 'my';
    $reader = new ApprovalInvoiceReader($db);

    if ($view === 'my') {
        if (!intelliFlowCan($user, 'invoices', 'read')) {
            approvalsFail($user, 403, 'You do not have permission to view invoices.');
        }
        intelliFlowRender('approvals/my_invoices.tpl', [
            'user' => $user,
            'title' => 'My invoices',
            'invoices' => $reader->listForOwner($user['id']),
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
        $invoice = $detail['invoice'];
        if (!ApprovalAccess::canViewInvoice($user, $invoice['created_by'])) {
            approvalsFail($user, 403, 'You cannot open this invoice.');
        }
        $canEditGl = $invoice['created_by'] === $user['id'] && GlCodingService::isEditable($invoice['status']);
        intelliFlowRender('approvals/invoice.tpl', [
            'user' => $user,
            'title' => 'Invoice ' . $invoice['invoice_number'],
            'detail' => $detail,
            'can_edit_gl' => $canEditGl,
            'gl_accounts' => $canEditGl ? (new GlCodingService($db))->activeAccounts() : [],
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
