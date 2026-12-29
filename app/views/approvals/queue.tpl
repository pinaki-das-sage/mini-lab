{*
Purpose: Level approvals screen: one section per approval level the user holds, listing the invoices waiting for that level.
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}
<div class="page-heading"><div><p class="eyebrow">Bill approvals</p><h1>{$title|escape}</h1></div></div>
{include file='approvals/bills_tabs.tpl' active_view=$active_view}
{include file='approvals/flash.tpl'}
{include file='approvals/master_data_notice.tpl'}
{foreach $sections as $section}
<h2>Awaiting level {$section.level|escape} Approvals</h2>
<div class="card">
  <div class="view-toggle" role="group" aria-label="Bill layout" data-bill-view-toggle>
    <button type="button" class="view-toggle__button view-toggle__button--active" data-bill-view="cards" aria-pressed="true">Cards</button>
    <button type="button" class="view-toggle__button" data-bill-view="list" aria-pressed="false">List</button>
  </div>
  <div class="bill-cards" data-bill-view-panel="cards">
  {foreach $section.invoices as $invoice}
    <article class="bill-card">
      <header class="bill-card__header">
        <div>
          <h2 class="bill-card__title">{$invoice.invoice_number|escape}</h2>
          <p class="bill-card__subtitle">Bill ID {$invoice.id|escape}</p>
          <p class="bill-card__subtitle">Submitted by {$invoice.submitted_by|escape}</p>
          <p class="bill-card__subtitle">Waiting since {$invoice.waiting_since|escape} · Levels needed {$invoice.required_levels|escape}</p>
        </div>
        <span class="bill-card__status bill-card__status--pending_approval">Awaiting level {$section.level|escape}</span>
      </header>
      <dl class="bill-card__meta">
        <div><dt>Vendor</dt><dd>{$invoice.vendor_name|escape}{if $invoice.vendor_ok === false} <span class="bill-vendor--bad">({$invoice.vendor_status|escape})</span>{/if}</dd></div>
        <div><dt>Total</dt><dd class="bill-card__total">{$invoice.total_amount|escape} {$invoice.currency_code|escape}</dd></div>
        {if $section.level == 2}<div><dt>Approved at level 1 by</dt><dd>{$invoice.level1_by|default:'Unknown'|escape}{if $invoice.level1_at} <span class="hint">({$invoice.level1_at|escape})</span>{/if}</dd></div>{/if}
        <div><dt>GL coding</dt><dd{if $invoice.line_count > 0 && $invoice.gl_status !== 'Unavailable'} class="bill-card__gl--{if $invoice.gl_ready}active{else}inactive{/if}"{/if}>{if $invoice.line_count == 0}—{elseif $invoice.gl_status === 'Unavailable'}Unavailable{elseif $invoice.gl_ready}Active{else}Inactive{/if}</dd></div>
      </dl>
      <footer class="bill-card__footer">
        <span class="hint">ID {$invoice.id|escape}</span>
        <div class="bill-card__buttons">
          <form method="post" action="{$base_path|escape}/approvals/index.php"><input type="hidden" name="csrf" value="{$csrf|escape}"><input type="hidden" name="action" value="open_detail"><input type="hidden" name="invoice_id" value="{$invoice.id|escape}"><button type="submit" class="button button--small button--secondary">Review</button></form>
        </div>
      </footer>
    </article>
  {foreachelse}
    <p class="hint">No invoices are waiting for level {$section.level|escape} approval.</p>
  {/foreach}
  </div>
  <div class="table-wrap" data-bill-view-panel="list" hidden>
    <table class="bill-table">
      <thead>
        <tr><th>Invoice</th><th>Vendor</th><th>Total</th><th>Submitted by</th><th>Waiting since</th>{if $section.level == 2}<th>Approved at level 1 by</th>{/if}<th>GL coding</th><th>Actions</th></tr>
      </thead>
      <tbody>
        {foreach $section.invoices as $invoice}
          <tr>
            <td><strong>{$invoice.invoice_number|escape}</strong><br><span class="hint">Bill ID {$invoice.id|escape}</span></td>
            <td>{$invoice.vendor_name|escape}{if $invoice.vendor_ok === false} <span class="bill-vendor--bad">({$invoice.vendor_status|escape})</span>{/if}</td>
            <td>{$invoice.total_amount|escape} {$invoice.currency_code|escape}</td>
            <td>{$invoice.submitted_by|escape}</td>
            <td>{$invoice.waiting_since|escape}<br><span class="hint">Levels needed {$invoice.required_levels|escape}</span></td>
            {if $section.level == 2}<td>{$invoice.level1_by|default:'Unknown'|escape}{if $invoice.level1_at} <span class="hint">({$invoice.level1_at|escape})</span>{/if}</td>{/if}
            <td{if $invoice.line_count > 0 && $invoice.gl_status !== 'Unavailable'} class="bill-card__gl--{if $invoice.gl_ready}active{else}inactive{/if}"{/if}>{if $invoice.line_count == 0}—{elseif $invoice.gl_status === 'Unavailable'}Unavailable{elseif $invoice.gl_ready}Active{else}Inactive{/if}</td>
            <td class="bill-table__actions">
              <form method="post" action="{$base_path|escape}/approvals/index.php"><input type="hidden" name="csrf" value="{$csrf|escape}"><input type="hidden" name="action" value="open_detail"><input type="hidden" name="invoice_id" value="{$invoice.id|escape}"><button type="submit" class="button button--small button--secondary">Review</button></form>
            </td>
          </tr>
        {foreachelse}
          <tr><td colspan="{if $section.level == 2}8{else}7{/if}" class="hint">No invoices are waiting for level {$section.level|escape} approval.</td></tr>
        {/foreach}
      </tbody>
    </table>
  </div>
</div>

{/foreach}
{/block}
{block name='scripts'}<script src="{$base_path|escape}/assets/js/bill-approvals.js" defer></script>{/block}
