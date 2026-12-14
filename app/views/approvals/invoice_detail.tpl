{*
Purpose: Shared invoice detail partial: header, lines with GL accounts and history grouped by submission. Callers check access first.
Variables: $detail (from approvalInvoiceDetail), $buttons (optional HTML with the caller's own action forms).
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{assign var='inv' value=$detail.invoice}
<section class="card invoice-detail">
  <h2>Invoice {$inv.invoice_number|escape}</h2>
  <p><strong>{$inv.status_label|escape}</strong></p>
  {if !empty($inv.rejection)}<div class="notice notice--error">Rejected at level {$inv.rejection.level|escape}: {$inv.rejection.reason|escape}</div>{/if}
  <dl class="detail-grid">
    <div><dt>Vendor</dt><dd>{$inv.vendor_name|escape}</dd></div>
    <div><dt>Uploaded by</dt><dd>{$inv.created_by_name|default:'—'|escape}</dd></div>
    <div><dt>Invoice date</dt><dd>{$inv.invoice_date|default:''|escape}</dd></div>
    <div><dt>Due date</dt><dd>{$inv.due_date|default:''|escape}</dd></div>
    <div><dt>Currency</dt><dd>{$inv.currency_code|escape}</dd></div>
    <div><dt>Subtotal</dt><dd>{$inv.subtotal_amount|escape}</dd></div>
    <div><dt>Tax</dt><dd>{$inv.tax_amount|escape}</dd></div>
    <div><dt>Total</dt><dd>{$inv.total_amount|escape}</dd></div>
    <div><dt>Required levels</dt><dd>{$inv.required_levels|default:'Not set'|escape}</dd></div>
    <div><dt>Approved levels</dt><dd>{$inv.current_level|escape}</dd></div>
  </dl>

  <h3>Lines</h3>
  <div class="table-wrap"><table>
    <thead><tr><th>Line</th><th>Description</th><th>Amount</th><th>GL account</th></tr></thead>
    <tbody>
    {foreach $detail.lines as $line}
      <tr>
        <td>{$line.line_number|escape}</td>
        <td>{$line.description|escape}</td>
        <td>{$line.amount|escape}</td>
        <td>{if $line.gl_account_id === null}Not coded{elseif $line.gl_account_number === null}Unknown account{else}{$line.gl_account_number|escape} {$line.gl_account_name|escape}{if $line.gl_active === false} (inactive){/if}{/if}</td>
      </tr>
    {foreachelse}
      <tr><td colspan="4">This invoice has no lines.</td></tr>
    {/foreach}
    </tbody>
  </table></div>

  <h3>History</h3>
  {foreach $detail.submissions as $submission}
    <details{if $submission.expanded} open{/if}>
      <summary>{if $submission.number === null}Earlier history{else}Submission {$submission.number|escape}{/if}</summary>
      <div class="table-wrap"><table>
        <thead><tr><th>When</th><th>Action</th><th>Level</th><th>By</th><th>Comments</th></tr></thead>
        <tbody>
        {foreach $submission.entries as $entry}
          <tr><td>{$entry.at|escape}</td><td>{$entry.action|escape}</td><td>{$entry.level|escape}</td><td>{$entry.by|escape}</td><td>{$entry.comments|default:''|escape}</td></tr>
        {/foreach}
        </tbody>
      </table></div>
    </details>
  {foreachelse}
    <p>No history yet.</p>
  {/foreach}

  {if !empty($buttons)}<div class="form-actions">{$buttons nofilter}</div>{/if}
</section>
