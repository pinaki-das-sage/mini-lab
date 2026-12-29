{*
Purpose: Bill approvals, All bills section: every bill, shared by all employees, with search, status filter, paging and submit.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}
<div class="page-heading"><div><p class="eyebrow">Bill approvals</p><h1>All bills</h1></div></div>
{include file='approvals/bills_tabs.tpl' active_view='all'}
{include file='approvals/flash.tpl'}
{include file='approvals/master_data_notice.tpl'}
<div class="card">
  {include file='approvals/bills_filters.tpl' search_hint='Invoice, vendor, status or date'}
  <div class="view-toggle" role="group" aria-label="Bill layout" data-bill-view-toggle data-bill-view-default="list">
    <button type="button" class="view-toggle__button" data-bill-view="cards" aria-pressed="false">Cards</button>
    <button type="button" class="view-toggle__button view-toggle__button--active" data-bill-view="list" aria-pressed="true">List</button>
  </div>
  <div class="bill-cards" data-bill-view-panel="cards" hidden>
    {foreach $invoices as $invoice}
      <article class="bill-card bill-card--{$invoice.status|lower|escape}">
        <header class="bill-card__header">
          <div>
            <h2 class="bill-card__title">{$invoice.invoice_number|escape}</h2>
            <p class="bill-card__subtitle">Bill ID {$invoice.id|escape}</p>
            <p class="bill-card__subtitle">Submitted by {if $invoice.submitted_by}{$invoice.submitted_by|escape}{if $invoice.submitted_at} · {$invoice.submitted_at|escape}{/if}{else}not submitted yet{/if}</p>
            {if $invoice.rejection_reason !== null}<p class="bill-card__subtitle">Rejected by {$invoice.rejected_by|escape}: {$invoice.rejection_reason|escape}</p>{/if}
          </div>
          <span class="bill-card__status bill-card__status--{$invoice.status|lower|escape}">{$invoice.status_label|escape}</span>
        </header>
        <dl class="bill-card__meta">
          <div><dt>Vendor</dt><dd>{$invoice.vendor_name|escape}{if $invoice.vendor_ok === false} <span class="bill-vendor--bad">({$invoice.vendor_status|escape})</span>{/if}</dd></div>
          <div><dt>Invoice date</dt><dd>{$invoice.invoice_date|default:'—'|escape}</dd></div>
          <div><dt>Total</dt><dd class="bill-card__total">{$invoice.total_amount|escape} {$invoice.currency_code|escape}</dd></div>
          <div><dt>GL account</dt><dd{if $invoice.gl_status} class="bill-card__gl--{$invoice.gl_status|lower|escape}"{/if}>{$invoice.gl_status|default:'—'|escape}</dd></div>
        </dl>
        <footer class="bill-card__footer">
          <a class="bill-card__link" href="{$base_path|escape}/approvals/index.php?view=detail&amp;id={$invoice.id|escape:'url'}">View details</a>
          <div class="bill-card__buttons">
            {if $invoice.upload_id !== null && ($invoice.status === 'EXTRACTED' || $invoice.status === 'REJECTED') && $can_submit}
            <a class="button button--small button--secondary" href="{$base_path|escape}/ingestion/index.php?upload_id={$invoice.upload_id|escape:'url'}&amp;mode=edit">Edit</a>
            {/if}
            {if ($invoice.status === 'EXTRACTED' || $invoice.status === 'REJECTED') && $can_send_bill}
            <form method="post" action="{$base_path|escape}/approvals/index.php"><input type="hidden" name="csrf" value="{$csrf|escape}"><input type="hidden" name="action" value="{if $invoice.status === 'REJECTED'}resubmit_bill{else}submit_bill{/if}"><input type="hidden" name="invoice_id" value="{$invoice.id|escape}"><button type="submit" class="button button--small">{if $invoice.status === 'REJECTED'}Resubmit{else}Submit{/if}</button></form>
            {/if}
          </div>
        </footer>
      </article>
    {foreachelse}
      <p class="hint">No bills found.</p>
    {/foreach}
  </div>
  <div class="table-wrap" data-bill-view-panel="list">
    <table class="bill-table">
      <thead>
        <tr><th>Invoice</th><th>Vendor</th><th>Invoice date</th><th>Total</th><th>Status</th><th>Submitted by</th><th>GL account</th><th>Actions</th></tr>
      </thead>
      <tbody>
        {foreach $invoices as $invoice}
          <tr>
            <td><strong>{$invoice.invoice_number|escape}</strong><br><span class="hint">Bill ID {$invoice.id|escape}</span></td>
            <td>{$invoice.vendor_name|escape}{if $invoice.vendor_ok === false} <span class="bill-vendor--bad">({$invoice.vendor_status|escape})</span>{/if}</td>
            <td>{$invoice.invoice_date|default:'—'|escape}</td>
            <td>{$invoice.total_amount|escape} {$invoice.currency_code|escape}</td>
            <td><span class="bill-card__status bill-card__status--{$invoice.status|lower|escape}">{$invoice.status_label|escape}</span></td>
            <td>{if $invoice.submitted_by}{$invoice.submitted_by|escape}{if $invoice.submitted_at}<br><span class="hint">{$invoice.submitted_at|escape}</span>{/if}{else}not submitted yet{/if}{if $invoice.rejection_reason !== null}<br><span class="hint">Rejected by {$invoice.rejected_by|escape}: {$invoice.rejection_reason|escape}</span>{/if}</td>
            <td{if $invoice.gl_status} class="bill-card__gl--{$invoice.gl_status|lower|escape}"{/if}>{$invoice.gl_status|default:'—'|escape}</td>
            <td class="bill-table__actions">
              <a class="bill-card__link" href="{$base_path|escape}/approvals/index.php?view=detail&amp;id={$invoice.id|escape:'url'}">View details</a>
              {if $invoice.upload_id !== null && ($invoice.status === 'EXTRACTED' || $invoice.status === 'REJECTED') && $can_submit}
              <a class="button button--small button--secondary" href="{$base_path|escape}/ingestion/index.php?upload_id={$invoice.upload_id|escape:'url'}&amp;mode=edit">Edit</a>
              {/if}
              {if ($invoice.status === 'EXTRACTED' || $invoice.status === 'REJECTED') && $can_send_bill}
              <form method="post" action="{$base_path|escape}/approvals/index.php"><input type="hidden" name="csrf" value="{$csrf|escape}"><input type="hidden" name="action" value="{if $invoice.status === 'REJECTED'}resubmit_bill{else}submit_bill{/if}"><input type="hidden" name="invoice_id" value="{$invoice.id|escape}"><button type="submit" class="button button--small">{if $invoice.status === 'REJECTED'}Resubmit{else}Submit{/if}</button></form>
              {/if}
            </td>
          </tr>
        {foreachelse}
          <tr><td colspan="8" class="hint">No bills found.</td></tr>
        {/foreach}
      </tbody>
    </table>
  </div>
  {include file='approvals/bills_pager.tpl'}
</div>
{/block}
{block name='scripts'}<script src="{$base_path|escape}/assets/js/bill-approvals.js" defer></script>{/block}
