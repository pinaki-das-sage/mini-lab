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
<div class="card">
  {include file='approvals/bills_filters.tpl' search_hint='Invoice, vendor, status or date'}
  <div class="table-wrap"><table>
    <thead><tr><th>Invoice</th><th>Vendor</th><th>Invoice date</th><th>Total</th><th>Currency</th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    {foreach $invoices as $invoice}
      <tr>
        <td>{$invoice.invoice_number|escape}<br><span class="hint">ID {$invoice.id|escape}</span></td>
        <td>{$invoice.vendor_name|escape}</td>
        <td>{$invoice.invoice_date|default:''|escape}</td>
        <td>{$invoice.total_amount|escape}</td>
        <td>{$invoice.currency_code|escape}</td>
        <td>{$invoice.status_label|escape}</td>
        <td class="bill-actions">
          <a class="button button--small button--secondary" href="{$base_path|escape}/approvals/index.php?view=detail&amp;id={$invoice.id|escape:'url'}">View</a>
          {if ($invoice.status === 'EXTRACTED' || $invoice.status === 'REJECTED') && $can_submit}
          <a class="button button--small button--secondary" href="{$base_path|escape}/ingestion/index.php?view=edit&amp;invoice_id={$invoice.id|escape:'url'}">Edit</a>
          {/if}
          {if $invoice.status === 'EXTRACTED' && $can_submit}
          <form method="post" action="{$base_path|escape}/approvals/index.php">
            <input type="hidden" name="csrf" value="{$csrf|escape}">
            <input type="hidden" name="action" value="submit">
            <input type="hidden" name="invoice_id" value="{$invoice.id|escape}">
            <button class="button button--small" type="submit">Submit</button>
          </form>
          {/if}
        </td>
      </tr>
    {foreachelse}
      <tr><td colspan="7">No bills found.</td></tr>
    {/foreach}
    </tbody>
  </table></div>
  {include file='approvals/bills_pager.tpl'}
</div>
{/block}
{block name='scripts'}<script src="{$base_path|escape}/assets/js/bill-approvals.js" defer></script>{/block}
