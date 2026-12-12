import { loadVendorSpend } from "./data-feeder.js";
import { buildSpendModel } from "./export-chart-model.js";
import { loadChartLibrary, vendorChartLibraries } from "./chart-loader.js";

const currency = new Intl.NumberFormat("en-US", { style: "currency", currency: "USD" });
const root = document.getElementById("export-config");
const overview = root.dataset.view === "overview";
const vendorFilter = document.getElementById("vendor-filter");
const statusFilter = document.getElementById("status-filter");
const librarySelect = document.getElementById("chart-library");
const dataStatus = document.getElementById("data-status");
const refreshButton = document.getElementById("refresh-data");
const loadButton = document.getElementById("load-spend-charts");
const chartState = document.getElementById("spend-chart-state");
const rows = document.getElementById("vendor-spend-rows");
const widgets = [...document.querySelectorAll("[data-chart]")].map(container => ({
  container, status: container.parentElement.querySelector("[data-chart-status]"), chart: null
}));
let vendors = null;
let requestId = 0;
let controller;
let activeLibrary;
let loadingLibrary = false;

function showTableMessage(message) {
  rows.replaceChildren();
  const cell = rows.insertRow().insertCell();
  cell.colSpan = 5;
  cell.textContent = message;
}

function chartMessage(message, error = false) {
  chartState.hidden = false;
  chartState.textContent = message;
  chartState.classList.toggle("finance-status--error", error);
}

function selectedVendors() {
  return vendors.filter(item => vendorFilter.value === "" || item.vendorId === vendorFilter.value);
}

function renderCharts({ key, createSpendChart }) {
  const selected = selectedVendors();
  const staged = [];
  try {
    for (const { container } of widgets) {
      const kind = container.dataset.chart;
      const next = {};
      staged.push(next);
      if (!selected.length) {
        next.message = "No data to chart.";
      } else if (kind !== "ranking" && !selected.some(item => item.amount > 0)) {
        next.message = "No positive invoice value to calculate shares.";
      } else {
        next.layer = document.createElement("div");
        next.layer.className = "finance-chart-layer is-staging";
        next.layer.inert = true;
        container.append(next.layer);
        next.chart = createSpendChart(next.layer, key, selected, { kind, overview });
        next.message = kind === "ranking"
          ? "Showing " + (overview ? Math.min(selected.length, 5) : selected.length) + " of " + selected.length + " vendor(s)."
          : "Based on all " + selected.length + " selected vendor(s).";
      }
    }
  } catch (error) {
    staged.forEach(item => { item.chart?.destroy(); item.layer?.remove(); });
    throw error;
  }
  widgets.forEach((widget, index) => {
    const { chart, layer, message } = staged[index];
    widget.chart?.destroy();
    widget.container.replaceChildren(...(layer ? [layer] : []));
    if (layer) {
      layer.classList.remove("is-staging");
      layer.inert = false;
    }
    widget.chart = chart;
    widget.status.textContent = message;
  });
}

function renderDashboard() {
  const selected = selectedVendors();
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
  if (activeLibrary && !loadingLibrary) {
    try {
      renderCharts(activeLibrary);
    } catch (error) {
      chartMessage(error.message, true);
    }
  }
}

vendorFilter.addEventListener("change", () => { if (vendors !== null) renderDashboard(); });
loadButton.addEventListener("click", async () => {
  if (loadingLibrary || vendors === null) return;
  const key = librarySelect.value;
  const library = vendorChartLibraries[key];
  if (!library) return;
  loadingLibrary = loadButton.disabled = true;
  chartMessage("Loading " + library.label + " charts…");
  try {
    const [{ createSpendChart }] = await Promise.all([import("./export-charts.js"), loadChartLibrary(library)]);
    if (vendors === null) {
      chartMessage("Chart library is ready. Click Load Charts when the data has loaded.");
      return;
    }
    const next = { key, createSpendChart };
    renderCharts(next);
    activeLibrary = next;
    chartMessage("Showing " + library.label + " charts.");
  } catch (error) {
    chartMessage(error.message, true);
  } finally {
    loadingLibrary = false;
    loadButton.disabled = vendors === null;
  }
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
  loadButton.disabled = true;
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
    showTableMessage("Vendor spend could not be loaded. Use Refresh data to try again.");
  } finally {
    if (currentRequest === requestId) {
      refreshButton.disabled = false;
      loadButton.disabled = loadingLibrary || vendors === null;
      root.setAttribute("aria-busy", "false");
    }
  }
}
loadDashboard();
