# Export Design

## Finance Dashboard and JSON Export Preview (Team 4)

| | |
|---|---|
| **Status** | Draft for review. Not implemented yet. |
| **Owner** | Prabhath Reddy, Rutvik, Mohan Babu |
| **Reviewers** | |
| **Module** | |
| **Related** | Team 4 brief; Sage Intacct AP Bills and Vendors API (contract still to be verified) |

## 1. Summary

Team 4 will build a read-only finance dashboard and an on-demand JSON preview for one approved invoice (as an AP Bill) and one active vendor. The dashboard uses a configurable data feeder and switchable chart adapters; its default loader reads a REST API, while a future server-side Oracle loader can supply the same data. Previews read local Oracle data only. Generating a preview never writes to the database, calls Sage Intacct, or changes an invoice's export status.

## 2. Goals and non-goals

### Goals

- **G1:** Signed-in users with permission can see invoice volume and spend, grouped by status and by vendor, with filters.
- **G2:** Signed-in users with permission can see a validated JSON preview for one approved invoice or one active vendor.
- **G3:** Missing or invalid local data and mappings show up as clear errors, before any future delivery work starts.

### Non-goals

- Logging in to Sage Intacct, sending requests to it, or simulating delivery. The dashboard's configured REST data source is separate from Sage Intacct delivery.
- Writing `EXPORTED`, `EXPORT_FAILED`, `INTACCT_BILL_ID`, or `EXPORTED_AT`.
- Delivery attempts, retries, idempotency, or tracking accepted/failed responses.
- Changing vendor or master-data rules, ingestion, or approval decisions.
- Saving previews to Oracle or to `storage/exports/`.

## 3. Background and current state

| Area | Current state | Gap |
|---|---|---|
| Export page | `public/export/index.php` is a placeholder that requires login and uses the shared Smarty layout. | No content or permission check. |
| Permissions | The `exports` permission object is registered. | The page does not check `exports.read`. |
| Schema | `VENDORS`, `GL_ACCOUNTS`, `INVOICES`, `INVOICE_ITEMS`, `APPROVAL_LOGS`. | No tables or migrations owned by export (none needed for v1). |
| DB access | `OracleDatabase::select()` is read-only and requires named binds. | None. |
| Sample data | 50 invoices (10 approved), 2 lines each; some vendors on hold; some GL accounts inactive. | Good enough for validation test cases. |

## 4. Architecture

```text
Browser dashboard: filters + library switcher
  │ HTTPS, session cookie
  ▼
Dashboard actions: auth + exports.read + validation
  │
  ▼
Server data feeder (configured loader)
  ├─ REST loader (default) → configured REST API
  └─ Oracle loader (future) → OracleDatabase::select() with named binds
  │
  └─ Standard dashboard data → browser → chart adapter registry
       ├─ Chart.js adapter → Chart.js
       └─ ECharts adapter → Apache ECharts

Preview actions → Preview service → Oracle reads → validator → transformer → JSON
```

### 4.1 Components

| Component | What it does | What it must not do |
|---|---|---|
| Controller | Authenticate, authorize, validate parameters, call a service, render HTML or JSON. | Contain SQL or transformation logic. |
| Query functions | Run fixed, reviewed SQL with named binds; return normalized rows or aggregates. | Interpolate request values; return extra PII. |
| Validator | Return every field-level issue it finds, labelled `LOCAL` or `CONTRACT`. | Throw away issues or "fix" data. |
| Transformer | Turn validated records into an associative array. Pure function. | Touch the DB or HTTP, or change state. |
| View / JS | Show cards, charts, filters, issues, and JSON as escaped text. | Act as the authorization layer. |

Shared dependencies: `app/common/view/web.php` (sessions, URLs, Smarty) and `app/common/auth/permissions.php`.

### 4.2 Dashboard feeder and chart adapters (proposed)

The two choices are independent: server configuration selects the data loader; a browser-side switcher selects the chart adapter. Charts and cards consume the feeder's normalized data, not a loader, API response, or database result directly. The preview service remains separate.

#### Data feeder and configuration

