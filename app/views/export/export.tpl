{extends file='layout.tpl'}
{block name='head'}
  <link rel="stylesheet" href="{$base_path|escape}/assets/export/ap/dashboard.css">
  <link rel="stylesheet" href="{$base_path|escape}/assets/export/ap/chart-themes.css">
  <link rel="stylesheet" href="{$base_path|escape}/assets/export/ap/apex-report.css">
  <link rel="stylesheet" href="{$base_path|escape}/assets/export/ap/report-charts.css">
{/block}
{block name='content'}
<div class="ap" id="ap-dashboard" data-api="{$base_path|escape}/api/index.php/export" data-user-id="{$user.id|escape}" data-feeder="{$feeder_config|escape}">
  <header class="ap-heading ap-row">
    <div><p class="ap-eyebrow">Finance overview</p><h1 class="ap-standard-title">Welcome, {$user.display_name|escape}</h1>
      <h1 class="ap-prototype-only">Invoice &amp; Expense Report</h1>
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
    </div>
  </header>

  <form class="ap-panel ap-filters" id="ap-filters" aria-label="Report filters">
    <div class="ap-quick-views ap-prototype-only" aria-label="Quick status views">
      <span>Quick views</span>
      <button type="button" data-quick-status="">All documents</button>
      <button type="button" data-quick-status="PENDING_APPROVAL">Pending approval</button>
      <button type="button" data-quick-status="REJECTED">Rejected</button>
    </div>
    <div class="ap-fields">
      <label>From date<input type="date" name="from" min="0001-01-01" max="9999-12-30"></label>
      <label>To date<input type="date" name="to" min="0001-01-01" max="9999-12-30"></label>
      <label><span id="ap-label-currency">Currency</span><select name="currency" aria-labelledby="ap-label-currency"><option value="all">All currencies</option></select></label>
      <label>Vendor source<select id="ap-vendor-source" aria-describedby="ap-vendor-source-status">
        <option value="local">IntelliFlow DB</option>
        <option value="intacct"{if !$can_read_intacct_vendors} disabled{/if}>Sage Intacct{if !$can_read_intacct_vendors} (requires vendor read access){/if}</option>
        <option value="both"{if !$can_read_intacct_vendors} disabled{/if}>Both sources{if !$can_read_intacct_vendors} (requires vendor read access){/if}</option>
      </select></label>
      <label><span id="ap-label-vendor">Vendor</span><select name="vendor" aria-labelledby="ap-label-vendor"><option value="">All vendors</option></select></label>
      <label><span id="ap-label-gl">GL account</span><select name="gl" aria-labelledby="ap-label-gl"><option value="">All accounts</option><option value="unassigned">Unassigned</option></select></label>
      <label><span id="ap-label-type">Type</span><select name="type" aria-labelledby="ap-label-type">
        <option value="">All documents</option><option value="invoice">Invoice</option><option value="expense" disabled>Expense (not available)</option>
      </select></label>
        <label for="ap-search">Search bills or vendors<input type="search" id="ap-search" name="q" form="ap-filters" maxlength="100" placeholder="Search bills or vendors"></label>
        <label for="ap-status">Bill status<select id="ap-status" name="status" form="ap-filters"><option value="">All statuses</option>
          {foreach $invoice_statuses as $value => $label}<option value="{$value|escape}">{$label|escape}</option>{/foreach}
        </select></label>
    </div>
    <p id="ap-vendor-source-status" class="ap-vendor-source-status" role="status" hidden></p>
    <div class="ap-chips" id="ap-chips" aria-label="Active filters"></div>
  </form>
  <details class="ap-saved ap-panel" id="ap-saved-views">
    <summary>Saved report views</summary>
    <div class="ap-actions"><label>Saved views<select aria-label="Saved views"></select></label>
      <button type="button" data-delete-view>Delete selected view</button>
      <label>View name<input type="text" maxlength="60" placeholder="For example, Approval queue"></label>
      <button type="button" data-save-view>Save current view</button>
    </div><p>Saved in this browser for your signed-in account. The address bar also contains the current report filters.</p>
  </details>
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
        <div class="ap-row"><h3>Bill activity by date</h3>
          <button type="button" class="ap-chart-back" data-chart-back disabled aria-label="Back in Bill activity by date chart">Back</button>
          <label class="ap-sr" for="ap-group">Group by</label>
          <select id="ap-group"><option value="month">Monthly</option><option value="week">Weekly</option><option value="day">Daily</option></select>
        </div>
        <p>Bills grouped by invoice date. Select a segment to filter by period and progress.</p>
        <div class="ap-plot"></div><p class="ap-chart-note" role="status"></p><div class="ap-chart-options"></div>
      </article>
      <article class="ap-panel ap-chart-card" data-widget="approval">
        <div class="ap-row"><h3>Workflow status</h3>
          <button type="button" class="ap-chart-back" data-chart-back disabled aria-label="Back in Workflow status chart">Back</button>
          <label class="ap-sr" for="ap-approval-mode">Measure</label>
          <select id="ap-approval-mode"><option value="count">Bill count</option><option value="value">Bill value</option></select>
        </div>
        <p id="ap-workflow-help" role="status">Select a status to see its bills.</p>
        <p class="ap-status-scope">The chart shows all matching statuses. Your selection filters the bill list.</p>
        <label class="ap-workflow-currency" id="ap-workflow-currency-field" for="ap-workflow-currency" hidden>Currency for bill value
          <select id="ap-workflow-currency" aria-describedby="ap-workflow-help"><option value="all">Choose a currency</option></select>
        </label>
        <div class="ap-plot"></div><p class="ap-chart-note" role="status"></p><div class="ap-chart-options"></div>
      </article>
      <article class="ap-panel ap-chart-card" data-widget="vendor">
        <div class="ap-row"><h3>Vendor comparison</h3>
          <button type="button" class="ap-chart-back" data-chart-back disabled aria-label="Back in Vendor comparison chart">Back</button>
          <label class="ap-sr" for="ap-vendor-sort">Sort top vendors</label>
          <select id="ap-vendor-sort"><option value="count">By count</option><option value="value">By value</option><option value="name">By name</option></select>
        </div>
        <p id="ap-vendor-description">Top 12 vendors by bill count. Select a vendor to filter.</p>
        <div class="ap-plot"></div><p class="ap-chart-note" role="status"></p><div class="ap-chart-options"></div>
      </article>
      <article class="ap-panel ap-chart-card" data-widget="currency">
        <div class="ap-row"><h3>Currency mix</h3><button type="button" class="ap-chart-back" data-chart-back disabled aria-label="Back in Currency mix chart">Back</button></div><p>Bill count and amount in transaction currency</p>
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
        <button type="button" class="ap-primary" id="ap-csv" disabled>Export filtered CSV</button>
      </div>
    </div>
    <form class="ap-bill-filters ap-fields" id="ap-bill-filters" aria-label="Recent bill filters" aria-describedby="ap-bill-filter-help">
      <label>Search bills or vendors<input type="search" name="q" maxlength="100" placeholder="Bill number or vendor"></label>
      <label>Vendor<select name="vendor"><option value="">Use dashboard vendor</option></select></label>
      <label>Bill status<select name="status"><option value="">Use dashboard status</option>
        {foreach $invoice_statuses as $value => $label}<option value="{$value|escape}">{$label|escape}</option>{/foreach}
      </select></label>
      <div class="ap-actions">
        <button type="submit" class="ap-primary">Apply filters</button>
        <button type="button" id="ap-bill-filter-clear">Clear list filters</button>
      </div>
      <p id="ap-bill-filter-help">These filters apply to this list and its CSV. Blank fields use the dashboard filters.</p>
    </form>
    <p id="ap-result-count" role="status"></p>
    <p class="ap-mobile-hint">Scroll the table horizontally to see every column.</p>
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
