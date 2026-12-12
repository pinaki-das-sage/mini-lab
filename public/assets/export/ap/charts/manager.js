import { loadChartLibrary, vendorChartLibraries } from "../../chart-loader.js";
import { pointLabel } from "../chart-data.js";

const engines = {
  echarts: { ...vendorChartLibraries.echarts, adapter: () => import("./echarts.js") },
  chartjs: { ...vendorChartLibraries.chartjs, adapter: () => import("./chartjs.js") },
  d3: { label: "D3.js", global: "d3", url: "https://cdn.jsdelivr.net/npm/d3@7.9.0/dist/d3.min.js",
    adapter: () => import("./d3.js") },
  apexcharts: { label: "ApexCharts", global: "ApexCharts",
    url: "https://cdnjs.cloudflare.com/ajax/libs/apexcharts/3.54.1/apexcharts.min.js",
    adapter: () => import("./apexcharts.js") },
};

function filterOptions(container, model, selectFilter) {
  container.replaceChildren();
  if (!model.rows.length) return;
  const details = document.createElement("details");
  const summary = document.createElement("summary");
  summary.textContent = "Chart data and filters";
  const select = document.createElement("select");
  select.setAttribute("aria-label", "Filter from " + container.closest("article").querySelector("h3").textContent);
  select.add(new Option("Select a data point", ""));
  const points = model.kind === "trend"
    ? model.rows.flatMap((row, index) => model.series
      .filter(series => series.values[index] > 0)
      .map(series => ({ label: row.label + " / " + series.label, value: series.values[index],
        filter: { ...row.filter, status: series.key } })))
    : model.rows;
  points.forEach((point, index) => select.add(new Option(pointLabel(point, model.format), index + 1)));
  select.addEventListener("change", () => {
    if (select.value) selectFilter(points[Number(select.value) - 1].filter);
  });
  details.append(summary, select);
  container.append(details);
}

export function createChartManager(widgets, selector, button, status, filter) {
  selector.replaceChildren(...Object.entries(engines).map(([key, engine]) => new Option(engine.label, key)));
  const slots = [...widgets].map(widget => ({
    kind: widget.dataset.widget, plot: widget.querySelector(".ap-plot"),
    note: widget.querySelector(".ap-chart-note"), options: widget.querySelector(".ap-chart-options"), current: null,
  }));
  const resize = () => slots.forEach(slot => slot.current?.chart?.resize());
  if (typeof ResizeObserver !== "undefined") {
    const observer = new ResizeObserver(resize);
    slots.forEach(slot => observer.observe(slot.plot));
  } else window.addEventListener("resize", resize);

  let report;
  let rendered;
  let active;
  let requested;
  let busy = false;

  function syncButton() {
    button.disabled = busy || !report || !selector.options.length;
  }

  function setStatus(message, error = false) {
    status.textContent = message;
    status.dataset.error = String(error);
  }

  function discard(layer) {
    layer?.chart?.destroy();
    layer?.element.remove();
  }

  async function replace(engine, snapshot) {
    const select = changes => {
      if (rendered === snapshot && report === snapshot && active === engine) filter(changes);
    };
    const staged = await Promise.allSettled(slots.map(async slot => {
      const model = snapshot.models[slot.kind];
      const hasData = model.rows.length && (slot.kind !== "gl" || model.rows.some(row => row.value > 0));
      if (!hasData) return { note: "No data to chart for this selection." };
      const element = document.createElement("div");
      element.className = "ap-chart-layer ap-chart-staging";
      element.inert = true;
      slot.plot.append(element);
      try {
        const chart = await engine.renderChart(element, model, select);
        const note = slot.kind === "trend" && snapshot.trendLimited ? "Showing the latest 120 periods with invoices."
          : slot.kind === "gl" && engine.key === "chartjs" ? "Chart.js displays GL allocations as bars." : "";
        return { element, chart, note };
      } catch (error) {
        element.remove();
        throw error;
      }
    }));
    const failed = staged.find(result => result.status === "rejected");
    if (failed || snapshot !== report) {
      staged.forEach(result => { if (result.status === "fulfilled") discard(result.value); });
      if (failed && snapshot === report) throw failed.reason;
      return;
    }
    slots.forEach((slot, index) => {
      const layer = staged[index].value;
      discard(slot.current);
      slot.current = layer;
      slot.plot.dataset.empty = String(!layer.element);
      slot.plot.querySelector(".ap-chart-placeholder")?.remove();
      if (layer.element) {
        layer.element.classList.remove("ap-chart-staging");
        layer.element.inert = false;
        layer.element.dataset.chartEngine = engine.key;
      }
      slot.note.textContent = layer.note;
    });
    active = engine;
    rendered = snapshot;
  }

  async function draw(key) {
    if (busy || !report) return;
    busy = true;
    syncButton();
    let target = requested ?? active;
    let failedReport;
    try {
      if (key) {
        const engine = engines[key];
        setStatus("Loading " + engine.label + " charts…");
        const [{ renderChart }] = await Promise.all([engine.adapter(), loadChartLibrary(engine)]);
        target = requested = { key, label: engine.label, renderChart };
      }
      while (report && (target !== active || rendered !== report)) {
        await replace(target, report);
      }
      if (target === active) {
        requested = null;
        setStatus("Showing " + active.label + " charts.");
      }
    } catch (error) {
      failedReport = report;
      requested = null;
      setStatus((error.message || "Could not render charts.") + (active ? " Still showing " + active.label + "." : ""), true);
    } finally {
      busy = false;
      syncButton();
      if (active && report && report !== rendered && report !== failedReport) draw();
    }
  }

  button.addEventListener("click", () => draw(selector.value));

  return {
    pending() {
      report = null;
      slots.forEach(slot => slot.options.replaceChildren());
      syncButton();
    },
    update(models, trendLimited) {
      report = { models, trendLimited };
      slots.forEach(slot => filterOptions(slot.options, models[slot.kind], filter));
      syncButton();
      if (requested || active) draw();
    },
  };
}
