import { loadVendorSpend } from "../../export/data-feeder.js";
import { createSpendChart } from "./export-charts.js";
import { buildSpendModel } from "./export-chart-model.js";

const currency = new Intl.NumberFormat("en-US", { style: "currency", currency: "USD" });
const root = document.getElementById("export-config");
const overview = root.dataset.view === "overview";
const vendorFilter = document.getElementById("vendor-filter");
const statusFilter = document.getElementById("status-filter");
const librarySelect = document.getElementById("chart-library");
const dataStatus = document.getElementById("data-status");
const refreshButton = document.getElementById("refresh-data");
const rows = document.getElementById("vendor-spend-rows");
const widgets = [...document.querySelectorAll("[data-chart]")].map(container => ({
  container, status: container.parentElement.querySelector("[data-chart-status]"), chart: null
}));
let vendors = null;
let requestId = 0;
let controller;

function showTableMessage(message) {
  rows.replaceChildren();
  const cell = rows.insertRow().insertCell();
  cell.colSpan = 5;
  cell.textContent = message;
}

function clearCharts(message) {
  widgets.forEach(widget => {
    if (widget.chart) widget.chart.destroy();
    widget.chart = null;
    widget.container.replaceChildren();
    widget.container.style.height = "";
    widget.container.hidden = true;
    widget.status.textContent = message;
    widget.status.className = "finance-status";
  });
}

function renderCharts(selected) {
  clearCharts("No data to chart.");
  if (!selected.length) return;
  widgets.forEach(widget => {
    const { container, status } = widget;
    if (container.dataset.chart !== "ranking" && !selected.some(item => item.amount > 0)) {
      status.textContent = "No positive invoice value to calculate shares.";
      return;
    }
    container.hidden = false;
    try {
      widget.chart = createSpendChart(container, librarySelect.value, selected, { kind: container.dataset.chart, overview });
      status.textContent = container.dataset.chart === "ranking" ?
        "Showing " + (overview ? Math.min(selected.length, 5) : selected.length) + " of " + selected.length + " vendor(s)." :
        "Based on all " + selected.length + " selected vendor(s).";
    } catch (error) {
      console.error("Could not display vendor spend chart:", error);
      container.replaceChildren();
      container.hidden = true;
      status.textContent = "Could not display chart: " + error.message;
      status.className = "finance-status finance-status--error";
    }
  });
}

function renderDashboard() {
  const selected = vendors.filter(item => vendorFilter.value === "" || item.vendorId === vendorFilter.value);
  const model = buildSpendModel(selected, { overview });
  document.getElementById("metric-total").textContent = currency.format(model.total);
  document.getElementById("metric-vendors").textContent = selected.length;
  document.getElementById("metric-average").textContent = selected.length ? currency.format(model.total / selected.length) : "\u2014";
  document.getElementById("metric-highest").textContent = selected.length ? currency.format(model.vendors[0].amount) : "\u2014";
  document.getElementById("metric-highest-name").textContent = selected.length ? model.vendors[0].vendor : "No vendors to display";
  rows.replaceChildren();
  model.vendors.forEach(item => {
    const row = rows.insertRow();
    [item.vendor, item.vendorId, currency.format(item.amount), item.share.toFixed(1) + "%", item.cumulativeShare.toFixed(1) + "%"]
      .forEach(value => { row.insertCell().textContent = value; });
  });
  if (!selected.length) showTableMessage("No USD invoices found for this selection.");
  dataStatus.textContent = selected.length ? "Showing " + selected.length + " vendor(s)." : "No USD invoices found.";
  renderCharts(selected);
}

vendorFilter.addEventListener("change", () => { if (vendors !== null) renderDashboard(); });
// Switching the consumer uses the already loaded data and never makes another request.
librarySelect.addEventListener("change", () => {
  if (vendors !== null) renderCharts(vendors.filter(item => vendorFilter.value === "" || item.vendorId === vendorFilter.value));
});
statusFilter.addEventListener("change", loadDashboard);
refreshButton.addEventListener("click", loadDashboard);
const resizeCharts = () => widgets.forEach(widget => widget.chart?.resize());
if (typeof ResizeObserver !== "undefined") {
  const observer = new ResizeObserver(resizeCharts);
  observer.observe(root);
} else window.addEventListener("resize", resizeCharts);

async function loadDashboard() {
  const currentRequest = ++requestId;
  controller?.abort();
  controller = new AbortController();
  const selectedVendor = vendorFilter.value;
  const selectedLabel = vendorFilter.selectedOptions[0]?.textContent;
  vendors = null;
  vendorFilter.disabled = true;
  refreshButton.disabled = true;
  root.setAttribute("aria-busy", "true");
  dataStatus.textContent = "Loading vendor spend...";
  dataStatus.className = "finance-status";
  ["metric-total", "metric-vendors", "metric-average", "metric-highest"].forEach(id => {
    document.getElementById(id).textContent = "\u2014";
  });
  document.getElementById("metric-highest-name").textContent = "For the selected vendors";
  clearCharts("Loading vendor spend...");
  showTableMessage("Loading vendor spend...");
  try {
    const config = JSON.parse(root.dataset.feeder);
    const result = await loadVendorSpend(config, { status: statusFilter.value }, { signal: controller.signal });
    if (currentRequest !== requestId) return;
    vendors = result;
    vendorFilter.replaceChildren(new Option("All vendors", ""));
    [...vendors].sort((a, b) => a.vendor.localeCompare(b.vendor)).forEach(item => vendorFilter.add(new Option(item.vendor + " (" + item.vendorId + ")", item.vendorId)));
    if (selectedVendor && !vendors.some(item => item.vendorId === selectedVendor)) vendorFilter.add(new Option(selectedLabel, selectedVendor));
    vendorFilter.value = selectedVendor;
    vendorFilter.disabled = vendors.length === 0 && !selectedVendor;
    renderDashboard();
  } catch (error) {
    if (currentRequest !== requestId) return;
    console.error("Could not load vendor spend:", error);
    dataStatus.textContent = "Could not load vendor spend: " + error.message;
    dataStatus.className = "finance-status finance-status--error";
    clearCharts("Chart not rendered because data could not be loaded.");
    showTableMessage("Vendor spend could not be loaded. Use Refresh data to try again.");
  } finally {
    if (currentRequest === requestId) {
      refreshButton.disabled = false;
      root.setAttribute("aria-busy", "false");
    }
  }
}
loadDashboard();
