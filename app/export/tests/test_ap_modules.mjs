import assert from "node:assert/strict";
import { createChartHistory } from "../../../public/assets/export/ap/chart-history.js";
import { readFileSync } from "node:fs";
import { buildChartData } from "../../../public/assets/export/ap/chart-data.js";
import { initialState, applyReportChanges, queryParams } from "../../../public/assets/export/ap/filters.js";
import { readReportState, reportKey } from "../../../public/assets/export/ap/report-state.js";
import { createDataFeeder, registerDataLoader, validateReport } from "../../../public/assets/export/ap/data-feeder.js";

const state = { ...initialState, currency: "USD" };
const report = { currency: "USD", summary: { INVOICE_COUNT: 4, VENDOR_COUNT: 0, READY_COUNT: 0, EXCEPTION_COUNT: 0, GL_COUNT: 0, LINE_COUNT: 0, VENDOR_SETUP_COUNT: 0, REVIEW_COUNT: 0, AGING_COUNT: 0, RETRY_COUNT: 0, TOTAL_VALUE: 0, LINE_VALUE: 0 }, invoices: [], page: 1, pages: 1, cycle: { TIMED_APPROVALS: 0, MEDIAN_APPROVAL_DAYS: null },
  statuses: [], workflow: [], currencyMix: [], vendors: [], accounts: [], options: { currencies: [], vendors: [], accounts: [] },
  trend: [{ PERIOD_START: "2026-10-01", STATUS: "EXPORTED", INVOICE_COUNT: 1 },
    { PERIOD_START: "2026-12-01", STATUS: "APPROVED", INVOICE_COUNT: 2 },
    { PERIOD_START: "2026-12-01", STATUS: "DRAFT", INVOICE_COUNT: 1 }] };
