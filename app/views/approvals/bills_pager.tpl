{*
Purpose: "Showing x to y of z" summary and page links for the Bill approvals lists.
Variables: $pager (from, to, total, page, pages, links, prev_url, next_url).
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
<div class="pager">
  <p class="pager__summary">{if $pager.total > 0}Showing {$pager.from|escape} to {$pager.to|escape} of {$pager.total|escape} bills{else}No bills{/if}</p>
  {if $pager.pages > 1}
  <nav class="pager__links" aria-label="Pages">
    {if $pager.prev_url}<a class="pager__link" href="{$pager.prev_url|escape}">Previous</a>{else}<span class="pager__link pager__link--disabled">Previous</span>{/if}
    {foreach $pager.links as $link}
      {if $link.gap}<span class="pager__gap">&hellip;</span>
      {elseif $link.current}<span class="pager__link pager__link--current" aria-current="page">{$link.number|escape}</span>
      {else}<a class="pager__link" href="{$link.url|escape}">{$link.number|escape}</a>{/if}
    {/foreach}
    {if $pager.next_url}<a class="pager__link" href="{$pager.next_url|escape}">Next</a>{else}<span class="pager__link pager__link--disabled">Next</span>{/if}
  </nav>
  {/if}
</div>
