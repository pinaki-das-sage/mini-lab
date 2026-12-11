{*
Purpose: My invoices screen: the signed-in user's own invoices with status text and submit or resubmit actions.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}
<div class="page-heading"><div><p class="eyebrow">Approvals</p><h1>My invoices</h1></div>{if !empty($approval_levels)}<div class="form-actions">{foreach $approval_levels as $level}<a class="button button--secondary" href="{$base_path|escape}/approvals/index.php?view=level{$level|escape:'url'}">Level {$level|escape} approvals</a>{/foreach}</div>{/if}</div>
{include file='approvals/flash.tpl'}
<div class="card table-wrap"><table>
  <thead><tr><th>Invoice</th><th>Vendor</th><th>Total</th><th>Status</th><th>Actions</th></tr></thead>
  <tbody>
  {foreach $invoices as $invoice}
    <tr>
      <td><form method="post" action="{$base_path|escape}/approvals/index.php"><input type="hidden" name="csrf" value="{$csrf|escape}"><input type="hidden" name="action" value="open_detail"><input type="hidden" name="invoice_id" value="{$invoice.id|escape}"><button type="submit" class="link-button link-button--text">{$invoice.invoice_number|escape}</button></form></td>
      <td>{$invoice.vendor_name|escape}</td>
      <td>{$invoice.total_amount|escape} {$invoice.currency_code|escape}</td>
      <td>{$invoice.status_text|escape}</td>
      <td>
        {if $invoice.can_submit || $invoice.can_resubmit}
        <form method="post" action="{$base_path|escape}/approvals/index.php">
          <input type="hidden" name="csrf" value="{$csrf|escape}">
          <input type="hidden" name="action" value="{if $invoice.can_submit}submit{else}resubmit{/if}">
          <input type="hidden" name="invoice_id" value="{$invoice.id|escape}">
          <button class="button button--small" type="submit">{if $invoice.can_submit}Submit{else}Resubmit{/if}</button>
        </form>
        {/if}
      </td>
    </tr>
  {foreachelse}
    <tr><td colspan="5">You have no invoices.</td></tr>
  {/foreach}
  </tbody>
</table></div>
{/block}