const model = buildChartData(report, state).trend;
assert.deepEqual(model.rows.map(row => row.label), ["2026-10", "2026-11", "2026-12"]);
assert.deepEqual(model.series.map(series => series.values), [[1, 0, 0], [0, 0, 2], [0, 0, 1]]);
assert.deepEqual(model.series.map(series => series.filter.stage), ["exported", "approved", "open"]);
assert.equal(buildChartData(report, { ...state, from: "2000-01-01", to: "2026-12-31" }).trend.rows.length, 120);
assert.equal(buildChartData(report, { ...state, from: "2000-01-01", to: "2026-12-31" }).trend.limited, true);
const restored = readReportState("currency=USD&vendor=12&stage=approved&page=2&engine=d3&sort=amount&vendorSort=value", "chartjs", ["chartjs", "echarts", "d3"]);
assert.equal(restored.vendor, "12"); assert.equal(restored.stage, "approved"); assert.equal(restored.page, 2); assert.equal(restored.engine, "d3");
assert.equal(readReportState("engine=__proto__&page=-2&vendor=bad", "chartjs", ["chartjs"]).engine, "chartjs");
assert.equal(reportKey(state), reportKey({ ...state, page: 2, sort: "amount" }), "Paging must reuse the report");
assert.notEqual(reportKey(state), reportKey({ ...state, vendor: "2" }));
applyReportChanges(restored, { status: "DRAFT" }); assert.equal(restored.stage, "");
assert.equal(queryParams({ ...state, vendorSort: "value" }).get("vendor_order"), "value");
assert.throws(() => validateReport({ ...report, currencyMix: [{ CODE: "bad code" }] }), /Invalid dashboard/);
assert.throws(() => validateReport({ ...report, summary: { INVOICE_COUNT: 4 } }), /Invalid dashboard/);
assert.throws(() => validateReport({ ...report, page: 0 }), /Invalid invoice-page/);
let signalSeen;
registerDataLoader("fixture", options => {
  assert.equal(options.marker, 7);
  return { async loadReport(params, signal) { signalSeen = signal; return report; },
    async loadInvoices() { return { invoices: [], page: 1, pages: 1, total: 0 }; },
    async loadInvoice() { return { invoice: { INVOICE_ID: "1", INVOICE_NUMBER: "B1", VENDOR_NAME: "Vendor", STATUS: "DRAFT", CURRENCY_CODE: "USD", TOTAL_AMOUNT: "12.50", SUBTOTAL_AMOUNT: "12.50", TAX_AMOUNT: 0, READY_FOR_EXPORT: 0, VENDOR_SETUP_REQUIRED: 0, HAS_EXCEPTION: 0 }, items: [], history: [] }; },
    async downloadCsv() { return new Blob(["Invoice ID\n1"]); } };
});
const loader = await createDataFeeder({ loader: "fixture", settings: { marker: 7 } });
const controller = new AbortController();
assert.equal(await loader.loadReport(new URLSearchParams(), controller.signal), report);
assert.equal(signalSeen, controller.signal);
assert.equal((await loader.loadInvoices()).total, 0);
assert.equal((await loader.loadInvoice("1")).invoice.INVOICE_ID, "1");
assert.ok(await loader.downloadCsv() instanceof Blob);
await assert.rejects(createDataFeeder({ loader: "toString" }), /Unknown data loader/);
assert.throws(() => registerDataLoader("fixture", () => {}), /already registered/);
globalThis.document = { baseURI: "https://example.test/mini/export/index.php" };
globalThis.location = { origin: "https://example.test" };
await assert.rejects(createDataFeeder({ loader: "rest", settings: { url: "https://other.test/report" } }), /same origin/);
let requested;
globalThis.fetch = async (url, settings) => { requested = [url, settings]; return { ok: true, headers: { get: () => "application/json" }, json: async () => report }; };
const rest = await createDataFeeder({ loader: "rest", settings: { url: "../api/index.php/export" } });
await rest.loadReport(new URLSearchParams("currency=USD"), controller.signal);
assert.equal(requested[0], "https://example.test/mini/api/index.php/export/dashboard?currency=USD");
assert.equal(requested[1].signal, controller.signal);
assert.equal(requested[1].credentials, "same-origin");
let chartConfig;
globalThis.document = { createElement: () => ({ remove() {}, append() {}, setAttribute() {}, style: {} }) };
globalThis.Chart = class { constructor(canvas, options) { chartConfig = options; } destroy() {} resize() {} };
const { renderChart } = await import("../../../public/assets/export/ap/charts/chartjs.js");
let clicked;
renderChart({ append() {}, classList: { add() {} } }, model, filter => { clicked = filter; });
chartConfig.options.onClick({}, [{ index: 2, datasetIndex: 1 }]);
assert.deepEqual(clicked, { from: "2026-12-01", to: "2026-12-31", stage: "approved" });
// Exercise the real chart-manager state machine with only its external renderer/loading mocked.
let managerSource = readFileSync(new URL("../../../public/assets/export/ap/charts/manager.js", import.meta.url), "utf8")
  .replace('import { loadChartLibrary } from "../../chart-loader.js";', 'const loadChartLibrary = async () => {};')
  .replace('import { pointLabel } from "../chart-data.js";', 'const pointLabel = row => row.label;')
  .replaceAll(/adapter: \(\) => import\("\.\/[a-z]+\.js"\)/g, 'adapter: async () => ({ renderChart: globalThis.mockRender })');
