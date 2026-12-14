{*
Purpose: Shows the one-time result message (and GL warnings) left by the last approvals action. Errors are red, successes green.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{if !empty($flash)}
<div class="notice {if $flash.ok}notice--success{else}notice--error{/if}" role="{if $flash.ok}status{else}alert{/if}" style="border-radius:10px;padding:12px 16px;margin:0 0 16px;font-weight:600;{if $flash.ok}background:#e3f5ec;color:#117a4a;border:1px solid #117a4a{else}background:#fde8e6;color:#b42318;border:1px solid #b42318{/if}">{$flash.message|escape}
{if !empty($flash.warnings)}<ul style="margin:6px 0 0;padding-left:20px;font-weight:400">{foreach $flash.warnings as $warning}<li>{$warning|escape}</li>{/foreach}</ul>{/if}
</div>
{/if}
