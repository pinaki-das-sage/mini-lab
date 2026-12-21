import { reportPlot } from "./report-presentation.js";
import { chartAppearance } from "./appearance.js";
import { pointLabel } from "../chart-data.js";

const compact = value => Intl.NumberFormat(undefined, { notation: "compact" }).format(value);

export function renderChart(container, model, select) {
  const { rows, series, kind, format, appearance } = chartAppearance("chartjs", model);
  const canvas = document.createElement("canvas");
  const plot = reportPlot(container, { ...model, rows, series }, select);
  plot.append(canvas);
  const trend = kind === "trend";
  const pie = kind === "approval";
  function barColor({ chart, dataIndex }) {
    const { chartArea, ctx } = chart;
    const color = rows[dataIndex]?.color ?? appearance.accent;
    if (!chartArea || chartArea.left === chartArea.right) return color;
    const gradient = ctx.createLinearGradient(chartArea.left, 0, chartArea.right, 0);
    gradient.addColorStop(0, appearance.ink);
    gradient.addColorStop(1, color);
    return gradient;
  }
  const config = {
    type: pie ? "doughnut" : "bar",
    data: { labels: rows.map(row => row.label), datasets: trend
      ? series.map(item => ({ label: item.label, data: item.values, backgroundColor: item.color, borderRadius: 4, maxBarThickness: 42 }))
      : [{ data: rows.map(row => row.value), backgroundColor: pie ? rows.map(row => row.color) : barColor, borderRadius: pie ? 0 : 8, maxBarThickness: 24, ...(pie ? { borderColor: "#fbfaff", hoverOffset: 5 } : {}) }] },
    options: {
      animation: false, color: appearance.ink, ...(pie ? { cutout: "68%" } : {}), responsive: true, maintainAspectRatio: false,
      onClick: (_event, [hit]) => {
        if (!hit) return;
        const point = rows[hit.index];
        select({ ...point.filter, ...(trend ? series[hit.datasetIndex].filter : {}) });
      },
      onHover: (event, hits) => { if (event.native?.target) event.native.target.style.cursor = hits.length ? "pointer" : "default"; },
      plugins: {
        legend: { display: false },
        tooltip: { callbacks: {
          title: items => trend ? items[0]?.label : "",
          label: context => trend ? context.dataset.label + " · " + format(context.raw) : pointLabel(rows[context.dataIndex], format),
        } },
      },
    },
  };
  if (!trend && !pie) {
    config.options.layout = { padding: { right: 50 } };
    config.plugins = [{
      id: "reportBarLabels",
      afterDatasetsDraw(chart) {
        const { ctx } = chart;
        ctx.save();
        ctx.font = "11px system-ui";
        ctx.fillStyle = appearance.ink;
        ctx.textAlign = "left";
        ctx.textBaseline = "middle";
        chart.getDatasetMeta(0).data.forEach((bar, index) => {
          ctx.fillText(compact(rows[index].value), bar.x + 5, bar.y);
        });
        ctx.restore();
      },
    }];
  }
  if (!pie) {
    config.options.indexAxis = trend ? "x" : "y";
    config.options.scales = trend ? {
      x: { stacked: true, ticks: { maxTicksLimit: 8 }, grid: { display: false } },
      y: { stacked: true, beginAtZero: true, grid: { color: appearance.grid }, ticks: { precision: 0 } },
    } : {
      x: { beginAtZero: true, grid: { color: appearance.grid }, ticks: { callback: compact } },
      y: { grid: { display: false }, ticks: { autoSkip: false, callback(value) {
        const label = this.getLabelForValue(value);
        const length = container.clientWidth < 410 ? 13 : 23;
        return label.length > length ? label.slice(0, length) + "…" : label;
      } } },
    };
  }
  let chart;
  try {
    chart = new globalThis.Chart(canvas, config);
  } catch (error) {
    globalThis.Chart.getChart(canvas)?.destroy();
    canvas.remove();
    throw error;
  }
  return { destroy: () => chart.destroy(), resize: () => chart.resize() };
}
