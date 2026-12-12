import { buildChartData, money, number } from "./chart-data.js";
import { createChartManager } from "./charts/manager.js";
import { createInvoiceDetails } from "./details.js";
import { filterKeys, initialState, queryParams, quickRange, syncFilters, updateOptions } from "./filters.js";
import { button, renderInsights, renderInvoices, renderKpis, tableMessage } from "./tables.js";

const dashboard = document.querySelector("#ap-dashboard");
const get = id => dashboard.querySelector("#ap-" + id);
const form = get("filters");
const chips = get("chips");
const engine = get("engine");
const rows = get("rows");
const message = get("message");
const csv = get("csv");
const previous = get("back");
const next = get("next");
const state = { ...initialState };
let result;
let request;
let pendingSearch;
let csvRequest;
const chartManager = createChartManager(
  dashboard.querySelectorAll("[data-widget]"), engine, get("chart-state"), changeFilters,
);
const period = get("period");
const measure = get("approval-mode");
const vendorSort = get("vendor-sort");

async function requestApi(path, signal, csvResponse = false) {
  const response = await fetch(dashboard.dataset.api + path, {
    method: "GET", credentials: "same-origin", signal,
    headers: { Accept: csvResponse ? "text/csv" : "application/json" },
  });
  const contentType = response.headers.get("content-type") ?? "";
  if (!response.ok) {
    const error = contentType.includes("application/json") ? await response.json() : {};
    throw new Error(error.error ?? "Request failed (HTTP " + response.status + ").");
  }
  if (!contentType.includes(csvResponse ? "text/csv" : "application/json")) {
    throw new Error("Unexpected response from the reporting API.");
  }
  return csvResponse ? response.blob() : response.json();
}

const openInvoice = createInvoiceDetails(get("detail"), (id, signal) =>
  requestApi("/invoices/" + encodeURIComponent(id), signal));

function setMessage(value, error = false) {
  message.textContent = value;
  message.dataset.error = String(error);
}

function showCharts() {
  if (result) chartManager.update(buildChartData(result, state), result.trendLimited);
}

function filterBills(changes) {
  changeFilters(changes);
  get("invoice-title").focus();
}

function showResults(data) {
  updateOptions(form, data.options, state);
  syncFilters(form, chips, state, changeFilters);
  renderKpis(get("kpis"), data, state, filterBills);
  renderInsights(get("attention"), get("cycle"), data, filterBills);
  renderInvoices(rows, data, openInvoice);
  get("currency-values").replaceChildren(...data.currencyMix.map(row =>
    button(row.CODE + " · " + money(row.TOTAL_VALUE, row.CODE), () => changeFilters({ currency: row.CODE }))));
  const total = Number(data.summary.INVOICE_COUNT);
  get("result-count").textContent = number(total) + (total === 1 ? " bill" : " bills");
  get("page").textContent = total ? "Page " + number(data.page) + " of " + number(data.pages) : "";
  previous.disabled = data.page <= 1;
  next.disabled = data.page >= data.pages;
  csv.disabled = total === 0;
  const currencies = data.currencyMix.length;
  const countText = number(total) + (total === 1 ? " bill" : " bills") + " across " + number(currencies)
    + (currencies === 1 ? " currency" : " currencies");
  setMessage(total ? countText + (data.currency === "all" ? "" : " · " + money(data.summary.TOTAL_VALUE, data.currency))
    : state.type === "expense" ? "No expense documents are recorded." : "No bills match these filters.");
  showCharts();
}

async function load() {
  clearTimeout(pendingSearch);
  request?.abort();
  csvRequest?.abort();
  request = new AbortController();
  const signal = request.signal;
  result = null;
  csv.disabled = previous.disabled = next.disabled = true;
  get("result-count").textContent = "";
  get("page").textContent = "";
  get("invoices").setAttribute("aria-busy", "true");
  setMessage("Loading bills…");
  chartManager.pending();
  renderKpis(get("kpis"), null, state, filterBills);
  renderInsights(get("attention"), get("cycle"), null, filterBills);
  get("currency-values").replaceChildren();
  tableMessage(rows, "Loading bills…");
  try {
    const data = await requestApi("/dashboard?" + queryParams(state), signal);
    if (signal.aborted) return;
    if (!data.summary || !Array.isArray(data.invoices) || !data.options) throw new Error("Invalid dashboard response.");
    result = data;
    state.page = data.page;
    showResults(data);
  } catch (error) {
    if (signal.aborted) return;
    result = null;
    csv.disabled = previous.disabled = next.disabled = true;
    setMessage(error.message, true);
    tableMessage(rows, "Bill data could not be loaded. Check your filters or use Refresh.");
    chartManager.unavailable();
  } finally {
    if (!signal.aborted) get("invoices").setAttribute("aria-busy", "false");
  }
}

