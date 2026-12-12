<!--
Purpose: Defines Team 4's initial module boundary for finance analytics and Sage Intacct-ready payload generation.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 4 — Finance Dashboard and Export

Export provides Accounts Payable reporting and two vendor-spend views. Sign in through the shared application with export read permission. In a development database, the optional sample-data migration supplies invoices across several statuses.

The team owns read-only dashboard queries, charts, and transformations of approved local records into preview payloads for Sage Intacct AP Bills and Vendors. Use the shared Smarty layout and enforce applicable `exports` permissions in server-side actions.

Do not mark a record exported merely because JSON was generated. A later, approved integration design must distinguish payload preview, delivery attempt, accepted response, and failed response, and must validate the current `/v1/purchasing/bills` and `/v1/accounts-payable/vendors` contract before live integration.

See the [export design](./DESIGN.md) for the implemented dashboard architecture, review findings, extension process and remaining work.

## Vendor-spend feeder and charts

For the full reporting dashboard, see [Accounts Payable reporting](#accounts-payable-reporting).

Open `<app-public-url>/export/index.php` after signing in with `exports` read permission.
The page uses the shared Smarty layout and requires the normal Oracle connection and migrations, including optional seed data if
desired. Choose Chart.js or Apache ECharts and click **Load Charts**. The CDN dependencies are listed below.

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

The library selector sets the next choice. **Load Charts** renders from the current vendor results and keeps the existing charts visible until the replacement is ready.
The page determines the layout and level of detail; the selector determines the renderer.
[dashboard_config.php](./services/dashboard_config.php) sets the overview's default library and the available library names.
The overview preselects Chart.js and the detailed studio preselects ECharts. The old `?view=chartjs` URL is an alias for the overview. Other vendors are grouped only in allocation charts;
ranking and cumulative-share charts on detailed pages cover all selected vendors.
The full table includes vendor ID, USD value, share and cumulative share; it remains available if a CDN fails.
Cumulative share follows vendor rank, not invoice date.

Register a new consumer with `registerChartAdapter(name, factory)` in or imported by
[export-charts.js](../../public/assets/export/export-charts.js), then add its name to `dashboard_config.php` and load its script.
Register its CDN URL in `public/assets/export/chart-loader.js` as well. The factory receives `(container, model, { kind, overview })`, supports `ranking`, `allocation` and `concentration`,
and returns `destroy()` and `resize()`. Library-specific options stay inside that adapter.
The shared [chart model](../../public/assets/export/export-chart-model.js) owns sorting, totals, grouping and percentages.

## Offline checks

Run these commands from the repository root.

```bash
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
The report and four placeholders appear first. Select an engine and click **Load Charts** to import
its adapter and request its pinned CDN script. After a successful load, changing a report filter
redraws the active renderer from the new data. Choosing an engine in the selector only sets the next choice.
During a switch, the visible charts remain in place until the replacement set is ready. A failed switch
keeps the previous charts and shows an error. **Chart data and filters** works independently of the graph.

The shared loader caches successful script loads for the life of the page. Each renderer uses the same
filtered report for stacked trends, vendor bars and approval doughnuts. ECharts, D3 and ApexCharts draw
GL treemaps. Chart.js draws GL bars. Tremor's documented setup requires React and Tailwind, so the
dashboard uses the standalone ApexCharts CDN build. [Tremor installation guide](https://www.tremor.so/docs/getting-started/installation)

| Engine | Pinned CDN script |
| --- | --- |
| Apache ECharts 5.6.0 | `https://cdn.jsdelivr.net/npm/echarts@5.6.0/dist/echarts.min.js` |
| Chart.js 4.4.8 | `https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js` |
| D3.js 7.9.0 | `https://cdn.jsdelivr.net/npm/d3@7.9.0/dist/d3.min.js` |
| ApexCharts 3.54.1 | `https://cdnjs.cloudflare.com/ajax/libs/apexcharts/3.54.1/apexcharts.min.js` |

Allow `cdn.jsdelivr.net` and `cdnjs.cloudflare.com` in the browser network policy and any configured
`script-src` policy. ApexCharts inserts its own chart styles at runtime. The pinned
[ApexCharts 3.54.1 distribution is MIT licensed](https://cdnjs.com/libraries/apexcharts/3.54.1).

To add an engine, add a module in `charts/` exporting `renderChart(container, model, applyFilter)`.
Return `destroy()` and `resize()` after the chart is ready, using a promise for asynchronous renderers, and forward selections through `applyFilter`. Register the
module, upstream library and label in `charts/manager.js`. Keep filtering and business logic in shared modules.
To remove an engine, delete its registry entry and adapter, then remove that engine from any CDN allowlist
where it is no longer used. The selector is built from the registry and uses the first remaining engine
as its default. Preserve the separate legacy views' dependencies while they use the same library.

### Setup and checks

The report uses the shared Smarty layout and its scoped CSS. Chart engines run directly in the browser
from the pinned URLs. Use PHP 8 with OCI8 enabled in the web server's PHP runtime, a compatible Oracle
client and a reachable, migrated Oracle schema. Install the existing Composer dependencies
with `composer install` when `vendor/` is absent. Configure the shared database environment and
ensure PHP can write to `storage/smarty/`. With Apache, retain the existing public document root or
URL prefix and allow PHP to receive `PATH_INFO` on `/api/index.php/…`. For local development use
`php -S localhost:8080 -t public` and open `/export/index.php?view=ap`. See the [root setup guide](../../README.md).

```sh
php app/export/tests/test_ap_dashboard.php
python3 app/export/tests/test_ap_browser.py
```

The browser suite uses Python's standard library, Chromium, Composer dependencies, PHP with PDO SQLite
and browser access to both CDNs. Set `PHP_BIN` and `CHROMIUM_BIN` if the executables are outside your PATH.
It checks DevTools Network events for deferred loading, engine isolation, cache reuse and failure recovery.
The HTTP checks use an isolated SQLite fixture. For Oracle verification, compare an invoice containing
two lines on the same GL account against its dashboard and CSV values in the configured application.
