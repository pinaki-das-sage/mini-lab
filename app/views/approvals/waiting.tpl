{*
Purpose: Bill approvals, Waiting approvals section: submitted, partially approved, approved and rejected bills with who acted.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}
<div class="page-heading"><div><p class="eyebrow">Bill approvals</p><h1>Waiting approvals</h1></div></div>
{include file='approvals/bills_tabs.tpl' active_view='waiting'}
{include file='approvals/flash.tpl'}
<div class="card">
  {include file='approvals/bills_filters.tpl' search_hint='Invoice, vendor, status or person'}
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
            <p class="bill-card__subtitle">Required levels: {$invoice.required_levels|default:'—'|escape}</p>
          </div>
          <span class="bill-card__status bill-card__status--{$invoice.status|lower|escape}">{$invoice.stage|escape}</span>
        </header>
        <dl class="bill-card__meta">
          <div><dt>Vendor</dt><dd>{$invoice.vendor_name|escape}</dd></div>
          <div><dt>Total</dt><dd class="bill-card__total">{$invoice.total_amount|escape} {$invoice.currency_code|escape}</dd></div>
          <div><dt>Level 1</dt><dd>{if $invoice.level1_by}{$invoice.level1_by|escape}<br><span class="hint">{$invoice.level1_at|escape}</span>{else}Yet to be approved{/if}</dd></div>
          <div><dt>Level 2</dt><dd>{if $invoice.level2_by}{$invoice.level2_by|escape}<br><span class="hint">{$invoice.level2_at|escape}</span>{elseif $invoice.required_levels == 1}Not required{else}Yet to be approved{/if}</dd></div>
        </dl>
        <footer class="bill-card__footer">
          <a class="bill-card__link" href="{$base_path|escape}/approvals/index.php?view=detail&amp;id={$invoice.id|escape:'url'}">View details</a>
          <div class="bill-card__buttons">
            {if $invoice.status === 'REJECTED' && $can_submit}
            <a class="button button--small button--secondary" href="{$base_path|escape}/ingestion/index.php?view=edit&amp;invoice_id={$invoice.id|escape:'url'}">Edit</a>
            {/if}
            {include file='approvals/waiting_actions.tpl' invoice=$invoice}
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
        <tr><th>Invoice</th><th>Vendor</th><th>Total</th><th>Stage</th><th>Submitted by</th><th>Level 1</th><th>Level 2</th><th>Actions</th></tr>
      </thead>
      <tbody>
        {foreach $invoices as $invoice}
          <tr class="bill-table__row--{$invoice.status|lower|escape}">
            <td><strong>{$invoice.invoice_number|escape}</strong><br><span class="hint">Bill ID {$invoice.id|escape}</span></td>
            <td>{$invoice.vendor_name|escape}</td>
            <td>{$invoice.total_amount|escape} {$invoice.currency_code|escape}</td>
            <td><span class="bill-card__status bill-card__status--{$invoice.status|lower|escape}">{$invoice.stage|escape}</span></td>
            <td>{if $invoice.submitted_by}{$invoice.submitted_by|escape}{if $invoice.submitted_at}<br><span class="hint">{$invoice.submitted_at|escape}</span>{/if}{else}not submitted yet{/if}</td>
            <td>{if $invoice.level1_by}{$invoice.level1_by|escape}<br><span class="hint">{$invoice.level1_at|escape}</span>{else}Yet to be approved{/if}</td>
            <td>{if $invoice.level2_by}{$invoice.level2_by|escape}<br><span class="hint">{$invoice.level2_at|escape}</span>{elseif $invoice.required_levels == 1}Not required{else}Yet to be approved{/if}</td>
            <td class="bill-table__actions">
              <a class="bill-card__link" href="{$base_path|escape}/approvals/index.php?view=detail&amp;id={$invoice.id|escape:'url'}">View details</a>
              {if $invoice.status === 'REJECTED' && $can_submit}
              <a class="button button--small button--secondary" href="{$base_path|escape}/ingestion/index.php?view=edit&amp;invoice_id={$invoice.id|escape:'url'}">Edit</a>
              {/if}
              {include file='approvals/waiting_actions.tpl' invoice=$invoice}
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
