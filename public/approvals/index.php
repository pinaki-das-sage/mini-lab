<?php
/**
 * Purpose: Entry point for the Approvals screens (?view=my|detail|level1|level2) and their POST actions.
 *
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
require_once dirname(__DIR__, 2) . '/app/approvals/ApprovalAccess.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/ApprovalSubmitService.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/ApprovalInvoiceReader.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/GlCodingService.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/ApprovalQueueReader.php';
require_once dirname(__DIR__, 2) . '/app/approvals/services/ApprovalDecisionService.php';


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

/** Approval screens and decisions need Approvals: Read plus the stored level flag, or the admin role. */
function approvalsCanUseLevel(array $user, int $level): bool
{
    return intelliFlowCan($user, 'approvals', 'read') && ApprovalAccess::hasLevelFlag($user, $level);
}

/** Levels (1 and or 2) the user may decide, from the stored level flags. Empty for everyone else. */
function approvalsUserLevels(array $user): array
{
    return array_values(array_filter([1, 2], fn (int $level) => approvalsCanUseLevel($user, $level)));
}

/** Users with Approvals: Read land on the Approvals home (two cards); everyone else lands on My invoices. */
function approvalsDefaultView(array $user): string
{
    return intelliFlowCan($user, 'approvals', 'read') ? 'home' : 'my';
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
        if ($action === 'open_detail') {
            approvalsOpenDetail($invoiceId);
        }
        if ($action === 'save_gl') {
            $selection = is_array($_POST['gl'] ?? null) ? $_POST['gl'] : [];
            approvalsOpenDetail($invoiceId, (new GlCodingService($db))->save($user, $invoiceId, $selection));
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
    }

    $flash = $_SESSION['approvals_flash'] ?? null;
    unset($_SESSION['approvals_flash']);
    $view = $_GET['view'] ?? approvalsDefaultView($user);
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
            'approval_levels' => approvalsUserLevels($user),
        ]);
        exit;
    }

    if ($view === 'detail') {
        $invoiceId = filter_var($_SESSION['approvals_detail_id'] ?? null, FILTER_VALIDATE_INT);
        $detail = $invoiceId === false ? [] : $reader->detail($invoiceId);
        if ($detail === []) {
            approvalsFail($user, 404, 'Invoice not found.');
        }
        $invoice = $detail['invoice'];
        if (!ApprovalAccess::canViewInvoice($user, $invoice['created_by'])) {
            approvalsFail($user, 403, 'You cannot open this invoice.');
        }
        $canEditGl = $invoice['created_by'] === $user['id'] && GlCodingService::isEditable($invoice['status']);
        // Decision buttons: level 1 for an invoice waiting at level 1, level 2 for one level 1 has approved.
        $decideLevel = null;
        if (!$invoice['is_legacy'] && $invoice['created_by'] !== (int) $user['id']) {
            if ($invoice['status'] === 'PENDING_APPROVAL' && $invoice['current_level'] === 0 && approvalsCanUseLevel($user, 1)) {
                $decideLevel = 1;
            } elseif ($invoice['status'] === 'PARTIALLY_APPROVED' && $invoice['current_level'] === 1 && approvalsCanUseLevel($user, 2)) {
                $decideLevel = 2;
            }
        }
        intelliFlowRender('approvals/invoice.tpl', [
            'user' => $user,
            'title' => 'Invoice ' . $invoice['invoice_number'],
            'detail' => $detail,
            'can_edit_gl' => $canEditGl,
            'gl_accounts' => $canEditGl ? (new GlCodingService($db))->activeAccounts() : [],
            'flash' => $flash,
            'decide_level' => $decideLevel,
        ]);
        exit;
    }

    if ($view === 'home') {
        if (!intelliFlowCan($user, 'approvals', 'read')) {
            approvalsFail($user, 403, 'You do not have access to approvals.');
        }
        intelliFlowRender('approvals/home.tpl', [
            'user' => $user,
            'title' => 'Approvals',
            'flash' => $flash,
            'approval_levels' => approvalsUserLevels($user),
        ]);
        exit;
    }

    if ($view === 'waiting' || $view === 'level1' || $view === 'level2') {
        // view=level1 or view=level2 shows only that level, and only if the user holds its flag. view=waiting shows every level the user holds.
        $levels = approvalsUserLevels($user);
        if ($view !== 'waiting') {
            $requested = $view === 'level1' ? 1 : 2;
            $levels = in_array($requested, $levels, true) ? [$requested] : [];
        }
        if ($levels === []) {
            approvalsFail($user, 403, 'You do not have access to waiting approvals.');
        }
        $queue = new ApprovalQueueReader($db);
        $sections = [];
        foreach ($levels as $level) {
            $sections[] = ['level' => $level, 'invoices' => $queue->listForLevel($level, (int) $user['id'])];
        }
        intelliFlowRender('approvals/waiting.tpl', [
            'user' => $user,
            'title' => 'Waiting approvals',
            'sections' => $sections,
            'flash' => $flash,
        ]);
        exit;
    }


    approvalsFail($user, 404, 'Page not found.');
} catch (Throwable $error) {
    error_log('Approvals request failed: ' . $error->getMessage());
    approvalsFail($user, 500, 'Something went wrong. Please try again, and contact support if it continues.');
}