- The dashboard actions validate filters and authorize the request, then call a server-side feeder. The feeder selects a registered loader from a server configuration file, for example `dashboard.loader = rest`; `rest` is the default when omitted. Unknown loader names fail clearly rather than silently falling back.
- The REST loader calls a configured, read-only upstream REST API and maps its responses to the shared contract. Its endpoint and authentication are deployment configuration, kept server-side. The upstream contract and mapping must be verified; do not point the loader back at the dashboard actions themselves.
- A future Oracle loader implements the same loader interface and contract, running only on the server with read-only, reviewed SQL and named binds. It can reuse appropriate query functions after authorization and validation. Browser JavaScript never connects to Oracle or receives database credentials.
- Both loaders accept the same validated filters and return the same semantics, including empty results. The feeder validates normalized output and reports loader, network, or contract failures as errors, not empty successes. No automatic source change occurs on failure.

#### Shared dashboard contract

Proposed version 1 contract, independent of both source and chart library. The two datasets can be returned separately by the existing dashboard actions; the feeder presents the same row shapes regardless of loader.

```json
{
  "version": 1,
  "statusSummary": [
    { "status": "APPROVED", "count": 2, "total": "125.50", "currency": "USD" }
  ],
  "vendorSpend": [
    {
      "vendorId": 42,
      "vendorName": "Example vendor",
      "count": 2,
      "total": "125.50",
      "currency": "USD"
    }
  ]
}
```

Examples are illustrative, not actual finance data. `count` is a non-negative integer; `total` is a decimal string to preserve monetary precision, and `currency` identifies its currency. Do not combine different currencies into one total: return separate currency groups or reject an unsupported aggregation. Status and vendor identifiers must be stable. Empty datasets are empty arrays. Confirm the currency and aggregation rules with the data owner before implementation.

`statusSummary` uses date range and vendor filters; `vendorSpend` uses date range, status, and limit. Preserve the existing validated date and limit conventions. Define the upstream mapping and response version explicitly; reject missing, malformed, or incompatible fields rather than guessing. The browser may convert totals to numbers for plotting only with an explicit precision and range check, retaining the decimal string for display.

#### Chart adapter and runtime switching

A chart adapter exposes a common lifecycle such as `render(container, data, options)`, `update(data, options)`, and `destroy()`. The Chart.js and Apache ECharts adapters translate the same normalized status and vendor data into their own configurations; neither fetches data or chooses a loader. The dashboard owns filters, current data, chart intent, and an adapter registry.

1. The user chooses Chart.js or Apache ECharts in a labeled, keyboard-accessible library switcher. This selection is independent of the configured loader.
2. On switch, destroy the old chart instance and its listeners, then render the new adapter using the already-loaded data and current filters. Do not refetch or change the source merely because the library changed.
3. On filter changes, fetch normalized data through the dashboard actions and update the active adapter. Prevent stale responses from overwriting newer selections. Show loading, empty, and error states consistently across adapters; a rendering failure is visible and must not silently change the source.

#### Extension path

- **Oracle loader later:** Implement the loader interface on the server, map bound aggregate queries to the shared contract, register the loader, and select it in configuration. Verify authorization, filter parity, currency behavior, and contract tests against REST. No chart changes are required.
- **Future chart library:** Implement the adapter lifecycle and data mapping, register it in the adapter registry, and add its switcher option. Verify equivalent labels, values, empty/error handling, and cleanup against shared fixtures. No loader changes are required.

## 5. Authorization

1. Every page and action needs an active signed-in session.
2. Every dashboard and preview action needs `exports.read`, checked on the server before any query or transform runs.
3. When access is denied, use the app's standard unauthenticated or forbidden behavior. Hiding a menu item is not access control.
4. Any future permission that changes data (for example, `exports.deliver`) gets its own design and workflow.

## 6. Dashboard

### 6.1 Views (v1)

| View | Output | Filters |
|---|---|---|
| Status cards | Invoice count and total amount for each status. | Date range, vendor. |
| Vendor spend | Total amount and invoice count for each vendor. | Date range, status. |
| Status chart | Chart-ready `{status, count}` series. | Date range, vendor. |

Candidates for later: spend by GL account, oldest pending invoice, totals by age bucket, approval turnaround (from `APPROVAL_LOGS`, counting only invoices with both submitted and approved events), and extraction-confidence distribution.

### 6.2 Proposed actions (to confirm)

| Action | Method | Parameters | Response |
|---|---|---|---|
| `dashboard` | GET | None. | HTML page. |
| `status-summary` | GET | `from`, `to`, `vendor_id`. | `{ version: 1, statusSummary: [{status, count, total, currency}] }` |
| `vendor-spend` | GET | `from`, `to`, `status`, `limit`. | `{ version: 1, vendorSpend: [{vendorId, vendorName, count, total, currency}] }` |
| `preview-invoice` | GET | `invoice_id`. | `{ ok, issues[], payload? }` |
| `preview-vendor` | GET | `vendor_id`. | `{ ok, issues[], payload? }` |