function changeFilters(changes) {
  Object.assign(state, changes, { page: 1 });
  if ("from" in changes || "to" in changes) syncPeriod();
  syncMeasures();
  syncFilters(form, chips, state, changeFilters);
  load();
}

function syncPeriod() {
  if (!state.from && !state.to) {
    period.value = "";
    return;
  }
  period.value = ["30", "90", "quarter"].find(key => {
    const range = quickRange(key);
    return state.from === range.from && state.to === range.to;
  }) ?? "custom";
}

function syncMeasures() {
  const allCurrencies = state.currency === "all";
  measure.querySelector('[value="value"]').disabled = allCurrencies;
  vendorSort.querySelector('[value="value"]').disabled = allCurrencies;
  if (allCurrencies && state.approvalMode === "value") state.approvalMode = "count";
  if (allCurrencies && state.vendorSort === "value") state.vendorSort = "count";
  measure.value = state.approvalMode;
  vendorSort.value = state.vendorSort;
}

form.addEventListener("submit", event => {
  event.preventDefault();
  changeFilters({ q: form.elements.q.value.trim() });
});
dashboard.addEventListener("change", event => {
  if (event.target.form === form && filterKeys.includes(event.target.name) && event.target.name !== "q") {
    changeFilters({ [event.target.name]: event.target.value, q: form.elements.q.value.trim() });
  }
});
form.elements.q.addEventListener("input", event => {
  clearTimeout(pendingSearch);
  const query = event.target.value.trim();
  csv.disabled = true;
  pendingSearch = setTimeout(() => changeFilters({ q: query }), 280);
});
period.addEventListener("change", () => {
  if (period.value === "custom") form.elements.from.focus();
  else changeFilters(period.value ? quickRange(period.value) : { from: "", to: "" });
});
get("clear").addEventListener("click", () => changeFilters(Object.fromEntries(filterKeys.map(key => [key, initialState[key]]))));
get("refresh").addEventListener("click", () => {
  chartManager.retry();
  changeFilters({ q: form.elements.q.value.trim() });
});
get("group").addEventListener("change", event => changeFilters({ group: event.target.value }));
vendorSort.addEventListener("change", event => { state.vendorSort = event.target.value; showCharts(); });
measure.addEventListener("change", event => { state.approvalMode = event.target.value; showCharts(); });
previous.addEventListener("click", () => { state.page--; load(); });
next.addEventListener("click", () => { state.page++; load(); });
const sortButtons = dashboard.querySelectorAll("[data-sort]");
function syncSort() {
  for (const button of sortButtons) {
    const header = button.parentElement;
    if (button.dataset.sort === state.sort) header.setAttribute("aria-sort", state.direction === "asc" ? "ascending" : "descending");
    else header.removeAttribute("aria-sort");
  }
}
sortButtons.forEach(button => button.addEventListener("click", () => {
  const sort = button.dataset.sort;
  const direction = sort === state.sort && state.direction === "asc" ? "desc" : "asc";
  changeFilters({ sort, direction, q: form.elements.q.value.trim() });
  syncSort();
}));
csv.addEventListener("click", async () => {
  if (!result) return;
  csv.disabled = true;
  csvRequest = new AbortController();
  const signal = csvRequest.signal;
  setMessage("Preparing filtered CSV...");
  try {
    const blob = await requestApi("/dashboard/csv?" + queryParams(state, result.currency), signal, true);
    if (signal.aborted) return;
    const url = URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = url;
    link.download = "ap-invoices.csv";
    dashboard.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
    setMessage("Filtered CSV downloaded.");
  } catch (error) {
    if (!signal.aborted) setMessage(error.message, true);
  } finally {
    if (!signal.aborted) csv.disabled = false;
  }
});
syncSort();
syncMeasures();
load();
