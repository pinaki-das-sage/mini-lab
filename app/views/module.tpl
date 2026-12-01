{*
Purpose: Provides a reusable Smarty starter page for the four team modules.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}
<p class="eyebrow">{$team|escape}</p>
<h1>{$heading|escape}</h1><p>{$description|escape}</p>
<div class="callout"><strong>First exercise:</strong> {$exercise|escape}</div>
{/block}
