import { pointLabel } from "../chart-data.js";

const engines = {
  echarts: { label: "Apache ECharts", global: "echarts", url: "https://cdn.jsdelivr.net/npm/echarts@5.6.0/dist/echarts.min.js",
    adapter: () => import("./echarts.js") },
  chartjs: { label: "Chart.js", global: "Chart", url: "https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js",
    adapter: () => import("./chartjs.js") },
  d3: { label: "D3.js", global: "d3", url: "https://cdn.jsdelivr.net/npm/d3@7.9.0/dist/d3.min.js",
    adapter: () => import("./d3.js") },
};

const scripts = new Map();
function loadScript(engine) {
  if (globalThis[engine.global]) return Promise.resolve();
  if (scripts.has(engine.global)) return scripts.get(engine.global);
  const script = document.createElement("script");
  script.src = engine.url;
  const pending = new Promise((resolve, reject) => {
    const failed = () => {
      window.clearTimeout(timer);
      script.remove();
      reject(new Error(engine.label + " is unavailable."));
    };
    const timer = window.setTimeout(failed, 7000);
    script.onerror = failed;
    script.onload = () => {
      window.clearTimeout(timer);
      if (globalThis[engine.global]) resolve();
      else failed();
    };
    document.head.append(script);
  }).catch(error => {
    scripts.delete(engine.global);
    throw error;
  });
  scripts.set(engine.global, pending);
  return pending;
}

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

export function createChartManager(widgets, selector, filter) {
  selector.replaceChildren(...Object.entries(engines).map(([key, engine]) => new Option(engine.label, key)));
  const slots = [...widgets].map(widget => ({
    kind: widget.dataset.widget, plot: widget.querySelector(".ap-plot"),
    note: widget.querySelector(".ap-chart-note"), options: widget.querySelector(".ap-chart-options"), chart: null,
  }));
  const observer = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(entries => {
    for (const entry of entries) slots.find(slot => slot.plot === entry.target)?.chart?.resize();
  });
  slots.forEach(slot => observer?.observe(slot.plot));
  if (!observer) window.addEventListener("resize", () => slots.forEach(slot => slot.chart?.resize()));
  let generation = 0;

  function clear(message) {
    generation++;
    for (const slot of slots) {
      slot.chart?.destroy();
      slot.chart = null;
      slot.plot.replaceChildren();
      slot.options.replaceChildren();
      slot.note.textContent = message;
    }
  }

  async function render(models, preferred, trendLimited) {
    clear("");
    const current = generation;
    const active = [];
    for (const slot of slots) {
      const model = models[slot.kind];
      filterOptions(slot.options, model, filter);
      if (!model.rows.length || (slot.kind === "gl" && !model.rows.some(row => row.value > 0))) {
        slot.note.textContent = "No data to chart for this selection.";
      } else {
        active.push(slot);
        slot.note.textContent = "Loading chart...";
      }
    }
    if (!active.length) return;

    const candidates = [preferred, ...Object.keys(engines).filter(key => key !== preferred)].filter(key => engines[key]);
    const remaining = new Set(active);
    for (const key of candidates) {
      const engine = engines[key];
      try {
        const [{ renderChart }] = await Promise.all([engine.adapter(), loadScript(engine)]);
        if (current !== generation) return;
        for (const slot of remaining) {
          try {
            slot.plot.dataset.rendering = "true";
            slot.chart = renderChart(slot.plot, models[slot.kind], filter);
            remaining.delete(slot);
            const notes = [];
            if (key !== preferred) notes.push("Using " + engine.label + " because the selected engine is unavailable for this chart.");
            if (slot.kind === "trend" && trendLimited) notes.push("Showing the latest 120 periods with invoices.");
            if (slot.kind === "gl" && key === "chartjs") notes.push("Chart.js displays GL allocations as bars.");
            slot.note.textContent = notes.join(" ");
          } catch (error) {
            console.warn("Could not render AP chart with " + engine.label, error);
            slot.plot.replaceChildren();
          } finally {
            delete slot.plot.dataset.rendering;
          }
        }
      } catch {
        if (current !== generation) return;
      }
      if (!remaining.size) break;
    }
    for (const slot of remaining) slot.note.textContent = "Chart engines are unavailable. Use Chart data and filters.";
  }
  return { clear, render };
}
