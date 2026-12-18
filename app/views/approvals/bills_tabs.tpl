{*
Purpose: Tab bar shared by the two Bill approvals sections.
Variables: $active_view ('all' or 'waiting').
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{* Bill lists need the invoices read permission (admins always have it). *}
{$can_view_bills = $user.role === 'admin' || (isset($user.permissions.invoices.read) && $user.permissions.invoices.read === true)}
<nav class="tabs" aria-label="Bill approvals sections">
  {if $can_view_bills}
  <a class="tabs__link{if $active_view === 'all'} tabs__link--active{/if}" href="{$base_path|escape}/approvals/index.php?view=all"{if $active_view === 'all'} aria-current="page"{/if}>All bills</a>
  {if $user.role === 'admin' || ($approval_levels|default:[]) !== []}
  <a class="tabs__link{if $active_view === 'waiting'} tabs__link--active{/if}" href="{$base_path|escape}/approvals/index.php?view=waiting"{if $active_view === 'waiting'} aria-current="page"{/if}>Waiting approvals</a>
  {/if}
  {/if}
</nav>
