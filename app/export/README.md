<!--
Purpose: Defines Team 4's initial module boundary for finance analytics and Sage Intacct-ready payload generation.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 4 — Finance Dashboard and Export

**Current state:** The schema, login, shared Smarty layout, and permission registry exist. The Export module provides a Chart.js vendor-spend overview and an ECharts detailed reports view. Broader invoice analytics and payload previews remain to be implemented. The optional sample-data migration is designed to provide 50 invoices across several statuses.

The team owns read-only dashboard queries, charts, and transformations of approved local records into preview payloads for Sage Intacct AP Bills and Vendors. Use the shared Smarty layout and enforce applicable `exports` permissions in server-side actions.

Do not mark a record exported merely because JSON was generated. A later, approved integration design must distinguish payload preview, delivery attempt, accepted response, and failed response, and must validate the current `/v1/purchasing/bills` and `/v1/accounts-payable/vendors` contract before live integration.

See the [export design](./DESIGN.md) for the implemented dashboard architecture, review findings, extension process and remaining work.

## Vendor-spend feeder and charts

For the full reporting dashboard, see [Accounts Payable reporting](#accounts-payable-reporting).

Open `<app-public-url>/export/index.php` after signing in with `exports` read permission.
The page uses the shared Smarty layout and requires the normal Oracle connection and migrations, including optional seed data if
desired. It loads Chart.js 4.4.8 and Apache ECharts 5.6.0 from `https://cdn.jsdelivr.net`;
the browser's network policy and Content Security Policy must allow the CDN and module scripts.

The flow is `export/export.tpl -> export.js -> data-feeder.js -> configured loader -> REST API -> Oracle`.
The default loader and URL are in [data_config.php](./services/data_config.php); the page passes this
configuration to the browser. The browser-side feeder and chart code must be publicly served;
server-side query and API handling stay in `app/export`.
The same-origin REST endpoint `GET /api/index.php/export/vendor-spend` requires a signed-in,
active user with `exports` read permission. It returns:

```json
{"currency":"USD","vendors":[{"vendorId":"1","vendor":"Example","amount":123.45}]}
```

The server joins `VENDORS` to `INVOICES` and sums `TOTAL_AMOUNT` by vendor ID and name.
The optional `status` query parameter filters to one schema-defined invoice status; when
omitted, all statuses are included. Only USD invoices are included. It does not join `INVOICE_ITEMS`:
invoice totals already include tax, and joining lines would duplicate those totals.
No exchange-rate conversion or delivery/export takes place. Empty results return an empty array;
loading, permission, and malformed-response errors are shown instead of fabricated data.

To add another data source, implement an async loader in or imported by
[data-feeder.js](../../public/assets/export/data-feeder.js), register it with `registerDataLoader(name, loader)`, and select its
key and options in `data_config.php`. The loader receives a second argument containing `status`
(an empty string means all statuses) and must apply it before aggregating. It must return the same USD contract above, including a
string vendor ID and a non-negative numeric amount. Keep credentials and database access on
the server: an Oracle-based loader needs a permission-checked server endpoint, not browser-side
OCI8 or database credentials. The existing default REST API already reads Oracle through the
shared database wrapper; another backend can be exposed through its own protected endpoint.
Never put secrets in the browser config.

Two separately addressable pages share the same API, feeder and chart consumer contract:

| Page | URL below the application public root | Charts |
| --- | --- | --- |
| Chart.js overview (default) | `/export/index.php` | Minimal top-five bars and vendor-share ring; exact values in an expandable table |
| ECharts studio | `/export/index.php?view=echarts` | All-vendor ranking with zoom for long lists, allocation treemap and cumulative-share line |

Each page has a library selector. Switching it redraws every chart using the loaded data, without another API request.
The page determines the layout and level of detail; the selector determines the renderer.
[dashboard_config.php](./services/dashboard_config.php) sets the overview's default library and the available library names.
The overview starts with Chart.js and the detailed studio starts with ECharts. The old `?view=chartjs` URL is an alias for the overview. Other vendors are grouped only in allocation charts;
ranking and cumulative-share charts on detailed pages cover all selected vendors.
The full table includes vendor ID, USD value, share and cumulative share; it remains available if a CDN fails.
Cumulative share follows vendor rank, not invoice date.

Register a new consumer with `registerChartAdapter(name, factory)` in or imported by
[export-charts.js](../../public/assets/export/export-charts.js), then add its name to `dashboard_config.php` and load its script.
The factory receives `(container, model, { kind, overview })`, supports `ranking`, `allocation` and `concentration`,
and returns `destroy()` and `resize()`. Library-specific options stay inside that adapter.
The shared [chart model](../../public/assets/export/export-chart-model.js) owns sorting, totals, grouping and percentages.

## Offline checks

Run these commands from the repository root. Use Node.js 22.7 or later for JavaScript module detection.

```bash
node app/export/tests/test_export_model.mjs
node app/export/tests/test_export_feeder.mjs
node app/export/tests/test_export_charts.mjs
php app/export/tests/test_export_query.php
python3 app/export/tests/test_export_sql.py
python3 tests/test_http.py
```

The HTTP suite additionally requires Composer dependencies and PHP's PDO SQLite extension. It tests a SQLite stand-in;
it does not validate Oracle connectivity. Live pages require the normal Oracle-backed sign-in.

## Accounts Payable reporting

Sign in with `exports.read` and choose **Export → Accounts Payable**, or open
`<app-public-url>/export/index.php?view=ap`. The existing Export landing page and ECharts studio keep their URLs.
The application needs its normal Composer dependencies, PHP/OCI8 configuration, and master-data, ingestion,
approval and user migrations. Optional development invoices appear only when seeded into the connected database.
The report uses the shared Smarty layout and vanilla JavaScript.

| Location | Responsibility |
| --- | --- |
| `app/export/services/ap_invoices.php` | Filter validation, bound Oracle invoice queries and detail lookup |
| `app/export/services/ap_dashboard.php` | Report aggregates, filter options and CSV |
| `app/export/api/ap_dashboard.php` | Permission checks and HTTP responses |
| `app/views/export/ap.tpl` | Smarty report, chart containers, invoice table and detail dialog |
| `public/assets/export/ap/` | Scoped styles, shared UI state, tables, filters and normalized chart data |
| `public/assets/export/ap/charts/` | Engine selection, fallback and independent adapters |
| `openapi/export/ap.yaml` | Dashboard, invoice details and CSV contracts |

### Data and filters

The page requests one report from Oracle through the existing `OracleDatabase` wrapper. `INVOICES` supplies
current workflow statuses, dates, references, values and local export markers. `VENDORS` and `GL_ACCOUNTS`
supply labels and filter options. `INVOICE_ITEMS` supplies GL allocations. `APPROVAL_LOGS` supplies
dated approval decisions and comments in invoice details.

- Date controls use inclusive invoice dates. The trend uses current statuses grouped by invoice day,
  ISO week starting Monday, or month. It shows the latest 120 periods with invoices and labels truncation.
- Each report uses one currency. The default is USD when present, then the first stored code.
  Invoice values include invoice-level tax. GL allocations use stored line amounts. An account filter includes
  each matching invoice once in invoice totals and counts only matching lines for the GL breakdown.
- Approval groups are Pending approval, Approved, Rejected and Other workflow states. Invoice status shows
  all eight stored states. These filters intersect, as do vendor, account, date and search filters.
- Ready for export counts approved invoices without a stored bill ID or export timestamp. It is a local queue
  indicator. Exceptions include rejected and export-failed invoices, missing line items, and unassigned GL lines.
- The vendor and GL charts show the top 12 by value. The vendor chart can reorder that set by name.
  All stored vendors and GL accounts remain selectable in the filters. Chart selections and KPI cards update the report.
  The invoice table sorts and paginates on the server in pages of 15.

### API

All three report operations are read-only GETs under `/api/index.php` and require a signed-in user with
export read permission. Follow the [OpenAPI contract](../../openapi/export/ap.yaml) for filters and schemas.

| Endpoint | Result |
| --- | --- |
| `/export/dashboard` | KPI totals, chart aggregates, currencies, vendors and GL options, and one invoice page |
| `/export/invoices/{invoiceId}` | Invoice metadata, line items and approval history |
| `/export/dashboard/csv` | Sorted, filtered invoice CSV across all pages, up to 50,000 matching rows |
| `/export/vendor-spend` | Existing USD vendor totals for the legacy views |

CSV is a reporting download. Bill payment, exchange-rate conversion and Sage Intacct delivery are outside
the report. The schema has invoice and line-item values and local export markers.

### Chart engines

`dashboard.js` owns report state. `chart-data.js` normalizes one cached response for every renderer.
The chart manager loads the selected library from jsDelivr, tears down the previous renderer, and redraws
the charts using the cached report. If a library is unavailable, it tries the other configured engines.
Every chart has a keyboard-accessible **Chart data and filters** control, including when all libraries fail.

Apache ECharts 5.6.0, Chart.js 4.4.8 and D3.js 7.9.0 render stacked trends, vendor bars and approval doughnuts.
ECharts and D3 render the GL treemap. Chart.js renders horizontal GL bars. Allow the CDN in the browser's
network policy and Content Security Policy, or serve approved local copies and change the engine URLs.
Tremor requires React and a separate component build, so it is omitted from the Smarty deployment.
[Tremor installation guide](https://www.tremor.so/docs/getting-started/installation)

To add an engine, add a module in `charts/` exporting `renderChart(container, model, applyFilter)`.
Return `destroy()` and `resize()` and forward selections through `applyFilter`. Register the
module, upstream library and label in `charts/manager.js`. Keep filtering and business logic in shared modules.
To remove an engine, delete its registry entry and adapter, then remove that engine from any CDN allowlist
where it is no longer used. The selector is built from the registry and uses the first remaining engine
as its default. Preserve the separate legacy views' dependencies while they use the same library.

### Styles and checks

The Accounts Payable stylesheet is scoped to its own view. The optional Tailwind build uses prefixed utilities
without Preflight. Compile it from the repository root when the pinned CLI is available:

```sh
npm exec --yes --package=tailwindcss@4.1.18 --package=@tailwindcss/cli@4.1.18 -- tailwindcss -i app/export/tailwind.source.css -o public/assets/export/ap/tailwind.css --minify
```

The page loads the compiled file when present and includes scoped CSS for layout and styling independently.

```sh
php app/export/tests/test_ap_dashboard.php
node app/export/tests/test_ap_browser.mjs
```

The browser suite requires Playwright, Chromium, Composer dependencies and PHP with PDO SQLite. Set
`PHP_BIN` or `PLAYWRIGHT_MODULE` when using an installation outside the normal path. It exercises actual HTTP
routes, Smarty and the report interactions against an isolated SQLite fixture. Set `AP_TEST_CHART_CDN=1`
to exercise all three real renderers when browser access to jsDelivr is available. The default browser test
blocks the CDN to verify the chart fallback. For Oracle verification, use a configured application and
compare an invoice containing two lines on one GL account against its dashboard and CSV values.