class Element {
  constructor(tag = "div") { this.tag = tag; this.children = []; this.value = ""; this.dataset = {}; this.classList = { remove() {} }; }
  get options() { return this.children; }
  replaceChildren(...items) { this.children = items; if (this.tag === "select") this.value = items[0]?.value ?? ""; }
  append(...items) { this.children.push(...items); } add(item) { this.children.push(item); }
  addEventListener() {} setAttribute() {} remove() {}
  closest() { return { querySelector: () => ({ textContent: "Vendor" }) }; }
}
globalThis.document = { createElement: tag => new Element(tag) };
globalThis.Option = class { constructor(label, value) { this.textContent = label; this.value = value; } };
globalThis.window = { addEventListener() {} };
const elements = { ".ap-plot": new Element(), ".ap-chart-note": new Element(), ".ap-chart-options": new Element() };
let oldClick;
globalThis.mockRender = (container, model, select) => { oldClick = select; return { destroy() {}, resize() {} }; };
const { createChartManager } = await import("data:text/javascript;base64," + Buffer.from(managerSource).toString("base64"));
const accepted = [];
const manager = createChartManager([{ dataset: { widget: "vendor" }, querySelector: key => elements[key] }], new Element("select"), new Element(), filter => accepted.push(filter), () => {});
manager.update({ vendor: { kind: "vendor", rows: [{ label: "Vendor", value: 1, filter: { vendor: "1" } }], format: String } }, false);
await new Promise(resolve => setTimeout(resolve, 0));
assert.equal(typeof oldClick, "function");
manager.pending(); oldClick({ vendor: "1" });
assert.deepEqual(accepted, [], "Pending reports must invalidate old chart click handlers");
assert.equal(elements[".ap-plot"].dataset.pending, "true");
console.log("Feeder contracts, custom source, URL state, zero periods, segment drill-down and stale-chart regressions passed.");

const undo = createChartHistory(["vendor", "currency", "status", "flag", "stage", "from", "to"]);
const original = { vendor: "", currency: "USD", status: "", flag: "", stage: "", from: "", to: "" };
const vendorSelected = { ...original, vendor: "12" };
undo.record("vendor", original, vendorSelected);
const otherChartSelected = { ...vendorSelected, status: "APPROVED" };
assert.deepEqual(undo.back("vendor", otherChartSelected), { vendor: "" });
assert.equal(otherChartSelected.currency, "USD");
assert.equal(otherChartSelected.status, "APPROVED");
undo.record("vendor", original, vendorSelected);
const secondVendor = { ...vendorSelected, vendor: "34" };
undo.record("vendor", vendorSelected, secondVendor);
assert.deepEqual(undo.back("vendor", secondVendor), { vendor: "12" });
assert.equal(undo.canGoBack("vendor", vendorSelected), true);
assert.equal(undo.canGoBack("vendor", { ...vendorSelected, vendor: "99" }), false, "Manual replacements must not be overwritten");
assert.equal(undo.back("vendor", { ...vendorSelected, vendor: "99" }), null);
assert.deepEqual(undo.back("vendor", vendorSelected), { vendor: "" });
undo.record("vendor", original, original);
assert.equal(undo.canGoBack("vendor", original), false, "Unchanged points do not create undo steps");
undo.record("trend", original, { ...original, from: "2026-12-01", to: "2026-12-31", stage: "approved" });
assert.deepEqual(undo.back("trend", { ...original, from: "2026-12-01", to: "2026-12-31", stage: "approved" }), { from: "", to: "", stage: "" });
undo.record("vendor", original, vendorSelected); undo.clear();
assert.equal(undo.canGoBack("vendor", vendorSelected), false);
console.log("Per-chart Back history: independent fields, repeated drill-down, conflicts, date/stage restoration and clearing passed.");

const valueReport = { ...report, workflow: [
  { WORKFLOW: "READY", INVOICE_COUNT: 1, TOTAL_VALUE: 110 },
  { WORKFLOW: "PENDING_APPROVAL", INVOICE_COUNT: 1, TOTAL_VALUE: 45 },
] };
assert.deepEqual(buildChartData(valueReport, { ...state, approvalMode: "value" }).approval.rows.map(row => row.value), [110, 45]);
const mixedValue = buildChartData({ ...valueReport, currency: "all" }, { ...state, currency: "all", approvalMode: "value" }).approval;
assert.deepEqual(mixedValue.rows, []);
assert.match(mixedValue.emptyMessage, /Choose a currency/);
assert.equal(readReportState("approvalMode=value", "chartjs", ["chartjs"]).approvalMode, "value");
console.log("Workflow value mode uses amounts, preserves currency-selection intent, and never sums mixed currencies.");
