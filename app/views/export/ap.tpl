{extends file='layout.tpl'}
{block name='head'}
  <link rel="stylesheet" href="{$base_path|escape}/assets/export/ap/dashboard.css">
{/block}
{block name='content'}
<div class="ap" id="ap-dashboard" data-api="{$base_path|escape}/api/index.php/export">
  <nav class="ap-nav" aria-label="Finance dashboards">
    <a aria-current="page" href="?view=ap">Accounts Payable</a>
    <a href="?view=overview">Spend overview</a>
    <a href="?view=echarts">Analytics studio</a>
  </nav>
  <header class="ap-heading ap-row">
    <div><h1>Accounts Payable</h1><p>Invoice activity, approvals and GL allocations</p></div>
    <div class="ap-actions">
      <button type="button" id="ap-refresh">Refresh</button>
      <button type="button" class="ap-primary" id="ap-csv" disabled>Download CSV</button>
    </div>
  </header>

  <form class="ap-panel ap-filters" id="ap-filters" aria-label="Report filters">
    <div class="ap-row"><h2>Report filters</h2>
      <div class="ap-actions" aria-label="Quick date ranges">
        <button type="button" data-days="30">Last 30 days</button>
        <button type="button" data-days="90">Last 90 days</button>
        <button type="button" data-days="ytd">Year to date</button>
        <button type="button" id="ap-clear">Clear all</button>
      </div>
    </div>
    <div class="ap-fields">
      <label class="ap-search">Search documents<input type="search" name="q" maxlength="100" placeholder="Invoice number, file, reference or vendor"></label>
      <label>From<input type="date" name="from" min="0001-01-01" max="9999-12-30"></label>
      <label>Through<input type="date" name="to" min="0001-01-01" max="9999-12-30"></label>
      <label><span id="ap-label-currency">Currency</span><select name="currency" aria-labelledby="ap-label-currency"><option value="">Default currency</option></select></label>
      <label><span id="ap-label-vendor">Vendor</span><select name="vendor" aria-labelledby="ap-label-vendor"><option value="">All vendors</option></select></label>
      <label><span id="ap-label-gl">GL account</span><select name="gl" aria-labelledby="ap-label-gl"><option value="">All accounts</option><option value="unassigned">Unassigned</option></select></label>
      <label><span id="ap-label-status">Invoice status</span><select name="status" aria-labelledby="ap-label-status"><option value="">All invoice statuses</option>
        {foreach $invoice_statuses as $value => $label}<option value="{$value|escape}">{$label|escape}</option>{/foreach}
      </select></label>
      <label><span id="ap-label-approval">Approval status</span><select name="approval" aria-labelledby="ap-label-approval"><option value="">All approval groups</option>
        <option value="PENDING_APPROVAL">Pending approval</option><option value="APPROVED">Approved</option>
        <option value="REJECTED">Rejected</option><option value="OTHER">Other workflow states</option></select></label>
    </div>
    <div class="ap-chips" id="ap-chips" aria-label="Active filters"></div>
  </form>
  <p class="ap-message" id="ap-message" role="status">Loading Accounts Payable data...</p>
  <noscript><p class="ap-message">Enable JavaScript to use Accounts Payable reporting.</p></noscript>

  <section class="ap-kpis" id="ap-kpis" aria-label="Accounts Payable metrics"></section>

  <section class="ap-analysis" aria-labelledby="ap-analysis-title">
    <div class="ap-row ap-section-heading"><h2 id="ap-analysis-title">Invoice analysis</h2>
      <div class="ap-actions">
        <label for="ap-engine">Chart engine</label><select id="ap-engine"></select>
        <button type="button" class="ap-primary" id="ap-load-charts" disabled>Load Charts</button>
      </div>
    </div>
    <p class="ap-chart-state" id="ap-chart-state" role="status"></p>
    <div class="ap-chart-grid">
      <article class="ap-panel ap-chart-card" data-widget="trend">
        <div class="ap-row"><h3>Invoice Processing Trend</h3>
          <label class="ap-sr" for="ap-group">Group by</label>
          <select id="ap-group"><option value="month">Monthly</option><option value="week">Weekly</option><option value="day">Daily</option></select>
        </div>
        <p>Invoice count by invoice date and current workflow status</p>
        <div class="ap-plot"><span class="ap-chart-placeholder">Select an engine and click Load Charts.</span></div><p class="ap-chart-note" role="status"></p><div class="ap-chart-options"></div>
      </article>
      <article class="ap-panel ap-chart-card" data-widget="vendor">
        <div class="ap-row"><h3>Vendor Spending Analysis</h3>
          <label class="ap-sr" for="ap-vendor-sort">Sort top vendors</label>
          <select id="ap-vendor-sort"><option value="value">By value</option><option value="name">By name</option></select>
        </div>
        <p>Top 12 vendors by invoice value</p>
        <div class="ap-plot"><span class="ap-chart-placeholder">Select an engine and click Load Charts.</span></div><p class="ap-chart-note" role="status"></p><div class="ap-chart-options"></div>
      </article>
      <article class="ap-panel ap-chart-card" data-widget="approval">
        <div class="ap-row"><h3>Approval Status Distribution</h3>
          <label class="ap-sr" for="ap-approval-mode">Measure</label>
          <select id="ap-approval-mode"><option value="count">Invoice count</option><option value="value">Invoice value</option></select>
        </div>
        <p>Share of matching invoices by current approval group</p>
        <div class="ap-plot"><span class="ap-chart-placeholder">Select an engine and click Load Charts.</span></div><p class="ap-chart-note" role="status"></p><div class="ap-chart-options"></div>
      </article>
      <article class="ap-panel ap-chart-card" data-widget="gl">
        <h3>GL Account Expense Breakdown</h3><p>Top 12 allocations by line value, before invoice-level tax</p>
        <div class="ap-plot"><span class="ap-chart-placeholder">Select an engine and click Load Charts.</span></div><p class="ap-chart-note" role="status"></p><div class="ap-chart-options"></div>
      </article>
    </div>
  </section>

  <section class="ap-panel ap-invoices" id="ap-invoices" aria-labelledby="ap-invoice-title">
    <div class="ap-row"><h2 id="ap-invoice-title">Invoices</h2><span id="ap-result-count"></span></div>
    <div class="ap-table-scroll" tabindex="0" role="region" aria-label="Invoice results">
      <table><thead><tr>
        <th scope="col"><button type="button" data-sort="number">Invoice</button></th>
        <th scope="col"><button type="button" data-sort="vendor">Vendor</button></th>
        <th scope="col"><button type="button" data-sort="date">Invoice date</button></th>
        <th scope="col"><button type="button" data-sort="due">Due date</button></th>
        <th scope="col"><button type="button" data-sort="status">Status</button></th>
        <th scope="col" class="ap-number"><button type="button" data-sort="amount">Invoice value</button></th>
      </tr></thead><tbody id="ap-rows"><tr><td colspan="6">Loading invoices...</td></tr></tbody></table>
    </div>
    <div class="ap-pagination ap-row"><span id="ap-page"></span>
      <div class="ap-actions"><button type="button" id="ap-back" disabled>Previous</button><button type="button" id="ap-next" disabled>Next</button></div>
    </div>
  </section>

  <dialog class="ap-detail" id="ap-detail" aria-labelledby="ap-detail-title">
    <header class="ap-row"><h2 id="ap-detail-title">Invoice details</h2><form method="dialog"><button>Close</button></form></header>
    <div id="ap-detail-body"></div>
  </dialog>
</div>
{/block}
{block name='scripts'}
  <script type="module" src="{$base_path|escape}/assets/export/ap/dashboard.js"></script>
{/block}
