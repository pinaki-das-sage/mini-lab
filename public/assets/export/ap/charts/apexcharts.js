import { pointLabel } from "../chart-data.js";

export async function renderChart(container, model, select) {
  const { rows, series, kind, format } = model;
  const trend = kind === "trend";
  const approval = kind === "approval";
  const allocation = kind === "gl";
  const points = allocation ? rows.filter(row => row.value > 0) : rows;
  const compact = new Intl.NumberFormat(undefined, { notation: "compact" });

  function selectedPoint(seriesIndex, dataPointIndex) {
    if (trend) {
      const point = rows[dataPointIndex];
      const status = series[seriesIndex];
      return point && status ? { ...point, value: status.values[dataPointIndex],
        label: point.label + " / " + status.label, filter: { ...point.filter, status: status.key } } : null;
    }
    return points[dataPointIndex] ?? (approval ? points[seriesIndex] : null);
  }

  const options = {
    chart: {
      type: approval ? "donut" : allocation ? "treemap" : "bar",
      width: "100%", height: "100%", fontFamily: "system-ui", stacked: trend,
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
      : [{ name: allocation ? "Line value" : "Invoice value",
        data: points.map(point => ({ x: point.label, y: point.value, fillColor: point.color })) }],
    legend: { show: trend || approval, position: approval ? "bottom" : "top", fontSize: "11px" },
    dataLabels: { enabled: allocation },
    tooltip: {
      shared: false, intersect: true,
      custom: ({ seriesIndex, dataPointIndex }) => {
        const point = selectedPoint(seriesIndex, dataPointIndex);
        const content = document.createElement("div");
        content.className = "ap-apex-tooltip";
        content.textContent = point ? pointLabel(point, format) : "";
        return content;
      },
    },
  };

  if (approval) {
    options.labels = points.map(point => point.label);
  } else if (allocation) {
    options.plotOptions = { treemap: { distributed: true, enableShades: false } };
  } else {
    options.plotOptions = { bar: { horizontal: !trend, borderRadius: trend ? 0 : 4 } };
    if (trend) {
      const step = Math.max(1, Math.ceil(rows.length / 6));
      const visible = new Set(rows.filter((_row, index) => index % step === 0).map(row => row.label));
      options.xaxis = { categories: rows.map(row => row.label),
        labels: { formatter: value => visible.has(value) ? value : "", rotate: 0 } };
      options.yaxis = { forceNiceScale: true, decimalsInFloat: 0 };
    } else {
      options.xaxis = { labels: { formatter: value => Number.isFinite(Number(value)) ? compact.format(value) : value } };
      options.yaxis = { labels: { maxWidth: 120 } };
    }
  }

  const chart = new globalThis.ApexCharts(container, options);
  try {
    await chart.render();
  } catch (error) {
    chart.destroy();
    throw error;
  }
  // ApexCharts observes its parent size and cleans up that observer on destroy.
  return { destroy: () => chart.destroy(), resize() {} };
}
