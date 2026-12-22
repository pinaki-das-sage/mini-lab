{*
Purpose: Displays the learning dashboard using the shared Smarty layout.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}
<section class="hero"><p class="eyebrow">Graduate onboarding mini-project</p>
<h1>Invoice processing, built one clear step at a time.</h1>
<p>Explore the team modules, then build the workflow together.</p></section>
<section class="card-grid" aria-label="Team modules">
  {if $can_access_master_data}<article class="card"><h2>Master Data</h2><p>Vendors, GL accounts and mapping IDs.</p><a href="{$base_path|escape}/master_data/index.php">Open Master Data</a></article>{/if}
  <article class="card"><h2>Ingestion</h2><p>Secure file intake and AI-assisted extraction.</p><a href="{$base_path|escape}/ingestion/index.php">Open Ingestion</a></article>
  <article class="card"><h2>Approvals</h2><p>GL coding, decisions and audit history.</p><a href="{$base_path|escape}/approvals/index.php">Open Approvals</a></article>
  <article class="card"><h2>Dashboard</h2><p>Finance charts, bill activity and workflow status.</p><a href="{$base_path|escape}/export/index.php">Open Dashboard</a></article>
  <article class="card"><h2>Export</h2><p>Review bills ready for export.</p><a href="{$base_path|escape}/export/index.php?view=export">Open Export</a></article>
</section>
{/block}
