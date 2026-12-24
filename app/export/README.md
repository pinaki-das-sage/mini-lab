# Team 4 finance dashboard and export

**Dashboard** opens at `/dashboard/index.php`. **Export** opens the AP Bill request queue at `/export/index.php`. Both require Export read permission. Legacy Export dashboard links with `view=overview`, `studio`, `ap`, `chartjs`, or `echarts` redirect to Dashboard with their report filters. The legacy `view=export` link opens the queue.

For development, sign in and open `/swagger.html?spec=export`. The [Export OpenAPI entry point](../../openapi/export/openapi.yaml) references the same contracts as the Complete API.

## Dashboard

- The period selector, inclusive From and To dates, currency, vendor, GL account and document type filter the Oracle report. The dashboard defaults to all currencies, with totals reported in each transaction currency.
- Chart.js renders bill activity by date, workflow status, the top 12 matching vendors, and currency mix. The same chart data remains available in filter controls if the chart script fails. Select **Refresh** to retry.
- KPI cards, including Draft and Extracted, work queues and chart selections filter the report and Recent bills. The Bills workflow menu offers Ready to Export and Extracted and reflects those KPI selections. Click the active Ready to export KPI again to clear that filter. Workflow selections keep the other report filters. Active chips show selected filters, and each chart has its own Back action. The workflow chart keeps the available statuses visible within the other report filters.
- The workflow chart's Bill value view and vendor ranking by value require one currency. Bill activity uses invoice dates, fills empty periods and displays up to 120 periods. Its series distinguish exported, approved-awaiting-export and in-progress bills.
- Cycle time uses the latest recorded approval and its preceding submission. Missing approval pairs are excluded from the median.
- Recent bills supports sorting, pagination, invoice details, line items and approval history. Its additional vendor filter applies to the list and its CSV. Global filters, chart selections, page, sort and chart measures are stored in the URL.
- CSV includes up to 50,000 matching bills and neutralizes spreadsheet formulas. Amount sorting groups results by currency in all-currencies mode. The current schema stores invoices and invoice lines.

## Export

Select an AP Bill request to preview its invoice and vendor information, currency and amounts, line items, GL allocations, approval status, readiness and Sage Intacct JSON. **Export** copies the JSON to the clipboard. If clipboard access is blocked, the page selects the JSON for manual copying. Copying leaves invoice status and delivery markers unchanged and sends no request to Sage Intacct.

From Dashboard bill details, **Preview Intacct JSON** also opens approved, undelivered bills for manual testing. These bills still follow the shared readiness rules for inclusion in the Export queue. The manual preview labels unresolved mappings and uses the local vendor code or GL account number when the Intacct ID is missing. A missing account or unsupported tax allocation is flagged for review. The vendor's default payment term and any project codes are source IDs to verify with the target company. The preview uses tax-exclusive line amounts and separate tax entries when allocation is supported.

Dashboard and Export share the same Oracle eligibility check. Ready bills are approved and undelivered, have mapped Intacct vendor and GL account IDs, contain at least one line, have the required invoice fields, and have reconciled line, subtotal, tax and total amounts. For taxed bills, every positive-amount line must have the same `TAX_CODE`, used as the Intacct purchasing tax detail ID. The preview allocates the recorded tax proportionally by line amount and preserves the total to the cent. The optional development seed uses the example ID `SALES_TAX`. The target Intacct company must recognize the configured tax detail ID for live use.

Opening Export from Dashboard carries the active global filters to the queue. **Clear dashboard filters** resets the queue to all ready bills. The dashboard Ready to export KPI and paginated queue use the same scope and condition. The queue calls the existing invoices section with `ready_only=1` so the readiness requirement intersects with any selected workflow filter. The `ready` and `intacct_ready` API flags select the same eligible bills.

## Verification

```sh
php app/export/tests/test_ap_dashboard.php
php app/export/tests/test_export_query.php
python3 app/export/tests/test_export_sql.py
node app/export/tests/test_ap_modules.mjs
python3 app/export/tests/test_ap_browser.py
python3 tests/test_http.py
```

The PHP and HTTP fixtures use PDO SQLite. Use a current Node runtime with ES-module syntax detection. Browser checks require Chromium, Composer dependencies and chart CDN access. Set `PHP_BIN` or `CHROMIUM_BIN` to choose the executables. An optional `EXPORT_REVIEW_SCREENSHOTS` directory captures desktop and mobile dashboard views.

Production queries use the existing Oracle connection and bind variables. The SQLite fixtures exercise the report and preview logic. Live Oracle verification requires the configured deployment.
