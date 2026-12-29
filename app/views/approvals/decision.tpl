{*
Purpose: Decision form for one invoice at one approval level: one comment box with Reject and Approve buttons. Callers check access first.
Approve is disabled while the vendor or any line has a missing, unknown, inactive or unverifiable account; the server refuses the approval too.
Vendor and GL account status come from Sage Intacct (detail.invoice.vendor_ok, detail.lines[].gl_active).
Variables: $level (1 or 2), $detail (from approvalInvoiceDetail). Styles live in invoice.tpl.
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{$glBad = 0}
{foreach $detail.lines as $l}{if $l.gl_account_id === null || $l.gl_account_number === null || $l.gl_active !== true}{$glBad = $glBad + 1}{/if}{/foreach}
{if $detail.lines|@count == 0}{$glBad = 1}{/if}
{if $detail.invoice.vendor_ok !== true}{$glBad = $glBad + 1}{/if}
<section class="rv-card rv-decision">
<h2>Your decision (level {$level|escape})</h2>
{if $glBad > 0}
<div style="background:#fff;border:1px solid #b42318;color:#b42318;border-radius:8px;padding:10px 12px;margin-bottom:12px;font-size:.92rem" role="alert">
<strong>Cannot approve yet: fix the vendor and GL coding first.</strong>
<ul style="margin:6px 0 0;padding-left:18px">
{if $detail.invoice.vendor_ok === false}<li>Vendor {$detail.invoice.vendor_name|escape}: {$detail.invoice.vendor_status|escape}</li>
{elseif $detail.invoice.vendor_ok === null}<li>Vendor status could not be checked in Sage Intacct</li>
{/if}
{foreach $detail.lines as $l}
{if $l.gl_account_id === null}<li>Line {$l.line_number|escape}: Missing GL account</li>
{elseif $l.gl_account_number === null}<li>Line {$l.line_number|escape}: Unknown GL account</li>
{elseif $l.gl_active === false}<li>Line {$l.line_number|escape}: GL account {$l.gl_account_number|escape} is {$l.gl_state|escape}</li>
{elseif $l.gl_active === null}<li>Line {$l.line_number|escape}: GL account status could not be checked in Sage Intacct</li>
{/if}
{foreachelse}
<li>This invoice has no lines</li>
{/foreach}
</ul>
<span style="display:block;margin-top:6px">Ask the submitter to correct it, or reject the invoice with a comment.</span>
</div>
{/if}
<form method="post" action="{$base_path|escape}/approvals/index.php">
<input type="hidden" name="csrf" value="{$csrf|escape}">
<input type="hidden" name="invoice_id" value="{$detail.invoice.id|escape}">
<label for="decision-comment">Decision comment</label>
<textarea id="decision-comment" name="reason" rows="3" maxlength="1000" placeholder="Add context for the submitter"></textarea>
<div class="rv-decision-actions">
<button class="rv-btn rv-btn--outline" type="submit" name="action" value="level{$level|escape}_reject">Reject</button>
<button class="rv-btn rv-btn--approve" type="submit" name="action" value="level{$level|escape}_approve"{if $glBad > 0} disabled style="opacity:.45;cursor:not-allowed"{/if}>Approve</button>
</div>
<p class="rv-decision-hint">A comment is required when rejecting.</p>
</form>
</section>
