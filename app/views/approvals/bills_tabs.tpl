{*
Purpose: Tab bar shared by the two Bill approvals sections.
Variables: $active_view ('all' or 'waiting').
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{$levels = $approval_levels|default:[]}
{* Approvers (non-admin with a level) work only from their level queues. *}
{$approver_only = $levels|count > 0 && $user.role != 'admin'}
<nav class="tabs" aria-label="Bill approvals sections">
  {if !$approver_only}
  <a class="tabs__link{if $active_view === 'all'} tabs__link--active{/if}" href="{$base_path|escape}/approvals/index.php?view=all"{if $active_view === 'all'} aria-current="page"{/if}>All bills</a>
  <a class="tabs__link{if $active_view === 'waiting'} tabs__link--active{/if}" href="{$base_path|escape}/approvals/index.php?view=waiting"{if $active_view === 'waiting'} aria-current="page"{/if}>Waiting approvals</a>
  {/if}
  {foreach [1, 2] as $level}{if in_array($level, $levels, true)}
  {$tab = 'level'|cat:$level}
  <a class="tabs__link{if $active_view === $tab} tabs__link--active{/if}" href="{$base_path|escape}/approvals/index.php?view={$tab|escape}"{if $active_view === $tab} aria-current="page"{/if}>Awaiting level {$level|escape}</a>
  {/if}{/foreach}
</nav>
