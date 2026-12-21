# Export dashboard

Open `/export/index.php` as a user with Export read permission. **Dashboard** contains the finance overview and ECharts studio. **Export** opens the AP Bill request queue at `/export/index.php?view=export`.

For development, sign in and open `/swagger.html?spec=export` directly. The [Export OpenAPI entry point](../../openapi/export/openapi.yaml) references the same contracts as the Complete API.

The dashboard includes Finance overview, Processing volume, Workflow status, Processed by vendor, Currency mix, What needs a closer look, Cycle time snapshot, and Recent bills. The shared application shell provides navigation and sign-in.
The Export module provides one permission-checked Finance overview at `/export/index.php`, with five metrics,
four interactive charts, work queues, bill details and approval-cycle metrics.

Use the **Chart library** dropdown to switch between Chart.js, Apache ECharts, D3.js and ApexCharts on this page.
All chart panels and reports stay available when switching. The default renderer and enabled engines are configured
in `app/export/services/dashboard_config.php` (`charts.default` and `charts.engines`). Previous `?view=overview`,
`?view=studio`, `?view=chartjs`, `?view=echarts` and `?view=ap` links open this same dashboard.
Bookmarks can use the `engine` query parameter to select an initial chart library.

## Reports and filters

- Processing volume uses recorded bill dates. Approved and exported bills are counted as completed. Select a bar to filter that period.
- Workflow status uses the stored bill status and distinguishes approved bills ready to export from approved bills waiting for a vendor ID. Value mode requires one currency.
- Processed by vendor shows the 12 vendors with the most matching bills. Reorder them by count, name, or, in one currency, value. Currency mix shows counts and amounts in the original currencies.
- Queue filters cover vendor setup, review and correction, approvals submitted more than two days ago, and failed exports. Cycle time uses the latest recorded approval and its preceding submission for each matching bill. Bills without a recorded pair are excluded from the median.
- Use the period selector, inclusive From and To dates, or the vendor, GL account, currency, type, and status filters. Search matches the bill number, vendor name, external reference, or source filename. Chart selections and KPI cards update the same filters as the document table.
- Bill statuses and work queues share one control. Selecting a different status or queue replaces that workflow filter. Successful changes display a dismissible notification for three seconds.
- The Draft KPI sets the existing Draft status filter and keeps the current period, vendor, GL account, currency, type, and search filters.
- Recent bills supports server-side sorting and pagination, bill details, line items, and approval history. CSV downloads all matching bills, up to 50,000. When sorting amounts in all currencies, results are grouped by currency first. An Expense selection returns an empty result because the current schema stores invoices and invoice lines.
- The dashboard defaults to all currencies. The API preserves its existing single-currency default when clients omit the currency parameter. Aggregate monetary values across currencies remain separate.

## Chart libraries

The overview starts with Chart.js and the studio starts with Apache ECharts. The browser loads the active engine and caches successful downloads for the page session. Charts remain visible until all replacements are ready. If an engine fails, the dashboard keeps the active charts and exposes the chart data and filters independently.

| Data feeder operation | Result |
| --- | --- |
| `loadReport(URLSearchParams, AbortSignal)` | Full dashboard response from the Export OpenAPI contract |
| `loadInvoices(URLSearchParams, AbortSignal)` | `{ invoices, total, page, pages }` for the matching table page |
| `loadInvoice(id, AbortSignal)` | `{ invoice, items, history, attentionReasons }` |
| `downloadCsv(URLSearchParams, AbortSignal)` | CSV `Blob` covering all matching rows |

The feeder validates report/page/detail responses and propagates cancellation. New loaders must preserve all
filter semantics, permissions, currencies and error behavior. An Oracle-specific loader must call a protected server
endpoint; database queries, OCI8 and credentials never belong in browser modules or this public configuration.
The existing REST source already reads Oracle. No alternative database driver or connection is introduced here.

## Interactions and correctness

- Global filters, search, bill status and active-filter chips are grouped above the charts.
- Bill value shows the total for the current filters. In All currencies mode it lists separate totals per currency; no exchange conversion or mixed-currency sum is performed.
- The trend uses invoice dates, fills zero-activity periods and displays at most 120 calendar periods. Exported,
  approved-awaiting-export and in-progress bills are separate segments. Selecting a segment filters dates and progress.
- The Workflow status chart always allows selecting Bill value. Its inline currency chooser applies the selected currency to the dashboard, then displays monetary values; while awaiting a currency, the chart shows a prompt instead of combining currencies.
- Vendor count/value/name ranking is performed over all matching vendors before limiting to twelve. Value requires
  a single currency. Currency totals are never added across currencies.
- A locally ready bill must be approved, have a nonblank Intacct vendor mapping, contain at least one line, have a GL
  account on every line, and lack delivery markers. This does not replace final payload validation or change approval.
- Details explain missing lines/coding, vendor setup, rejected/review states, approval aging and export failures.
- During report loading old charts are dimmed, inert and their callbacks invalidated. Failed engine changes preserve
  the current charts; CDN scripts are requested only when needed and cached for the page session.
- Expense is explicitly unavailable in the selector; the current schema contains invoice documents only.
- Filters, page, sort, measures and engine are stored in the URL. Reload and Back/Forward restore them. Named views
  can be saved explicitly in browser storage, namespaced by account and application path. They are not server-shared.
- Table sorting/paging uses `GET /api/index.php/export/dashboard?section=invoices`, which avoids report aggregates and
  filter-option queries. Ordinary paging takes two SQL queries; approval-aging queues additionally read schema metadata.
  Refresh reloads the full report; changes in the matching count during paging also trigger a full refresh.
- CSV includes all matching rows (up to 50,000), keeps the selected sorting and neutralizes spreadsheet formulas.

## AP Bill requests

Select **Preview details** on a ready bill to review its vendor, dates, amounts, approval status, GL allocations, and formatted Sage Intacct JSON. **Export** copies the displayed JSON to the clipboard. If clipboard access is blocked, the JSON is selected for manual copying. The preview and copy workflow never sends an AP Bill request or changes its status.

The queue uses the existing paginated dashboard API with `flag=intacct_ready`. This filter adds Intacct GL mapping, required header fields, and matching tax-free line totals to the dashboard's local readiness checks. Bills with tax require per-line Intacct tax allocations before preview can produce a payload. The read-only preview route reports validation issues if a bill becomes ineligible.

## Extension and verification

Chart adapters in `public/assets/export/ap/charts/` export `renderChart(container, model, applyFilter)` and return
`destroy()` and `resize()`. Register an adapter and its pinned script in `charts/manager.js`, then enable its key in
`dashboard_config.php`. Trend adapters must merge the selected series filter with the period filter.
The manager owns staging, switching, stale-event guards and disposal.

```sh
php app/export/tests/test_ap_dashboard.php
php app/export/tests/test_export_query.php
python3 app/export/tests/test_export_sql.py
node app/export/tests/test_ap_modules.mjs
python3 app/export/tests/test_ap_browser.py
python3 tests/test_http.py
```

Use a current Node runtime with ES-module syntax detection for the module tests. PHP report and HTTP tests require
PDO SQLite; browser checks require Chromium, Composer dependencies and network access to the chart CDNs.
`PHP_BIN` and `CHROMIUM_BIN` can select test executables. Fixtures and Smarty compilation run in temporary copies.
An optional `EXPORT_REVIEW_SCREENSHOTS` directory captures the dashboard with different engines at desktop and mobile sizes.
Oracle-specific SQL and production connectivity still require validation against the configured Oracle environment.
