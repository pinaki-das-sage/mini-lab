<?php
/**
 * Purpose: Provides Team 3's starter page for invoice coding, approval, and audit-trail work.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

intelliFlowRenderPageStart('Approvals');
?>
<p class="eyebrow">Team 3</p>
<h1>Approval and GL Coding</h1>
<p>Approval history is an audit record, not an optional UI feature. Status and audit log updates must commit together.</p>
<div class="callout">
    <strong>First exercise:</strong> Implement one guarded transition from <code>PENDING_APPROVAL</code> to <code>APPROVED</code> using <code>beginTransaction()</code>, an audit insert, and <code>commit()</code>.
</div>
<?php intelliFlowRenderPageEnd(); ?>
