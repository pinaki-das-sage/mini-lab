{extends file='layout.tpl'}
{block name='head'}
  <link rel="stylesheet" href="{$base_path|escape}/assets/export/ap/dashboard.css">
{/block}
{block name='content'}
<div class="ap" id="ap-dashboard" data-api="{$base_path|escape}/api/index.php/export">
  <header class="ap-heading ap-row">
    <div><p class="ap-eyebrow">Finance overview</p><h1>Welcome, {$user.display_name|escape}</h1>
      <p class="ap-message" id="ap-message" role="status">Loading bills…</p>
    </div>
    <div class="ap-actions">
      <label for="ap-period">Period</label>
      <select id="ap-period">
        <option value="">All dates</option><option value="30">Last 30 days</option>
        <option value="90">Last 90 days</option><option value="quarter">Current quarter</option>
        <option value="custom">Custom dates</option>
      </select>
      <button type="button" id="ap-clear">Clear filters</button>
      <button type="button" id="ap-refresh">Refresh</button>
      <a class="ap-api-link" href="{$base_path|escape}/export/index.php?view=api-docs">API documentation</a>
    </div>
  </header>

  <form class="ap-panel ap-filters" id="ap-filters" aria-label="Report filters">
    <div class="ap-fields">
      <label>From date<input type="date" name="from" min="0001-01-01" max="9999-12-30"></label>
      <label>To date<input type="date" name="to" min="0001-01-01" max="9999-12-30"></label>
      <label><span id="ap-label-currency">Currency</span><select name="currency" aria-labelledby="ap-label-currency"><option value="all">All currencies</option></select></label>
      <label><span id="ap-label-vendor">Vendor</span><select name="vendor" aria-labelledby="ap-label-vendor"><option value="">All vendors</option></select></label>
      <label><span id="ap-label-gl">GL account</span><select name="gl" aria-labelledby="ap-label-gl"><option value="">All accounts</option><option value="unassigned">Unassigned</option></select></label>
      <label><span id="ap-label-type">Type</span><select name="type" aria-labelledby="ap-label-type">
        <option value="">All documents</option><option value="invoice">Invoice</option><option value="expense">Expense</option>
      </select></label>
    </div>
  </form>
  <noscript><p class="ap-message">Enable JavaScript to use the dashboard.</p></noscript>

  <section class="ap-kpis" id="ap-kpis" aria-label="Finance overview metrics"></section>

  <section class="ap-analysis" aria-label="Dashboard charts">
    <div class="ap-row ap-section-heading">
      <p class="ap-chart-state" id="ap-chart-state" role="status"></p>
      <div class="ap-actions">
        <label for="ap-engine">Chart library</label><select id="ap-engine"></select>
      </div>
    </div>
    <div class="ap-chart-grid">
      <article class="ap-panel ap-chart-card" data-widget="trend">
        <div class="ap-row"><h3>Processing volume</h3>
          <label class="ap-sr" for="ap-group">Group by</label>
          <select id="ap-group"><option value="month">Monthly</option><option value="week">Weekly</option><option value="day">Daily</option></select>
        </div>
        <p>Bills dated in each period. Select a bar to filter.</p>
        <div class="ap-plot"></div><p class="ap-chart-note" role="status"></p><div class="ap-chart-options"></div>
      </article>
      <article class="ap-panel ap-chart-card" data-widget="approval">
        <div class="ap-row"><h3>Workflow status</h3>
          <label class="ap-sr" for="ap-approval-mode">Measure</label>
          <select id="ap-approval-mode"><option value="count">Bill count</option><option value="value">Bill value</option></select>
        </div>
        <p>Select a status to see its bills. Choose a single currency for bill value.</p>
        <div class="ap-plot"></div><p class="ap-chart-note" role="status"></p><div class="ap-chart-options"></div>
      </article>
      <article class="ap-panel ap-chart-card" data-widget="vendor">
        <div class="ap-row"><h3>Processed by vendor</h3>
          <label class="ap-sr" for="ap-vendor-sort">Sort top vendors</label>
          <select id="ap-vendor-sort"><option value="count">By count</option><option value="value">By value</option><option value="name">By name</option></select>
        </div>
        <p>Bill volume for the top 12 vendors. Select a vendor to filter.</p>
        <div class="ap-plot"></div><p class="ap-chart-note" role="status"></p><div class="ap-chart-options"></div>
      </article>
      <article class="ap-panel ap-chart-card" data-widget="currency">
        <h3>Currency mix</h3><p>Bill count and amount in transaction currency</p>
        <div class="ap-plot"></div><div class="ap-currency-values" id="ap-currency-values"></div>
        <p class="ap-chart-note" role="status"></p><div class="ap-chart-options"></div>
      </article>
    </div>
  </section>

  <section class="ap-insights" aria-label="Workflow insights">
    <article class="ap-panel">
      <h2>What needs a closer look</h2><p>Suggested next actions from the current queues</p>
      <div id="ap-attention"></div>
    </article>
    <article class="ap-panel">
      <h2>Cycle time snapshot</h2><p>Time from recorded submission to approval</p>
      <dl id="ap-cycle"></dl>
    </article>
  </section>

  <section class="ap-panel ap-invoices" id="ap-invoices" aria-labelledby="ap-invoice-title">
    <div class="ap-row"><div><h2 id="ap-invoice-title" tabindex="-1">Recent bills</h2>
      <p>Open any bill to see its coding, status and activity</p></div>
      <div class="ap-actions">
        <label class="ap-sr" for="ap-search">Search bills or vendors</label>
        <input type="search" id="ap-search" name="q" form="ap-filters" maxlength="100" placeholder="Search bills or vendors">
        <label class="ap-sr" for="ap-status">Bill status</label>
        <select id="ap-status" name="status" form="ap-filters"><option value="">All statuses</option>
          {foreach $invoice_statuses as $value => $label}<option value="{$value|escape}">{$label|escape}</option>{/foreach}
        </select>
        <button type="button" class="ap-primary" id="ap-csv" disabled>Export filtered CSV</button>
      </div>
    </div>
    <div class="ap-chips" id="ap-chips" aria-label="Active filters"></div>
    <p id="ap-result-count"></p>
    <div class="ap-table-scroll" tabindex="0" role="region" aria-label="Bill results">
      <table><thead><tr>
        <th scope="col"><button type="button" data-sort="number">Bill number</button></th>
        <th scope="col"><button type="button" data-sort="vendor">Vendor</button></th>
        <th scope="col"><button type="button" data-sort="date">Bill date</button></th>
        <th scope="col" class="ap-number"><button type="button" data-sort="amount">Amount</button></th>
        <th scope="col"><button type="button" data-sort="status">Status</button></th>
        <th scope="col"><span class="ap-sr">Details</span></th>
      </tr></thead><tbody id="ap-rows"><tr><td colspan="6">Loading bills…</td></tr></tbody></table>
    </div>
    <div class="ap-pagination ap-row"><span id="ap-page"></span>
      <div class="ap-actions"><button type="button" id="ap-back" disabled>Previous</button><button type="button" id="ap-next" disabled>Next</button></div>
    </div>
  </section>

  <dialog class="ap-detail" id="ap-detail" aria-labelledby="ap-detail-title">
    <header class="ap-row"><h2 id="ap-detail-title">Bill details</h2><form method="dialog"><button>Close</button></form></header>
    <div id="ap-detail-body"></div>
  </dialog>
  <div id="ap-toast" class="ap-toast" hidden>
    <span id="ap-toast-text"></span>
    <button type="button" id="ap-toast-close" aria-label="Dismiss notification">&times;</button>
  </div>
  <div class="ap-sr" id="ap-toast-announcement" role="status"></div>
</div>
{/block}
{block name='scripts'}
  <script type="module" src="{$base_path|escape}/assets/export/ap/dashboard.js"></script>
{/block}
