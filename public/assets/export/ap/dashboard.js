import { buildChartData, money, number } from "./chart-data.js";
import { createChartHistory } from "./chart-history.js";
import { createChartManager } from "./charts/manager.js";
import { createInvoiceDetails } from "./details.js";
import { createDataFeeder } from "./data-feeder.js";
import { readReportState, writeReportState, reportKey } from "./report-state.js";
import { applyReportChanges, describeFilterChange, filterKeys, initialState,
  queryParams, quickRange, sharedReportFilters, syncFilters, updateOptions } from "./filters.js";
import { button, renderInsights, renderInvoices, renderKpis, tableMessage } from "./tables.js";
import { createToast } from "./toast.js";

const dashboard = document.querySelector("#ap-dashboard");
const get = id => dashboard.querySelector("#ap-" + id);
const form = get("filters");
const billForm = get("bill-filters");
const billWorkflow = billForm.elements.workflow;
let billVendor = "";
const chips = get("chips");
const rows = get("rows");
const message = get("message");
const csv = get("csv");
const previous = get("back");
const next = get("next");
const config = JSON.parse(dashboard.dataset.feeder);
const state = readReportState(location.search);
const exportLink = document.querySelector("[data-export-link]");
const exportUrl = new URL(exportLink.href);
const notify = createToast(get("toast"), get("toast-text"), get("toast-announcement"), get("toast-close"));
const feeder = createDataFeeder(config);
let result;
let loadedKey;
let downloadParams;
let request;
let csvRequest;
const chartHistory = createChartHistory(filterKeys);
function syncExportLink() {
  exportUrl.search = sharedReportFilters(state).toString();
  exportLink.href = exportUrl.href;
}
function remember(replace = false) {
  writeReportState(state, replace);
  syncExportLink();
}
const chartManager = createChartManager(
  dashboard.querySelectorAll("[data-widget]"), get("chart-state"), selectChart,
  { canGoBack: kind => chartHistory.canGoBack(kind, state), onBack: backChart },
);
const period = get("period");
const measure = get("approval-mode");
const workflowCurrency = get("workflow-currency");
const vendorSort = get("vendor-sort");
const openInvoice = createInvoiceDetails(get("detail"), async (id, signal) => (await feeder).loadInvoice(id, signal), id => {
  const url = new URL(exportUrl);
  url.searchParams.set("invoice", id);
  return url.href;
});

