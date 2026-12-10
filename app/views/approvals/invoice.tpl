{*
Purpose: Approval invoice page: shared detail partial plus the creator's GL coding form.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}
<p><a href="{$base_path|escape}/approvals/index.php?view=my">&larr; My invoices</a></p>
{include file='approvals/flash.tpl'}
{include file='approvals/invoice_detail.tpl' detail=$detail buttons=$buttons|default:''}
{if $can_edit_gl}{include file='approvals/gl_coding_form.tpl'}{/if}
{/block}
