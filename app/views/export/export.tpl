{* Finance views share one feeder and chart consumer contract. *}
{extends file='layout.tpl'}
{block name='head'}<link rel="stylesheet" href="{$base_path|escape}/assets/export/export.css">{/block}
{block name='content'}
<div class="finance-dashboard finance-dashboard--{$dashboard_view|escape}" id="export-config" data-view="{$dashboard_view|escape}" data-feeder="{$feeder_config|escape}">
  <nav class="finance-tabs" aria-label="Finance dashboards">
    <a href="{$base_path|escape}/export/index.php?view=ap">Accounts Payable</a>
    <a href="{$base_path|escape}/export/index.php" {if $dashboard_view === 'overview'}aria-current="page"{/if}>Chart.js overview</a>
    <a href="{$base_path|escape}/export/index.php?view=echarts" {if $dashboard_view === 'echarts'}aria-current="page"{/if}>ECharts studio</a>
  </nav>
  <div class="finance-intro">
    <div>
      <p class="eyebrow">Finance workspace / {if $dashboard_view === 'overview'}At a glance{else}Vendor analytics{/if}</p>
      <h1>{if $dashboard_view === 'overview'}The spend overview.{else}Explore every vendor.{/if}</h1>
      <p>{if $dashboard_view === 'overview'}A simple picture of where your invoice value goes.{else}Detailed reports: zoom into rankings, explore allocation and inspect spend concentration.{/if}</p>
    </div>
    <span class="finance-badge">USD invoices &middot; Read only</span>
  </div>
  <noscript><p class="notice notice--error">Enable JavaScript to display vendor spend.</p></noscript>
  <section class="finance-filters" aria-label="Dashboard filters">
    <label for="vendor-filter">Vendor<select id="vendor-filter" disabled><option value="">All vendors</option></select></label>
    <label for="status-filter">Bill status
      <select id="status-filter"><option value="">All statuses</option>
        {foreach $invoice_statuses as $value => $label}<option value="{$value|escape}">{$label|escape}</option>{/foreach}
      </select>
    </label>
    <label class="chart-choice" for="chart-library">Chart library
      <select id="chart-library">{foreach $chart_libraries as $key => $label}<option value="{$key|escape}" {if $initial_library === $key}selected{/if}>{$label|escape}</option>{/foreach}</select>
    </label>
    <button type="button" id="refresh-data">Refresh data</button>
  </section>
  <p id="data-status" class="finance-status" role="status">Loading vendor spend...</p>
  <section class="finance-metrics" aria-label="Vendor spend overview">
    <article class="finance-metric"><p>Total invoice value</p><strong id="metric-total">&mdash;</strong><span>For the selected vendors</span></article>
    <article class="finance-metric"><p>Vendors</p><strong id="metric-vendors">&mdash;</strong><span>With USD invoices</span></article>
    <article class="finance-metric"><p>Average vendor spend</p><strong id="metric-average">&mdash;</strong><span>Per selected vendor</span></article>
    <article class="finance-metric"><p>Highest vendor spend</p><strong id="metric-highest">&mdash;</strong><span id="metric-highest-name">For the selected vendors</span></article>
  </section>
  <div class="finance-chart-grid">
    <section class="finance-panel finance-ranking" aria-labelledby="spend-title">
      <div class="finance-panel-heading"><div><p class="finance-kicker">01 / Ranking</p><h2 id="spend-title">Spend by vendor</h2><p>{if $dashboard_view === 'overview'}Top 5 vendors by invoice value{else}All selected vendors, highest value first{/if}</p></div></div>
      <div id="vendor-chart" class="finance-chart" data-chart="ranking" role="img" aria-label="Vendor ranking by USD invoice value. Exact values are available in the vendor breakdown." hidden></div>
      <p id="chart-status" class="finance-status" data-chart-status role="status">Waiting for vendor spend...</p>
    </section>
    <section class="finance-panel" aria-labelledby="share-title">
      <div class="finance-panel-heading"><div><p class="finance-kicker">02 / Allocation</p><h2 id="share-title">Where the value goes</h2><p>Top 5 vendors and all remaining vendors combined</p></div></div>
      <div class="finance-chart" data-chart="allocation" role="img" aria-label="Share of invoice value by vendor. Exact values are available in the vendor breakdown." hidden></div>
      <p class="finance-status" data-chart-status role="status">Waiting for vendor spend...</p>
    </section>
    {if $dashboard_view !== 'overview'}
    <section class="finance-panel finance-concentration" aria-labelledby="concentration-title">
      <div class="finance-panel-heading"><div><p class="finance-kicker">03 / Concentration</p><h2 id="concentration-title">How concentrated is your spend?</h2><p>Cumulative share across vendors ranked by value. The horizontal axis is vendor rank, not time.</p></div></div>
      <div class="finance-chart" data-chart="concentration" role="img" aria-label="Cumulative percentage of invoice value across ranked vendors. Percentages are listed in the vendor breakdown." hidden></div>
      <p class="finance-status" data-chart-status role="status">Waiting for vendor spend...</p>
    </section>
    {/if}
  </div>
  {if $dashboard_view === 'overview'}<details class="finance-panel finance-table"><summary>View exact vendor values</summary>{else}<section class="finance-panel finance-table" aria-labelledby="data-heading"><div class="finance-panel-heading"><div><h2 id="data-heading">Vendor breakdown</h2><p>All selected vendors, ordered by spend</p></div></div>{/if}
    <div class="table-wrap"><table>
      <caption class="sr-only">Invoice totals, share and cumulative share by vendor in USD</caption>
      <thead><tr><th scope="col">Vendor</th><th scope="col">Vendor ID</th><th scope="col">Invoice value</th><th scope="col">Share</th><th scope="col">Cumulative share</th></tr></thead>
      <tbody id="vendor-spend-rows"><tr><td colspan="5">Loading vendor spend...</td></tr></tbody>
    </table></div>
  {if $dashboard_view === 'overview'}</details>{else}</section>{/if}
  <p class="finance-footnote">Totals include only USD invoices in the selected status. These views do not export invoices.</p>
</div>
{/block}
{block name='scripts'}
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/echarts@5.6.0/dist/echarts.min.js"></script>
<script type="module" src="{$base_path|escape}/assets/export/export.js"></script>
{/block}
