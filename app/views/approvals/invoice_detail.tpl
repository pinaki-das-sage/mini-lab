{*
Purpose: Shared invoice detail partial: a summary header with approval progress, grouped field cards, lines with GL accounts and history grouped by submission.
Callers check access first. Styles live in invoice.tpl.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{assign var='inv' value=$detail.invoice}
{$cur = $inv.current_level|default:0}
{$req = $inv.required_levels|default:1}
{$isApproved = ($inv.status == 'APPROVED')}

<section class="rv-head">
<div>
<h1>{$inv.invoice_number|escape}</h1>
<p class="rv-sub">{$inv.vendor_name|escape}{if $inv.vendor_ok === false} <span class="rv-gl rv-gl--bad">Vendor: {$inv.vendor_status|escape}</span>{/if}</p>
<p style="margin:10px 0 0"><span class="rv-badge rv-badge--{$inv.status|lower|replace:'_':'-'|escape}">{$inv.status_text|escape}</span></p>
{if $req > 0 && $inv.status != 'REJECTED'}
<ul class="rv-steps">
<li class="{if $isApproved || $cur >= 1}is-done{elseif $inv.status == 'PENDING_APPROVAL'}is-current{/if}">Level 1 approval</li>
{if $req == 2}<li class="{if $isApproved || $cur >= 2}is-done{elseif $inv.status == 'PARTIALLY_APPROVED'}is-current{/if}">Level 2 approval</li>{/if}
<li class="{if $isApproved}is-done{/if}">Approved</li>
</ul>
{/if}
</div>
<div class="rv-total"><small>Total</small><strong>{$inv.total_amount|escape}</strong><span>{$inv.currency_code|escape}</span></div>
</section>

<div class="rv-grid">
<section class="rv-card">
<h2>Invoice</h2>
<dl class="rv-fields">
<div><dt>Invoice number</dt><dd>{$inv.invoice_number|escape}</dd></div>
<div><dt>Invoice ID</dt><dd>{$inv.id|escape}</dd></div>
<div><dt>External reference</dt><dd{if empty($inv.external_reference)} class="is-empty"{/if}>{$inv.external_reference|default:'None'|escape}</dd></div>
<div><dt>Vendor</dt><dd>{$inv.vendor_name|escape}{if $inv.vendor_ok === false} <span class="rv-gl rv-gl--bad">{$inv.vendor_status|escape}</span>{elseif $inv.vendor_ok === null} <span class="rv-gl rv-gl--warn">Status unavailable</span>{/if}</dd></div>
<div><dt>Invoice date</dt><dd>{$inv.invoice_date|default:''|escape}</dd></div>
<div><dt>Due date</dt><dd{if empty($inv.due_date)} class="is-empty"{/if}>{$inv.due_date|default:'None'|escape}</dd></div>
<div><dt>Currency</dt><dd>{$inv.currency_code|escape}</dd></div>
</dl>
</section>

<section class="rv-card">
<h2>Amounts</h2>
<dl class="rv-fields">
<div><dt>Subtotal</dt><dd>{$inv.subtotal_amount|escape} {$inv.currency_code|escape}</dd></div>
<div><dt>Tax</dt><dd>{$inv.tax_amount|escape} {$inv.currency_code|escape}</dd></div>
<div class="rv-strong"><dt>Total</dt><dd>{$inv.total_amount|escape} {$inv.currency_code|escape}</dd></div>
</dl>
</section>

<section class="rv-card">
<h2>Approval</h2>
<dl class="rv-fields">
<div><dt>Status</dt><dd>{$inv.status|escape}</dd></div>
<div><dt>Submitted by</dt><dd{if empty($inv.submitted_by)} class="is-empty"{/if}>{$inv.submitted_by|default:'Not submitted'|escape}</dd></div>
<div><dt>Levels required</dt><dd{if empty($inv.required_levels)} class="is-empty"{/if}>{$inv.required_levels|default:'Not set'|escape}</dd></div>
<div><dt>Levels approved</dt><dd>{$cur|escape}</dd></div>
</dl>
</section>

<section class="rv-card">
<h2>Source and export</h2>
<dl class="rv-fields">
<div><dt>Source file</dt><dd{if empty($inv.source_filename)} class="is-empty"{/if}>{$inv.source_filename|default:'None'|escape}</dd></div>
<div><dt>Extraction confidence</dt><dd{if empty($inv.extraction_confidence)} class="is-empty"{/if}>{$inv.extraction_confidence|default:'n/a'|escape}</dd></div>
<div><dt>Created on</dt><dd{if empty($inv.created_at)} class="is-empty"{/if}>{$inv.created_at|default:'n/a'|escape}</dd></div>
<div><dt>Last updated</dt><dd{if empty($inv.updated_at)} class="is-empty"{/if}>{$inv.updated_at|default:'n/a'|escape}</dd></div>
<div><dt>Intacct bill ID</dt><dd{if empty($inv.intacct_bill_id)} class="is-empty"{/if}>{$inv.intacct_bill_id|default:'Not exported'|escape}</dd></div>
<div><dt>Exported at</dt><dd{if empty($inv.exported_at)} class="is-empty"{/if}>{$inv.exported_at|default:'Not exported'|escape}</dd></div>
</dl>
</section>
</div>

<section class="rv-card" style="margin-bottom:16px">
<h2>Lines</h2>
<div class="rv-table-wrap"><table class="rv-table">
<thead><tr><th>#</th><th>Description</th><th class="num">Amount</th><th>GL account</th></tr></thead>
<tbody>
{foreach $detail.lines as $line}
<tr>
<td>{$line.line_number|escape}</td>
<td>{$line.description|escape}</td>
<td class="num">{$line.amount|escape}</td>
<td>{if $line.gl_account_id === null}<span class="rv-gl rv-gl--bad">Not coded</span>{elseif $line.gl_account_number === null}<span class="rv-gl rv-gl--bad">Unknown account</span>{elseif $line.gl_active === false}<span class="rv-gl rv-gl--bad">{$line.gl_account_number|escape} {$line.gl_account_name|escape} ({$line.gl_state|escape})</span>{elseif $line.gl_active === null}<span class="rv-gl rv-gl--warn">{$line.gl_account_number|escape} {$line.gl_account_name|escape} (status unavailable)</span>{else}<span class="rv-gl">{$line.gl_account_number|escape} {$line.gl_account_name|escape}</span>{/if}</td>
</tr>
{foreachelse}
<tr><td colspan="4">This invoice has no lines.</td></tr>
{/foreach}
</tbody>
</table></div>
</section>

<section class="rv-card" style="margin-bottom:16px">
<h2>History</h2>
{foreach $detail.submissions as $submission}
<details{if $submission.expanded} open{/if}>
<summary>{if $submission.number === null}Earlier history{else}Submission {$submission.number|escape}{/if}</summary>
<div class="rv-table-wrap"><table class="rv-table">
<thead><tr><th>When</th><th>Action</th><th>Level</th><th>By</th><th>Comments</th></tr></thead>
<tbody>
{foreach $submission.entries as $entry}
<tr><td>{$entry.at|escape}</td><td>{$entry.action|escape}</td><td>{$entry.level|escape}</td><td>{$entry.by|escape}</td><td>{$entry.comments|default:''|escape}</td></tr>
{/foreach}
</tbody>
</table></div>
</details>
{foreachelse}
<p class="rv-sub">No history yet.</p>
{/foreach}
</section>
{if !empty($buttons)}<div class="form-actions" style="margin-bottom:16px">{$buttons nofilter}</div>{/if}
