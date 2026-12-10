{*
Purpose: Shows the one-time result message (and GL warnings) left by the last approvals action.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{if !empty($flash)}
<div class="notice {if $flash.ok}notice--success{else}notice--error{/if}" role="status">{$flash.message|escape}
  {if !empty($flash.warnings)}<ul>{foreach $flash.warnings as $warning}<li>{$warning|escape}</li>{/foreach}</ul>{/if}
</div>
{/if}
