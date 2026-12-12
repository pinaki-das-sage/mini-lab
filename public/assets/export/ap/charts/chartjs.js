import { pointLabel } from "../chart-data.js";

const compact = value => Intl.NumberFormat(undefined, { notation: "compact" }).format(value);

export function renderChart(container, model, select) {
  const { rows, series, kind, format } = model;
  const canvas = document.createElement("canvas");
  container.append(canvas);
  const trend = kind === "trend";
  const pie = kind === "approval";
  const config = {
    type: pie ? "doughnut" : "bar",
    data: { labels: rows.map(row => row.label), datasets: trend
      ? series.map(item => ({ label: item.label, data: item.values, backgroundColor: item.color }))
      : [{ data: rows.map(row => row.value), backgroundColor: rows.map(row => row.color), borderRadius: pie ? 0 : 4 }] },
    options: {
      animation: false, responsive: true, maintainAspectRatio: false,
      onClick: (_event, [hit]) => {
        if (!hit) return;
        const point = rows[hit.index];
        select(trend ? { ...point.filter, status: series[hit.datasetIndex].key } : point.filter);
      },
      onHover: (event, hits) => { if (event.native?.target) event.native.target.style.cursor = hits.length ? "pointer" : "default"; },
      plugins: {
        legend: { display: trend || pie, position: pie ? "bottom" : "top",
          labels: { boxWidth: 9, boxHeight: 9, font: { size: 10 } } },
        tooltip: { callbacks: {
          title: items => trend ? items[0]?.label : "",
          label: context => trend ? context.dataset.label + " · " + format(context.raw) : pointLabel(rows[context.dataIndex], format),
        } },
      },
    },
  };
  if (!pie) {
    config.options.indexAxis = trend ? "x" : "y";
    config.options.scales = trend ? {
      x: { stacked: true, ticks: { maxTicksLimit: 8 }, grid: { display: false } },
      y: { stacked: true, beginAtZero: true, ticks: { precision: 0 } },
    } : {
      x: { beginAtZero: true, ticks: { callback: compact } },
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
