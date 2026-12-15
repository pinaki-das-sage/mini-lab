{*
Purpose: Level approvals screen: one section per approval level the user holds, listing the invoices waiting for that level.
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}
<div class="page-heading"><div><p class="eyebrow">Bill approvals</p><h1>{$title|escape}</h1></div></div>
{include file='approvals/bills_tabs.tpl' active_view=$active_view}
{include file='approvals/flash.tpl'}
{foreach $sections as $section}
<h2>Awaiting level {$section.level|escape} Approvals</h2>
<div class="card table-wrap"><table>
  <thead><tr>
    <th>Invoice</th><th>Vendor</th><th>Total</th><th>Submitted by</th><th>Levels needed</th><th>GL coding</th>
    {if $section.level == 2}<th>Approved at level 1 by</th>{/if}
    <th>Waiting since</th><th>Review</th>
  </tr></thead>
  <tbody>
  {foreach $section.invoices as $invoice}
  <tr>
    <td>{$invoice.invoice_number|escape}<br><span class="hint">ID {$invoice.id|escape}</span></td>
    <td>{$invoice.vendor_name|escape}</td>
    <td>{$invoice.total_amount|escape} {$invoice.currency_code|escape}</td>
    <td>{$invoice.submitted_by|escape}</td>
    <td>{$invoice.required_levels|escape}</td>
    <td>{if $invoice.line_count == 0}No lines{elseif $invoice.gl_ready}Ready{else}{if $invoice.uncoded_lines > 0}{$invoice.uncoded_lines|escape} not coded{/if}{if $invoice.uncoded_lines > 0 && $invoice.inactive_lines > 0}, {/if}{if $invoice.inactive_lines > 0}{$invoice.inactive_lines|escape} inactive account{/if}{/if}</td>
    {if $section.level == 2}<td>{$invoice.level1_by|default:'Unknown'|escape}{if $invoice.level1_at} ({$invoice.level1_at|escape}){/if}</td>{/if}
    <td>{$invoice.waiting_since|escape}</td>
    <td><form method="post" action="{$base_path|escape}/approvals/index.php"><input type="hidden" name="csrf" value="{$csrf|escape}"><input type="hidden" name="action" value="open_detail"><input type="hidden" name="invoice_id" value="{$invoice.id|escape}"><button type="submit" class="button button--small button--secondary">Review</button></form></td>
  </tr>
  {foreachelse}
  <tr><td colspan="{if $section.level == 2}9{else}8{/if}">No invoices are waiting for level {$section.level|escape} approval.</td></tr>
  {/foreach}
  </tbody>
</table></div>
{/foreach}
{/block}
