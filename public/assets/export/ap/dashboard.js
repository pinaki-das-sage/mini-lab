import { buildChartData, money, number } from "./chart-data.js";
import { createChartManager } from "./charts/manager.js";
import { createInvoiceDetails } from "./details.js";
import { filterKeys, initialState, queryParams, quickRange, syncFilters, updateOptions } from "./filters.js";
import { renderInvoices, renderKpis, tableMessage } from "./tables.js";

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
const chartManager = createChartManager(dashboard.querySelectorAll("[data-widget]"), engine, changeFilters);
state.engine = engine.value;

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
  if (result) chartManager.render(buildChartData(result, state), state.engine, result.trendLimited);
}

function showResults(data) {
  updateOptions(form, data.options, state);
  syncFilters(form, chips, state, changeFilters);
  renderKpis(get("kpis"), data, state, changeFilters);
  renderInvoices(rows, data, openInvoice);
  const total = Number(data.summary.INVOICE_COUNT);
  get("result-count").textContent = number(total) + (total === 1 ? " invoice" : " invoices");
  get("page").textContent = total ? "Page " + number(data.page) + " of " + number(data.pages) : "";
  previous.disabled = data.page <= 1;
  next.disabled = data.page >= data.pages;
  csv.disabled = total === 0;
  const totals = money(data.summary.LINE_VALUE, data.currency) + " across " + number(data.summary.LINE_COUNT) + " matching lines";
  setMessage(total ? data.currency + " · " + totals : "No " + data.currency + " invoices match these filters.");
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
  setMessage("Loading Accounts Payable data...");
  chartManager.clear("Loading...");
  renderKpis(get("kpis"), null, state, changeFilters);
  tableMessage(rows, "Loading invoices...");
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
    tableMessage(rows, "Invoice data could not be loaded. Check your filters or use Refresh.");
    chartManager.clear("Chart data could not be loaded.");
  } finally {
    if (!signal.aborted) get("invoices").setAttribute("aria-busy", "false");
  }
}

function changeFilters(changes) {
  Object.assign(state, changes, { page: 1 });
  syncFilters(form, chips, state, changeFilters);
  load();
}

form.addEventListener("submit", event => {
  event.preventDefault();
  changeFilters({ q: form.elements.q.value.trim() });
});
form.addEventListener("change", event => {
  if (filterKeys.includes(event.target.name) && event.target.name !== "q") {
    changeFilters({ [event.target.name]: event.target.value, q: form.elements.q.value.trim() });
  }
});
form.elements.q.addEventListener("input", event => {
  clearTimeout(pendingSearch);
  const query = event.target.value.trim();
  csv.disabled = true;
  pendingSearch = setTimeout(() => changeFilters({ q: query }), 280);
});
form.querySelectorAll("[data-days]").forEach(button => button.addEventListener("click", () => changeFilters(quickRange(button.dataset.days))));
get("clear").addEventListener("click", () => changeFilters(Object.fromEntries(filterKeys.map(key => [key, initialState[key]]))));
get("refresh").addEventListener("click", () => changeFilters({ q: form.elements.q.value.trim() }));
engine.addEventListener("change", () => { state.engine = engine.value; showCharts(); });
get("group").addEventListener("change", event => changeFilters({ group: event.target.value }));
get("vendor-sort").addEventListener("change", event => { state.vendorSort = event.target.value; showCharts(); });
get("approval-mode").addEventListener("change", event => { state.approvalMode = event.target.value; showCharts(); });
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
load();
