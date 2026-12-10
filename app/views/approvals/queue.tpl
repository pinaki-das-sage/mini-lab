{*
Purpose: Shows the invoices waiting for the approver's level with approve and reject actions.
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='head'}<link rel="stylesheet" href="{$base_path|escape}/assets/approvals/approvals.css">{/block}
{block name='content'}
<section id="approval-app" data-api="{$base_path|escape}/api/index.php" data-detail="{$base_path|escape}/approvals/index.php?view=detail&amp;id=" data-csrf="{$csrf|escape}" data-level="{$level|escape}" data-can-decide="{if $can_decide}1{else}0{/if}">
  <div class="page-heading"><div><p class="eyebrow">Approvals</p><h1>Level {$level|escape} approvals</h1><p>Invoices waiting for your level {$level|escape} decision. A reason is required to reject.</p></div><button id="refresh-queue" class="button button--secondary" type="button">Refresh</button></div>
  <div id="approval-message" class="notice" role="status" hidden></div>
  <div class="card table-wrap"><table><thead><tr><th>Invoice</th><th>Vendor</th><th>Invoice date</th><th>Due date</th><th>Total</th><th>Approval</th><th>Submitted by</th><th>Actions</th></tr></thead><tbody id="approval-rows"><tr><td colspan="8">Loading invoices…</td></tr></tbody></table></div>
  <dialog id="reject-dialog" class="card" aria-labelledby="reject-title">
    <form id="reject-form" class="form-stack">
      <h2 id="reject-title">Reject invoice <span id="reject-invoice"></span></h2>
      <label>Reason<textarea name="reason" required maxlength="1000" rows="4"></textarea></label>
      <div class="form-actions"><button class="button button--danger" type="submit">Reject invoice</button><button id="cancel-reject" class="button button--secondary" type="button">Cancel</button></div>
    </form>
  </dialog>
</section>
{/block}
{block name='scripts'}<script src="{$base_path|escape}/assets/approvals/queue.js" defer></script>{/block}