function setMessage(value, error = false) {
  message.textContent = value;
  message.dataset.error = String(error);
}
function showCharts() {
  if (result) {
    const models = buildChartData(result, state);
    chartManager.update(models, result.trendLimited || models.trend.limited);
  }
}
function selectChart(changes, kind) {
  const before = { ...state };
  changeFilters(changes);
  chartHistory.record(kind, before, state);
  chartManager.syncBackButtons();
}
function backChart(kind) {
  const changes = chartHistory.back(kind, state);
  if (!changes) return;
  const previous = { ...state, ...changes, page: 1 };
  restore(new URLSearchParams(previous), true, "Previous chart filters restored");
  remember();
}
function filterBills(changes, notice) {
  changeFilters(changes, notice);
  get("invoice-title").focus();
}
function selectedBillWorkflow() {
  if (state.flag === "ready") return "ready";
  if (state.status === "EXTRACTED" && !state.flag) return "extracted";
  return state.status || state.flag || state.stage ? "dashboard" : "";
}
function syncDashboardFilters() {
  syncFilters(form, chips, state, changeFilters);
  billWorkflow.value = selectedBillWorkflow();
}
function showTable(data, total = Number(data.summary?.INVOICE_COUNT ?? data.total)) {
  renderInvoices(rows, data, openInvoice);
  get("result-count").textContent = number(total) + (total === 1 ? " bill" : " bills");
  get("page").textContent = total ? "Page " + number(data.page) + " of " + number(data.pages) : "";
  previous.disabled = data.page <= 1;
  next.disabled = data.page >= data.pages;
  csv.disabled = total === 0;
}
function showResults(data) {
  updateOptions(form, data.options, state);
  const vendor = billForm.elements.vendor;
  const selectedVendor = vendor.value;
  const vendorOptions = [...form.elements.vendor.options].slice(1).map(option => option.cloneNode(true));
  if (selectedVendor && !vendorOptions.some(option => option.value === selectedVendor)) {
    vendorOptions.push(new Option(vendor.selectedOptions[0].textContent, selectedVendor));
  }
  vendor.replaceChildren(new Option("Use dashboard vendor", ""), ...vendorOptions);
  vendor.value = selectedVendor;
  const currencyOptions = [new Option("Choose a currency", "all"), ...data.options.currencies.map(code => new Option(code, code))];
  if (state.currency !== "all" && !currencyOptions.some(option => option.value === state.currency)) currencyOptions.push(new Option(state.currency, state.currency));
  workflowCurrency.replaceChildren(...currencyOptions);
  syncMeasures();
  syncDashboardFilters();
  renderKpis(get("kpis"), data, state, filterBills);
  renderInsights(get("attention"), get("cycle"), data, filterBills);
  get("currency-values").replaceChildren(...data.currencyMix.map(row =>
    button(row.CODE + " \u00b7 " + money(row.TOTAL_VALUE, row.CODE), () => changeFilters({ currency: row.CODE }))));
  const total = Number(data.summary.INVOICE_COUNT);
  const currencies = data.currencyMix.length;
  const countText = number(total) + (total === 1 ? " bill" : " bills") + " across " + number(currencies)
    + (currencies === 1 ? " currency" : " currencies");
  setMessage(total ? countText + (data.currency === "all" ? "" : " \u00b7 " + money(data.summary.TOTAL_VALUE, data.currency))
    : state.type === "expense" ? "Expense reporting is not available in the current invoice schema." : "No bills match these filters.");
  get("vendor-description").textContent = state.vendorSort === "value" ? "Top 12 vendors by invoice value. Select a vendor to filter."
    : state.vendorSort === "name" ? "First 12 matching vendors alphabetically. Select a vendor to filter."
    : "Top 12 vendors by bill count. Select a vendor to filter.";
}
async function load(notice = "", tableOnly = false) {
  request?.abort();
  csvRequest?.abort();
  request = new AbortController();
  const signal = request.signal;
  const partial = Boolean(tableOnly && result && loadedKey === reportKey(state));
  if (!partial) { result = null; loadedKey = null; }
  downloadParams = null;
  const params = queryParams(state);
  const tableParams = new URLSearchParams(params);
  if (billVendor) tableParams.set("vendor", billVendor);
  csv.disabled = previous.disabled = next.disabled = true;
  get("result-count").textContent = "";
  get("page").textContent = "";
  get("invoices").setAttribute("aria-busy", "true");
  if (!partial) {
    setMessage("Loading bills\u2026");
    chartManager.pending();
    renderKpis(get("kpis"), null, state, filterBills);
    renderInsights(get("attention"), get("cycle"), null, filterBills);
    get("currency-values").replaceChildren();
  }
  tableMessage(rows, "Loading bills\u2026");
  try {
    const loader = await feeder;
    if (!partial) {
      const data = await loader.loadReport(params, signal);
      if (signal.aborted) return;
      showResults(data);
      result = data;
      loadedKey = reportKey(state);
      showCharts();
    }
    const data = partial || billVendor ? await loader.loadInvoices(tableParams, signal) : result;
    if (signal.aborted) return;
    if (partial && !billVendor && Number(result.summary.INVOICE_COUNT) !== Number(data.total)) {
      // The underlying population changed. Refresh the aggregates as well.
      load(notice);
      return;
    }
    downloadParams = tableParams;
    ["page", "group", "vendor_order"].forEach(key => downloadParams.delete(key));
    state.page = data.page;
    showTable(data);
    remember(true);
    notify(notice);
  } catch (error) {
    if (signal.aborted) return;
    downloadParams = null;
    csv.disabled = previous.disabled = next.disabled = true;
    if (!result) {
      setMessage(error.message, true);
      chartManager.unavailable();
    }
    tableMessage(rows, "Bill data could not be loaded. Check your filters or use Refresh.");
  } finally {
    if (!signal.aborted) get("invoices").setAttribute("aria-busy", "false");
  }
}
function changeFilters(changes, notice = "") {
  const changed = applyReportChanges(state, changes);
  if (changed.includes("from") || changed.includes("to")) syncPeriod();
  syncMeasures();
  syncDashboardFilters();
  syncSort();
  remember();
  const feedback = notice || describeFilterChange(form, state, changed);
  if (changed.length) {
    load(feedback, changed.every(key => key === "sort" || key === "direction"));
  } else {
    notify(notice);
  }
}
function syncPeriod() {
  period.value = !state.from && !state.to ? "" : ["30", "90", "quarter"].find(key => {
    const range = quickRange(key);
    return state.from === range.from && state.to === range.to;
  }) ?? "custom";
}
function syncMeasures() {
  const allCurrencies = state.currency === "all";
  measure.querySelector('[value="value"]').disabled = false;
  vendorSort.querySelector('[value="value"]').disabled = allCurrencies;
  if (allCurrencies && state.vendorSort === "value") state.vendorSort = "count";
  measure.value = state.approvalMode;
  const valueMode = state.approvalMode === "value";
  get("workflow-currency-field").hidden = !valueMode;
  workflowCurrency.value = state.currency;
  get("workflow-help").textContent = !valueMode ? "Select a status to see its bills."
    : allCurrencies ? "Choose a currency below to show bill value. This also updates the dashboard currency filter."
    : "Showing bill value in " + state.currency + ". Currency changes apply to the dashboard.";
  vendorSort.value = state.vendorSort;
  get("group").value = state.group;
}
const sortButtons = dashboard.querySelectorAll("[data-sort]");
function syncSort() {
  for (const button of sortButtons) {
    const header = button.parentElement;
    if (button.dataset.sort === state.sort) header.setAttribute("aria-sort", state.direction === "asc" ? "ascending" : "descending");
    else header.removeAttribute("aria-sort");
  }
}
function restore(query, keepChartHistory = false, notice = "") {
  if (!keepChartHistory) chartHistory.clear();
  Object.assign(state, readReportState(query));
  syncMeasures(); syncPeriod(); syncSort(); syncDashboardFilters();
  syncExportLink();
  load(notice);
}
window.addEventListener("popstate", () => restore(location.search));
form.addEventListener("submit", event => event.preventDefault());
form.addEventListener("change", event => {
  if (filterKeys.includes(event.target.name)) changeFilters({ [event.target.name]: event.target.value });
});
period.addEventListener("change", () => {
  if (period.value === "custom") form.elements.from.focus();
  else changeFilters(period.value ? quickRange(period.value) : { from: "", to: "" });
});
get("clear").addEventListener("click", () => {
  chartHistory.clear();
  chartManager.syncBackButtons();
  changeFilters({ ...Object.fromEntries(filterKeys.map(key => [key, initialState[key]])), approvalMode: "count", vendorSort: "count" }, "All filters cleared");
});
get("refresh").addEventListener("click", () => load());
get("group").addEventListener("change", event => changeFilters({ group: event.target.value }, "Processing volume grouping updated"));
vendorSort.addEventListener("change", event => changeFilters({ vendorSort: event.target.value }, "Vendor ranking updated"));
measure.addEventListener("change", event => {
  state.approvalMode = event.target.value; syncMeasures(); remember(); showCharts();
  if (state.approvalMode === "value" && state.currency === "all") workflowCurrency.focus();
  notify("Workflow status shown by " + event.target.selectedOptions[0].textContent.toLowerCase());
});
workflowCurrency.addEventListener("change", event => changeFilters({ currency: event.target.value }));
billForm.addEventListener("submit", event => {
  event.preventDefault();
  billVendor = billForm.elements.vendor.value;
  state.page = 1;
  if (billWorkflow.value !== selectedBillWorkflow() && billWorkflow.value !== "dashboard") {
    const workflow = {
      ready: { flag: "ready" },
      extracted: { status: "EXTRACTED" },
      "": { status: "", flag: "", stage: "" },
    }[billWorkflow.value];
    changeFilters(workflow);
    return;
  }
  load("", true);
});
get("bill-filter-clear").addEventListener("click", () => {
  billForm.reset();
  if (selectedBillWorkflow() === "dashboard") billWorkflow.value = "dashboard";
  billForm.requestSubmit();
});

function movePage(delta) {
  state.page += delta; remember(); load("", true);
}
previous.addEventListener("click", () => movePage(-1));
next.addEventListener("click", () => movePage(1));
sortButtons.forEach(button => button.addEventListener("click", () => {
  const sort = button.dataset.sort;
  const direction = sort === state.sort && state.direction === "asc" ? "desc" : "asc";
  changeFilters({ sort, direction });
}));
csv.addEventListener("click", async () => {
  if (!result || !downloadParams) return;
  csv.disabled = true;
  csvRequest = new AbortController();
  const signal = csvRequest.signal;
  setMessage("Preparing filtered CSV...");
  try {
    const blob = await (await feeder).downloadCsv(downloadParams, signal);
    if (signal.aborted) return;
    const url = URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = url; link.download = "ap-invoices.csv"; dashboard.append(link); link.click(); link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    setMessage("Filtered CSV downloaded.");
  } catch (error) { if (!signal.aborted) setMessage(error.message, true); }
  finally { if (!signal.aborted) csv.disabled = false; }
});
syncSort(); syncMeasures(); syncPeriod(); syncDashboardFilters();
syncExportLink();
load();
