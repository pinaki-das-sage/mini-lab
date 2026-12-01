<!--
Purpose: Gives Team 4 a practical onboarding brief, starter tasks, and completion criteria for the Finance Dashboard and Export module.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 4 brief — Finance Dashboard and Export

The team page is currently a placeholder. Login, Smarty views, the Oracle schema, and user permissions are shared foundations; dashboards and payload previews remain to be implemented. Enforce the applicable registered `exports` permissions in server-side actions.

## Your mission

Turn approved local invoice data into useful finance views and reviewable Sage Intacct-ready JSON previews. In this mini-project, generating JSON is not the same thing as sending or exporting it.

## You own

- Read-only finance dashboard queries and API endpoints for charts.
- Vanilla JavaScript visualization, optionally using Chart.js from a CDN.
- Transformation of approved local vendor/invoice/line data into payload preview objects.
- Clear separation of payload generation, validation, preview, and later delivery status.

## You do not own

- Vendor/GL master-data rules (Team 1).
- Source document upload and extraction accuracy (Team 2).
- Approval decisions or audit event creation (Team 3).
- Live Sage Intacct authentication or HTTP posting in the Day 1 mini-project.

## Day 1 starting points

1. Run the migrations with sample data as described in the [README](../../README.md) and examine the different invoice statuses.
2. Read the relevant migrations for `VENDORS`, `INVOICES`, `INVOICE_ITEMS`, and `APPROVAL_LOGS` under [database](../../database).
3. Build one simple number card: count and total value of invoices by status.
4. Add a vendor-spend view using a bound date range and vendor filter.
5. Create one JSON preview from a single `APPROVED` invoice without changing its database status.

## Suggested dashboard backlog

| Order | Task | Learning focus | Deliverable |
| --- | --- | --- | --- |
| 1 | Status and total-amount cards | SQL aggregation | Four or more headline metrics |
| 2 | Spend by vendor | joins and grouping | Table plus bar chart |
| 3 | Invoices by processing status | chart-ready JSON endpoint | Pie/doughnut or bar chart |
| 4 | Approval turnaround | timestamp calculations | Average time from submitted to approved |
| 5 | Date/vendor/status filters | bound queries and Fetch API | Interactive dashboard filters |
| 6 | One-bill payload preview | pure data transformation | Pretty-printed, validated JSON |
| 7 | Vendor payload preview | field mapping discipline | Pretty-printed vendor JSON |

## Payload-preview rules

- Start from an `APPROVED` invoice joined to its vendor and items; reject any other state for bill preview.
- Keep the transformer a pure PHP function: input database record(s), output an associative array. It must not make HTTP calls or modify database state.
- Include a small validation layer that reports missing local mapping fields before JSON is shown.
- Use `json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)` and handle encoding exceptions.
- Confirm the current Sage Intacct REST schema for `/v1/purchasing/bills` and `/v1/accounts-payable/vendors` with an approved source before naming final request fields. Do not invent unsupported fields from memory.
- Do not set `INTACCT_BILL_ID`, `EXPORTED_AT`, or `STATUS = 'EXPORTED'` when merely previewing JSON.

## Suggested dashboard metrics

- Invoice count and total amount by workflow status.
- Approved-but-not-exported invoice count and value.
- Spend by vendor and by GL account.
- Oldest pending invoice and value by age bucket.
- Average approval turnaround time for invoices that have both submitted and approved events.
- Extraction-confidence distribution, once Team 2 begins storing it.

## Definition of done

- Dashboard queries use named binds for all filters and do not expose raw Oracle errors to the browser.
- Charts handle no-data results and changing filters without a page reload.
- A user can preview valid JSON for one approved invoice and one active vendor.
- A missing mapping ID or line-item GL code produces an actionable validation message, not malformed JSON.
- The team can explain why preview, attempted delivery, accepted delivery, and failed delivery must be separate future states.

## Questions to resolve together

- Which dashboard metrics are most useful to the cohort's finance reviewer persona?
- Where will the authoritative, current Intacct REST request schemas be obtained before live integration work begins?
- What idempotency, retry, and response-audit approach will be required if delivery becomes part of the project? This is intentionally out of Day 1 scope.
