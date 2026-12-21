import { reportPlot } from "./report-presentation.js";
import { chartAppearance } from "./appearance.js";
import { pointLabel } from "../chart-data.js";

export async function renderChart(container, model, select) {
  const { rows, series, kind, format, appearance } = chartAppearance("apexcharts", model);
  const trend = kind === "trend";
  const approval = kind === "approval";
  const points = rows;
  const compact = new Intl.NumberFormat(undefined, { notation: "compact" });

  function selectedPoint(seriesIndex, dataPointIndex) {
    if (trend) {
      const point = rows[dataPointIndex];
      const status = series[seriesIndex];
      return point && status ? { ...point, value: status.values[dataPointIndex],
        label: point.label + " / " + status.label, filter: { ...point.filter, ...status.filter } } : null;
    }
    return points[dataPointIndex] ?? (approval ? points[seriesIndex] : null);
  }

  const options = {
    chart: {
      type: approval ? "donut" : "bar",
      width: "100%", height: "100%", fontFamily: "system-ui", foreColor: appearance.ink, stacked: trend,
      animations: { enabled: false }, toolbar: { show: false }, redrawOnParentResize: true,
      events: {
        dataPointSelection: (_event, _chart, { seriesIndex, dataPointIndex }) => {
          const point = selectedPoint(seriesIndex, dataPointIndex);
          if (point) select(point.filter);
        },
      },
    },
    colors: trend ? series.map(item => item.color) : points.map(point => point.color),
    series: trend ? series.map(item => ({ name: item.label, data: item.values }))
      : approval ? points.map(point => point.value)
      : [{ name: "Bills",
        data: points.map(point => ({ x: point.label, y: point.value, fillColor: point.color })) }],
    legend: { show: false },
    fill: trend || approval ? { type: "solid" } : {
      type: "gradient",
      gradient: { type: "horizontal", gradientToColors: ["#7651cf"], opacityFrom: 1, opacityTo: 1, stops: [0, 100] },
    },
    grid: { borderColor: appearance.grid, strokeDashArray: 0 },
    dataLabels: { enabled: false },
    tooltip: {
      shared: false, intersect: true,
      custom: ({ seriesIndex, dataPointIndex }) => {
        const point = selectedPoint(seriesIndex, dataPointIndex);
        const content = document.createElement("div");
        content.className = "ap-apex-tooltip";
        content.textContent = point ? pointLabel(point, format) : "";
        // Serialize the text-only element for the pinned ApexCharts build.
        return content.outerHTML;
      },
    },
  };

  if (approval) {
    options.labels = points.map(point => point.label);
    options.stroke = { width: 2, colors: ["#fff"] };
    options.plotOptions = { pie: { donut: { size: "57%" } } };
  } else {
    options.plotOptions = { bar: { horizontal: !trend, borderRadius: trend ? 3 : 5, barHeight: "58%" } };
    if (trend) {
      const step = Math.max(1, Math.ceil(rows.length / 6));
      const visible = new Set(rows.filter((_row, index) => index % step === 0).map(row => row.label));
      options.xaxis = { categories: rows.map(row => row.label),
        labels: { formatter: value => visible.has(value) ? value : "", rotate: 0 } };
      options.yaxis = { forceNiceScale: true, decimalsInFloat: 0 };
    } else {
      options.plotOptions.bar.dataLabels = { position: "top" };
      options.grid.padding = { right: 54 };
      options.dataLabels = {
        enabled: true, textAnchor: "start", offsetX: 5,
        style: { fontSize: "11px", colors: [appearance.ink] },
        background: { enabled: false },
        formatter: value => compact.format(value),
      };
      options.xaxis = { labels: { formatter: value => Number.isFinite(Number(value)) ? compact.format(value) : value } };
      options.yaxis = { labels: { maxWidth: 120 } };
    }
  }

  const plot = reportPlot(container, { ...model, rows, series }, select);
  const chart = new globalThis.ApexCharts(plot, options);
  try {
    await chart.render();
  } catch (error) {
    chart.destroy();
    throw error;
  }
  // ApexCharts observes its parent size and cleans up that observer on destroy.
  return { destroy: () => chart.destroy(), resize() {} };
}
