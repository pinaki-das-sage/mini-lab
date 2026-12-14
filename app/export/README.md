# Export dashboard

Open `/export/index.php` as a user with export read permission. The **Finance overview** is the single Export dashboard. Previous view links redirect to this URL.

Open **API documentation** on Finance overview or visit `/export/index.php?view=api-docs` for Swagger UI. It uses Swagger UI 5.34.1 from jsDelivr and the [Export OpenAPI entry point](../../openapi/export/openapi.yaml), which references the same contracts as the root specification. Sign in with Export read permission before using **Try it out**. The browser sends the current session cookie to the API.

The dashboard includes Finance overview, Processing volume, Workflow status, Processed by vendor, Currency mix, What needs a closer look, Cycle time snapshot, and Recent bills. The shared application shell provides navigation and sign-in.

## Reports and filters

- Processing volume uses recorded bill dates. Approved and exported bills are counted as completed. Select a bar to filter that period.
- Workflow status uses the stored bill status and distinguishes approved bills ready to export from approved bills waiting for a vendor ID. Value mode requires one currency.
- Processed by vendor shows the 12 vendors with the most matching bills. Reorder them by count, name, or, in one currency, value. Currency mix shows counts and amounts in the original currencies.
- Queue filters cover vendor setup, review and correction, approvals submitted more than two days ago, and failed exports. Cycle time uses the latest recorded approval and its preceding submission for each matching bill. Bills without a recorded pair are excluded from the median.
- Use the period selector, inclusive From and To dates, or the vendor, GL account, currency, type, and status filters. Search matches the bill number, vendor name, external reference, or source filename. Chart selections and KPI cards update the same filters as the document table.
- Bill statuses and work queues share one control. Selecting a different status or queue replaces that workflow filter. Successful changes display a dismissible notification for three seconds.
- Recent bills supports server-side sorting and pagination, bill details, line items, and approval history. CSV downloads all matching bills, up to 50,000. When sorting amounts in all currencies, results are grouped by currency first. An Expense selection returns an empty result because the current schema stores invoices and invoice lines.
- The dashboard defaults to all currencies. The API preserves its existing single-currency default when clients omit the currency parameter. Aggregate monetary values across currencies remain separate.

## Chart libraries

Apache ECharts is selected by default. The browser requests only that engine on first load. A selection change requests only that engine and caches successful downloads for the page session. Charts remain visible until all replacements are ready. If an engine fails, the dashboard keeps the active charts and exposes the chart data and filters independently.

| Engine | CDN script |
| --- | --- |
| Apache ECharts 5.6.0 | `https://cdn.jsdelivr.net/npm/echarts@5.6.0/dist/echarts.min.js` |
| Chart.js 4.4.8 | `https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js` |
| D3.js 7.9.0 | `https://cdn.jsdelivr.net/npm/d3@7.9.0/dist/d3.min.js` |
| ApexCharts 3.54.1 | `https://cdnjs.cloudflare.com/ajax/libs/apexcharts/3.54.1/apexcharts.min.js` |

Allow `cdn.jsdelivr.net` and `cdnjs.cloudflare.com` in the browser and any configured script policy. ApexCharts also inserts component styles at runtime. The dashboard uses plain CSS and browser modules.

Each adapter lives in `public/assets/export/ap/charts/` and exports `renderChart(container, model, applyFilter)`. It returns `destroy()` and `resize()` after drawing. The manager owns engine selection and swaps, `chart-data.js` maps the Oracle-backed report to one shared chart model, and `chart-loader.js` caches CDN script requests. To remove an engine, remove its registry entry in `charts/manager.js` and its adapter.

## Oracle and setup

Use PHP 8 with OCI8 and a compatible Oracle client, the existing Composer dependencies, and a migrated Oracle schema. Configure the shared application connection and ensure PHP can write to `storage/smarty/`. With Apache, make sure the existing public root or URL prefix forwards the API path after `/api/index.php` to PHP. For a local run, start `php -S localhost:8080 -t public`. See the [root setup guide](../../README.md).

The dashboard reads `INVOICES`, `INVOICE_ITEMS`, `VENDORS`, `GL_ACCOUNTS`, and `APPROVAL_LOGS` through the shared OracleDatabase wrapper. It uses the existing [report, details, and CSV routes](../../openapi/export/ap.yaml). The [vendor-spend route](../../openapi/export/dashboards.yaml) remains available to API clients.

## Verification

```sh
php app/export/tests/test_ap_dashboard.php
php app/export/tests/test_export_query.php
python3 app/export/tests/test_export_sql.py
python3 app/export/tests/test_ap_browser.py
python3 tests/test_http.py
```

The browser test requires Chromium, Python 3, Composer dependencies, PHP with PDO SQLite, and network access to both CDN hosts. Set `CHROMIUM_BIN` and `PHP_BIN` when their executables are outside PATH. The browser and HTTP fixtures exercise routes and data handling on SQLite. Verify Oracle-specific SQL against a configured Oracle environment.
