import { loadChartLibrary } from "../../chart-loader.js";
import { pointLabel } from "../chart-data.js";
import { renderChart } from "./chartjs.js";

const library = {
  label: "Chart.js", global: "Chart",
  url: "https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js",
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
        filter: { ...row.filter, ...series.filter } })))
    : model.rows;
  points.forEach((point, index) => select.add(new Option(pointLabel(point, model.format), index + 1)));
  select.addEventListener("change", () => {
    if (select.value) selectFilter(points[Number(select.value) - 1].filter);
  });
  details.append(summary, select);
  container.append(details);
}

export function createChartManager(widgets, status, filter, { canGoBack, onBack } = {}) {
  const slots = [...widgets].map(widget => ({
    kind: widget.dataset.widget, plot: widget.querySelector(".ap-plot"),
    back: widget.querySelector("[data-chart-back]"), note: widget.querySelector(".ap-chart-note"),
    options: widget.querySelector(".ap-chart-options"), current: null,
  }));
  let report;
  let rendered;

  function setStatus(message, error = false) {
    status.textContent = message;
    status.dataset.error = String(error);
  }
  function syncBackButtons() {
    slots.forEach(slot => { if (slot.back) slot.back.disabled = !report || !canGoBack?.(slot.kind); });
  }
  function discard(layer) {
    layer?.chart?.destroy();
    layer?.element?.remove();
  }
  function busy(slot, value) {
    slot.plot.dataset.pending = String(value);
    slot.plot.setAttribute("aria-busy", String(value));
    if (value && slot.current?.element) slot.current.element.inert = true;
  }
  function modelFor(snapshot, kind) {
    return kind === "approval" ? snapshot.models.workflowOverview ?? snapshot.models.approval : snapshot.models[kind];
  }
  async function update(models, trendLimited) {
    const snapshot = { models };
    report = snapshot;
    syncBackButtons();
    for (const slot of slots) {
      busy(slot, true);
      filterOptions(slot.options, modelFor(snapshot, slot.kind), changes => {
        if (report === snapshot) filter(changes, slot.kind);
      });
    }
    setStatus("Loading charts…");
    const staged = [];
    try {
      await loadChartLibrary(library);
      if (report !== snapshot) return;
      for (const slot of slots) {
        const model = modelFor(snapshot, slot.kind);
        if (!model.rows.length) {
          staged.push({ note: model.emptyMessage || "No data to chart for this selection." });
          continue;
        }
        const element = document.createElement("div");
        element.className = "ap-chart-layer ap-chart-staging";
        element.inert = true;
        slot.plot.append(element);
        const layer = { element, note: slot.kind === "trend" && trendLimited ? "Showing the latest 120 calendar periods." : "" };
        staged.push(layer);
        layer.chart = renderChart(element, model, changes => {
          if (report === snapshot && rendered === snapshot) filter(changes, slot.kind);
        });
      }
      slots.forEach((slot, index) => {
        discard(slot.current);
        const layer = staged[index];
        slot.current = layer;
        slot.plot.dataset.empty = String(!layer.element);
        busy(slot, false);
        if (layer.element) {
          layer.element.classList.remove("ap-chart-staging");
          layer.element.inert = false;
          layer.element.dataset.chartEngine = "chartjs";
        }
        slot.note.textContent = layer.note;
      });
      rendered = snapshot;
      setStatus("");
    } catch (error) {
      staged.forEach(discard);
      if (report !== snapshot) return;
      setStatus(error.message || "Charts could not be rendered.", true);
      for (const slot of slots) {
        discard(slot.current);
        slot.current = null;
        slot.plot.dataset.empty = "true";
        busy(slot, false);
        slot.note.textContent = "Use Chart data and filters to view this report.";
      }
    }
  }

  slots.forEach(slot => slot.back?.addEventListener("click", () => {
    if (report && !slot.back.disabled) onBack?.(slot.kind);
  }));
  const resize = () => slots.forEach(slot => slot.current?.chart?.resize());
  if (typeof ResizeObserver !== "undefined") {
    const observer = new ResizeObserver(resize);
    slots.forEach(slot => observer.observe(slot.plot));
  } else window.addEventListener("resize", resize);

  return {
    syncBackButtons,
    update,
    pending() {
      report = null;
      syncBackButtons();
      setStatus("Updating charts…");
      for (const slot of slots) {
        slot.options.replaceChildren();
        busy(slot, true);
      }
    },
    unavailable() {
      report = null;
      rendered = null;
      syncBackButtons();
      setStatus("");
      for (const slot of slots) {
        discard(slot.current);
        slot.current = null;
        slot.plot.dataset.empty = "true";
        busy(slot, false);
        slot.note.textContent = "Bill data could not be loaded.";
      }
    },
  };
}
