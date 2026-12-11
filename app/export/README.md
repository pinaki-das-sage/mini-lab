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