Filter changes call the dashboard JSON actions through the feeder, so the page does not reload. Each action returns its named dataset in the versioned shared contract; preview actions retain their separate response shape.

### 6.3 Query rules

- SQL is fixed and reviewed. Every user value goes through a named bind. Identifiers are never built from input.
- Dates must be `YYYY-MM-DD`, with `from <= to`. Proposed convention: `from` is inclusive and `to` is exclusive (`< to + 1 day`). Apply it the same way everywhere and document it.
- `status` is checked against an allow-list of known statuses. `vendor_id` must be a positive integer.
- Result sizes are capped (for example, `limit` defaults to 20 for vendor spend, with a server-side maximum).
- Return aggregates only. Never return extraction JSON, tax IDs, source filenames, or other details the dashboard doesn't need.
- No matching rows is a valid empty result. A database error is an error response, never an empty "success".

## 7. Previews

### 7.1 AP Bill preview flow

1. Validate `invoice_id`.
2. Load the invoice, its vendor, its lines, and the GL accounts those lines reference, using bound IDs.
3. Validate (section 7.3). If any blocking issue exists, return the issues and no payload.
4. Transform to the AP Bill shape (provisional until section 7.4 is resolved).
5. Encode with `JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR` and display it. Nothing is sent.

### 7.2 Vendor preview flow

1. Validate `vendor_id` and load the vendor and its mapping data.
2. The vendor must be active. If it isn't, report its status clearly and don't substitute other data.
3. Validate the mappings, transform, encode, and display. No local vendor record is created or updated.

### 7.3 Validation rules

