{*
Purpose: Approvals home: two cards, All Bills (placeholder for now) and Waiting Approvals (opens the pending list for the user's levels).
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}
<div class="page-heading"><div><p class="eyebrow">Approvals</p><h1>Approvals</h1></div></div>
{include file='approvals/flash.tpl'}
<section class="card-grid" aria-label="Approvals">
  <article class="card"><h2>All Bills</h2><p>Every bill in the approval workflow.</p></article>
  <article class="card"><h2>Waiting Approvals</h2>
    {if $approval_levels}
      <p>Bills waiting for your level 1 or level 2 decision.</p>
      <a href="{$base_path|escape}/approvals/index.php?view={if count($approval_levels) == 1}level{$approval_levels[0]}{else}waiting{/if}">Open Waiting Approvals</a>
    {else}
      <p>You do not have an approval level, so there are no bills waiting for you.</p>
    {/if}
  </article>
</section>
{/block}
