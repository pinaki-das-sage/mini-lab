{*
Purpose: Tab bar shared by the two Bill approvals sections.
Variables: $active_view ('all' or 'waiting').
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
<nav class="tabs" aria-label="Bill approvals sections">
  <a class="tabs__link{if $active_view === 'all'} tabs__link--active{/if}" href="{$base_path|escape}/approvals/index.php?view=all"{if $active_view === 'all'} aria-current="page"{/if}>All bills</a>
  <a class="tabs__link{if $active_view === 'waiting'} tabs__link--active{/if}" href="{$base_path|escape}/approvals/index.php?view=waiting"{if $active_view === 'waiting'} aria-current="page"{/if}>Waiting approvals</a>
</nav>
