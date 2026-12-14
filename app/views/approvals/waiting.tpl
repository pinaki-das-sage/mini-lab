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
  <div class="table-wrap"><table>
    <thead><tr><th>Invoice</th><th>Vendor</th><th>Total</th><th>Required levels</th><th>Status</th><th>Submitted</th><th>Level 1</th><th>Level 2</th><th>Rejection</th><th>Actions</th></tr></thead>
    <tbody>
    {foreach $invoices as $invoice}
      <tr>
        <td>{$invoice.invoice_number|escape}</td>
        <td>{$invoice.vendor_name|escape}</td>
        <td>{$invoice.total_amount|escape} {$invoice.currency_code|escape}</td>
        <td>{$invoice.required_levels|default:'—'|escape}</td>
        <td>{$invoice.stage|escape}</td>
        <td>{if $invoice.submitted_by}{$invoice.submitted_by|escape}<br><span class="hint">{$invoice.submitted_at|escape}</span>{else}—{/if}</td>
        <td>{if $invoice.level1_by}{$invoice.level1_by|escape}<br><span class="hint">{$invoice.level1_at|escape}</span>{else}—{/if}</td>
        <td>{if $invoice.level2_by}{$invoice.level2_by|escape}<br><span class="hint">{$invoice.level2_at|escape}</span>{else}—{/if}</td>
        <td>{if $invoice.rejection}Level {$invoice.rejection.level|escape} by {$invoice.rejection.by|escape}<br><span class="hint">{$invoice.rejection.reason|escape}</span>{else}—{/if}</td>
        <td class="bill-actions">
          <a class="button button--small button--secondary" href="{$base_path|escape}/approvals/index.php?view=detail&amp;id={$invoice.id|escape:'url'}">View</a>
          {if ($invoice.status === 'PENDING_APPROVAL' || $invoice.status === 'REJECTED') && $can_submit}
          <a class="button button--small button--secondary" href="{$base_path|escape}/ingestion/index.php?view=edit&amp;invoice_id={$invoice.id|escape:'url'}">Edit</a>
          {/if}
          {include file='approvals/waiting_actions.tpl' invoice=$invoice}
        </td>
      </tr>
    {foreachelse}
      <tr><td colspan="10">No bills found.</td></tr>
    {/foreach}
    </tbody>
  </table></div>
  {include file='approvals/bills_pager.tpl'}
</div>
{/block}
{block name='scripts'}<script src="{$base_path|escape}/assets/js/bill-approvals.js" defer></script>{/block}