| Code | Rule | Applies to | Category |
|---|---|---|---|
| `INVOICE_NOT_APPROVED` | Invoice status must be `APPROVED`. | AP Bill. | `LOCAL` |
| `VENDOR_MAPPING_MISSING` | Vendor must have the required external mapping. | Both. | `LOCAL` |
| `VENDOR_INACTIVE` | Vendor must be active. | Both. | `LOCAL` |
| `VENDOR_ON_HOLD` | Behaviour still open; see [Open decisions](#open-decisions). | AP Bill. | `LOCAL` |
| `GL_MAPPING_MISSING` | Every line needs a GL account. | AP Bill. | `LOCAL` |
| `GL_INACTIVE` | The GL account a line references must be active. | AP Bill. | `LOCAL` |
| `REQUIRED_FIELD_MISSING` | Required invoice, line, currency, or date value is present and valid. | Both. | `LOCAL` |
| `TOTAL_MISMATCH` | Header total matches the line totals (exact rule to confirm). | AP Bill. | `LOCAL` |
| `CONTRACT_UNVERIFIED` | Field mapping not yet confirmed against the approved contract. | Both. | `CONTRACT` |

Rules:

- Report all the issues found, not just the first one.
- Never skip a line, invent an external ID, or return a partial payload that looks valid.
- Each issue carries `code`, `field` (for example, `lines[2].gl_account`), and `message`.

Example issue response:

```json
{
  "ok": false,
  "issues": [
    {
      "code": "GL_INACTIVE",
      "category": "LOCAL",
      "field": "lines[1].gl_account",
      "message": "GL account is inactive."
    },
    {
      "code": "VENDOR_ON_HOLD",
      "category": "LOCAL",
      "field": "vendor",
      "message": "Vendor is on hold."
    }
  ]
}
```

### 7.4 External contract boundary (phase 2)

The Sage Intacct AP Bills and Vendors request fields must be verified against an approved, current source before either transformer is finalized. The endpoint paths in the team brief are leads to follow up, not a field-level contract.

- Keep the external-to-local field mapping in a single explicit table in code, separate from database column names.
- Until the contract is confirmed, previews carry a `"_preview": { "contract": "PROVISIONAL" }` marker, and the UI shows a "Not ready to send" banner.
- Don't guess fields, enum values, date formats, or nested shapes.

## 8. Persistence and delivery boundary

- v1 previews are generated on demand and displayed only. Nothing is saved to Oracle or to `storage/exports/`.
- If downloads are needed later, stream the file to the authorized user. A downloaded file is not evidence of delivery.
- Live integration needs its own design covering contract versioning, authentication, idempotency, retries, response capture, audit retention, and state transitions. Only that workflow may write `EXPORTED`, `EXPORT_FAILED`, `INTACCT_BILL_ID`, or `EXPORTED_AT`.

## 9. Error handling, security, and privacy

- Validate IDs and filters before touching the database, and bind every value.
- A JSON encoding failure is returned as an explicit `PREVIEW_ENCODING_FAILED` error.
- Smarty templates escape output. JSON is shown inside `<pre>` as escaped text, never inserted as HTML.

## 10. Testing strategy

| Area | Test cases |
|---|---|
| Filters | Valid ranges; `from > to` rejected; bad date format rejected; unknown status rejected; SQL-injection strings bound safely with SQL structure unchanged. |
| Empty and error | No-match filters return an empty data set; a simulated DB failure returns an error, not an empty success. |
| AP Bill preview | Approved, valid invoice gives a payload; non-approved invoice gives `INVOICE_NOT_APPROVED`; inactive GL (sample data) gives `GL_INACTIVE`; vendor on hold behaves as decided; total mismatch is caught. |
| Vendor preview | Active vendor gives a payload; inactive vendor gives `VENDOR_INACTIVE`; missing mapping is reported. |
| Encoding | Payload that can't be encoded gives an explicit error. |
| No side effects | DB row snapshot is the same before and after a preview; no outbound HTTP; `INTACCT_BILL_ID` and `EXPORTED_AT` stay unchanged. |
| Transformer | Unit tests confirm it is pure and deterministic (same input, same output). |

### Dashboard flexibility tests

- Contract fixtures cover REST mapping, missing or malformed fields, decimal precision, currency grouping, empty datasets, and upstream failures. With no loader configured, REST is used; an unknown loader fails clearly. A mock alternate loader exercises the same contract without implementing Oracle now.
- Both adapters receive identical fixtures and render equivalent labels and values. Switching libraries preserves data, filters, and loader selection without a network request; repeated switches destroy old instances and listeners. Filter updates and out-of-order responses are handled correctly.
- Verify server authorization before feeder access, no Oracle credentials or database connections in browser code, and that failures are not presented as empty results. When an Oracle loader is added, run shared contract and filter tests against it, including bound queries.

## 11. Implementation plan

| # | Milestone | Done when |
|---|---|---|
| 1 | Add `exports.read` checks on the page and all actions. | Authorization tests pass. |
| 2 | Define and validate the versioned shared dashboard contract, configuration, and default REST loader; build status cards through the feeder. | Cards render, including empty. |
| 3 | Map vendor-spend data and validated filters through the REST loader; document the future server-side Oracle loader. | Contract and filter tests pass; Oracle extension path is documented. |
| 4 | Implement Chart.js and ECharts adapters, adapter registry, runtime switcher, and filter updates. | Both render the same data; switching preserves source and filters without refetching. |
| 5 | Confirm the authoritative AP Bill and Vendor contracts. | Approved source linked here. |
| 6 | Validator and pure transformers. | Preview tests pass. |
| 7 | Full test suite, including the no-side-effect checks. | All acceptance criteria met. |

## 12. Acceptance criteria

- [ ] The export page and every action require login and `exports.read`.
- [ ] Dashboard queries are read-only and bound, and handle no data safely.
- [ ] Date, vendor, and status filters work and cannot change SQL structure.
- [ ] Only an `APPROVED` invoice produces an AP Bill preview.
- [ ] Only an active vendor produces a vendor preview.
- [ ] Missing mappings and invalid values produce actionable, field-level errors.
- [ ] Preview JSON is encoded correctly and displayed as text.
- [ ] Previews make no DB writes, no external requests, and no status changes.
- [ ] External fields stay provisional until checked against an approved contract.
- [ ] A configured feeder defaults to REST and returns the versioned shared dashboard contract; loader and contract failures are explicit.
- [ ] Chart.js and ECharts adapters render the same normalized data. Switching at runtime preserves filters and source without refetching.
- [ ] The Oracle loader extension path keeps all database access on the server, and a future chart library can be added through a new registered adapter.

## Open decisions

- Confirm currency and aggregation behavior with the data owner before implementation.
- Confirm the authoritative, current Sage Intacct AP Bills and Vendors contracts before finalizing either transformer.
- Decide how an AP Bill preview should behave when its vendor is on hold.
- Confirm the exact rule for comparing header totals with line totals.
- Confirm proposed dashboard action names, response shapes, date-boundary convention, and server-side result limit.
