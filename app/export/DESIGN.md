# Finance dashboard design and review

## Project context and scope

IntelliFlow Hub uses PHP, Oracle OCI8, Smarty and vanilla JavaScript. Master data, ingestion and approvals supply
records; Export owns read-only analytics and future approved-record payload previews. This document describes the
compact vendor-spend views. See [Accounts Payable reporting](README.md#accounts-payable-reporting) for the full report.

## Implemented flow

```mermaid
flowchart LR
    Config[PHP public configuration] --> Feeder[Data feeder registry]
    Feeder --> Loader[Selected loader: REST by default]
    Loader --> API[Authenticated read-only API]
    API --> Oracle[Oracle aggregate query]
    Feeder --> Validate[Validate normalized USD contract]
    Validate --> Model[Shared spend analysis model]
    Model --> UI[Metrics and accessible table]
    Model --> Consumer[Selected chart consumer]
    Consumer --> ECharts[Apache ECharts]
    Consumer --> ChartJS[Chart.js]
```

`data_config.php` selects a loader and its public options. `dashboard_config.php` selects the overview renderer
and the available library labels. Two server-rendered views have stable URLs under `export/index.php`:
no query for the compact Chart.js overview and `?view=echarts` for the detailed ECharts studio.
The old `?view=chartjs` URL is an alias for the overview.
The entry point allowlists the view and enforces export read permission before rendering.
One Smarty template shares the controls and tables while selecting detail sections and distinct visual styles.

The overview preselects Chart.js and the detailed studio preselects ECharts. **Load Charts** requests the selected
engine on demand. The loader caches the CDN script for the lifetime of the page. Switching prepares the replacement
from the existing results before destroying the previous charts. Status changes go through the feeder.
Vendor filtering uses the current response. Refresh provides recovery after a data request failure.
Requests use cancellation and a sequence guard so a stale response cannot overwrite a newer filter selection.
A ResizeObserver updates charts when their container changes size.

## Feeder contract and Oracle extension

Every loader returns `{ currency: "USD", vendors: [{ vendorId: "1", vendor: "Example", amount: 123.45 }] }`.
Vendor IDs are unique nonempty strings; names are nonblank; amounts are finite nonnegative numbers.
The feeder rejects invalid currency, invalid rows, duplicate IDs and non-finite aggregate totals.
Empty data remains empty. Zero-value vendors have zero shares; allocation and concentration charts explain
that no positive value is available instead of suggesting a meaningful distribution.

A loader receives `(settings, filters, context)`, where `filters.status` is empty or a permitted invoice status,
and `context.signal` supports cancellation. Register a loader in or statically imported by `data-feeder.js`, then select
its name and options in `data_config.php`. For example:

```js
registerDataLoader("oracle-report", async (settings, filters, { signal }) => {
  const url = new URL(settings.url, document.baseURI);
  if (url.origin !== window.location.origin) throw new Error("Expected a same-origin report endpoint.");
  if (filters.status) url.searchParams.set("status", filters.status);
  const response = await fetch(url, { credentials: "same-origin", signal });
  if (!response.ok) throw new Error("Oracle report request failed.");
  return response.json(); // Endpoint must return the normalized contract.
});
```

Configure `['loader' => 'oracle-report', 'oracle-report' => ['url' => '../api/index.php/export/oracle-report']]`
only after implementing that protected endpoint. The example endpoint is an extension example, not an existing route.
Oracle queries and credentials stay on the server. The default REST endpoint already reads Oracle through the
shared database wrapper. Its SQL sums invoice totals by vendor ID/name, binds currency/status and avoids line-item
joins that would duplicate invoice totals. Alternative loaders must preserve filtering and authorization semantics.

## Consumer contract

The neutral model owns ranking, top-five-plus-Other grouping, percentages and cumulative shares. It preserves the
input array. Detailed rankings retain every selected vendor; only the overview ranking is limited to five.
The consumer factory `(container, model, { kind, overview })` supports `ranking`, `allocation` and `concentration`
and returns `destroy()` and `resize()`. Add a factory using `registerChartAdapter`, load its dependency, and add its
label to `dashboard_config.php`. The page and data loader need no library-specific option logic.

Apache ECharts renders allocation as a ring on the overview and a treemap on detailed pages. Chart.js renders it
as a doughnut. Both render ranked bars and a cumulative-percentage line. Detail rankings use ECharts zoom or
Chart.js row height plus panel scrolling to keep long vendor lists readable. Allocation includes Other so percentages
always represent the full selected total. Cumulative share uses vendor rank, explicitly not time.

The pinned CDN versions remain ECharts 5.6.0 and Chart.js 4.4.8. Adapter lifecycle and chart sizing follow the
[ECharts container guide](https://echarts.apache.org/handbook/en/concepts/chart-size/); share rendering follows
[Chart.js doughnut documentation](https://www.chartjs.org/docs/latest/charts/doughnut.html).

## Review findings and changes

| Finding in the starting code | Change |
| --- | --- |
| Both libraries draw the same bar chart on a single page | Added a Chart.js overview and an ECharts detailed studio, treemap/doughnut allocation, cumulative-share analysis and different page treatments |
| Sorting, presentation and statistics are coupled to the page | Added a library-independent chart model |
| Extending loaders/consumers requires editing private registry objects | Added explicit registration functions with duplicate protection |
| Feeder lookup accepts inherited object keys | Added a null-prototype registry and own-property lookup |
| Every row can be valid while duplicate vendor IDs or an overflowing total corrupt the analysis | Added cross-row contract validation |
| Only window resizing updates chart dimensions | Observe the dashboard container with a resize fallback |
| Superseded requests continue running and failed requests lack a dedicated retry control | Added cancellation, retained stale-response guards and a Refresh data button |
| README links to a missing design document | Added this design and updated the implementation/extension instructions |

## Recommended next improvements

1. Add date-range, invoice-count, workflow-status and aging aggregates through separate normalized contracts. Current
   vendor totals cannot support honest month-by-month trends or approval-turnaround charts.
2. Add server-side vendor search/pagination for larger datasets; a full vendor table and select are appropriate only
   while data volume is modest. Profile the Oracle query before selecting indexes or caches.
3. Agree on whether finance reviewers want approved-only totals by default. The current default remains all statuses
   and the UI labels the selected status explicitly.
4. Review CDN availability and integrity requirements when deploying. The application uses version-pinned CDN scripts
   and fetches only the engine requested through **Load Charts**.
5. Implement approved-invoice and vendor JSON previews separately from analytics, with validation and no state changes.
   Validate the current Intacct contract before defining payload fields or implementing delivery.

## Verification boundaries

Unit/contract checks cover both adapters, custom registration, lifecycle cleanup, alternate loaders, cancellation
propagation, top-five grouping, totals and zero/empty data. PHP/SQL tests cover the response shape and bound aggregate
query using test stand-ins. HTTP route tests cover page selection, initial renderer and invalid view rejection when
Smarty and PDO SQLite are installed. A real Oracle session is required to verify the production login and database path.
