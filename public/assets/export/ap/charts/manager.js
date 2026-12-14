import { loadChartLibrary } from "../../chart-loader.js";
import { pointLabel } from "../chart-data.js";

const engines = {
  echarts: { label: "Apache ECharts", global: "echarts", url: "https://cdn.jsdelivr.net/npm/echarts@5.6.0/dist/echarts.min.js",
    adapter: () => import("./echarts.js") },
  chartjs: { label: "Chart.js", global: "Chart", url: "https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js",
    adapter: () => import("./chartjs.js") },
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
        filter: row.filter })))
    : model.rows;
  points.forEach((point, index) => select.add(new Option(pointLabel(point, model.format), index + 1)));
  select.addEventListener("change", () => {
    if (select.value) selectFilter(points[Number(select.value) - 1].filter);
  });
  details.append(summary, select);
  container.append(details);
}

export function createChartManager(widgets, selector, status, filter, switched) {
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
  let target;
  let selection = 0;
  let drawing = false;
  let loading = false;
  let engineError = "";

  function setStatus(message, error = false) {
    status.textContent = message;
    status.dataset.error = String(error);
  }

  function discard(layer) {
    layer?.chart?.destroy();
    layer?.element?.remove();
  }

  async function replace(engine, snapshot) {
    const select = changes => {
      if (rendered === snapshot && active === engine) filter(changes);
    };
    const version = selection;
    const staged = await Promise.allSettled(slots.map(async slot => {
      const model = snapshot.models[slot.kind];
      if (!model.rows.length) return { note: "No data to chart for this selection." };
      const element = document.createElement("div");
      element.className = "ap-chart-layer ap-chart-staging";
      element.inert = true;
      slot.plot.append(element);
      try {
        const chart = await engine.renderChart(element, model, select);
        const note = slot.kind === "trend" && snapshot.trendLimited ? "Showing the latest 120 periods with bills." : "";
        return { element, chart, note };
      } catch (error) {
        element.remove();
        throw error;
      }
    }));
    const failed = staged.find(result => result.status === "rejected");
    if (failed || snapshot !== report || version !== selection) {
      staged.forEach(result => { if (result.status === "fulfilled") discard(result.value); });
      if (failed && snapshot === report && version === selection) throw failed.reason;
      return;
    }
    slots.forEach((slot, index) => {
      const layer = staged[index].value;
      discard(slot.current);
      slot.current = layer;
      slot.plot.dataset.empty = String(!layer.element);
      if (layer.element) {
        layer.element.classList.remove("ap-chart-staging");
        layer.element.inert = false;
        layer.element.dataset.chartEngine = engine.key;
      }
      slot.note.textContent = layer.note;
    });
    const changedEngine = engine !== active;
    active = engine;
    rendered = snapshot;
    if (changedEngine && engine.notify) switched(engine.label);
  }

  async function draw() {
    if (drawing || loading || !target || !report) return;
    drawing = true;
    const version = selection;
    try {
      while (!loading && version === selection && report && (target !== active || rendered !== report)) {
        await replace(target, report);
      }
      if (version === selection && target === active) {
        setStatus(engineError || "Showing " + active.label + " charts.", Boolean(engineError));
      }
    } catch (error) {
      target = active;
      if (active) selector.value = active.key;
      engineError = (error.message || "Could not render charts.") + (active ? " Still showing " + active.label + "." : "");
      setStatus(engineError, true);
    } finally {
      drawing = false;
      if (version !== selection) draw();
    }
  }

  async function choose(event) {
    const key = selector.value;
    const engine = engines[key];
    if (!engine) return;
    const version = ++selection;
    loading = true;
    engineError = "";
    setStatus("Loading " + engine.label + " charts…");
    try {
      const [{ renderChart }] = await Promise.all([engine.adapter(), loadChartLibrary(engine)]);
      if (version !== selection) return;
      target = active?.key === key ? active : { key, label: engine.label, renderChart, notify: Boolean(event) };
    } catch (error) {
      if (version !== selection) return;
      target = active;
      if (active) selector.value = active.key;
      engineError = error.message + (active ? " Still showing " + active.label + "." : "");
      setStatus(engineError, true);
    } finally {
      if (version === selection) {
        loading = false;
        draw();
      }
    }
  }
  selector.addEventListener("change", choose);
  choose();

  return {
    pending() {
      report = null;
      slots.forEach(slot => slot.options.replaceChildren());
    },
    update(models, trendLimited) {
      report = { models, trendLimited };
      slots.forEach(slot => filterOptions(slot.options, models[slot.kind], filter));
      draw();
    },
    unavailable() {
      rendered = null;
      slots.forEach(slot => {
        discard(slot.current);
        slot.current = null;
        slot.plot.dataset.empty = "true";
        slot.note.textContent = "Bill data could not be loaded.";
      });
    },
    retry() {
      if (!target && !loading) choose();
    },
  };
}
