{*
Purpose: Approval invoice page: the shared detail partial, readable by every employee with invoices read.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}
<p><a href="{$base_path|escape}/approvals/index.php?view=all">&larr; All bills</a></p>
{include file='approvals/flash.tpl'}
{include file='approvals/invoice_detail.tpl' detail=$detail buttons=$buttons|default:''}
{/block}
