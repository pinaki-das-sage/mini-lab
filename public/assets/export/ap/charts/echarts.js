import { pointLabel } from "../chart-data.js";

export function renderChart(container, model, select) {
  const { rows, series, kind, format } = model;
  const chart = globalThis.echarts.init(container, null, { renderer: "canvas" });
  const trend = kind === "trend";
  const common = { animation: false, textStyle: { fontFamily: "system-ui" },
    tooltip: { confine: true, renderMode: "richText" } };
  let options;
  if (kind === "approval" || kind === "gl") {
    const data = rows.filter(row => row.value > 0).map(row => ({
      name: row.label, value: row.value, itemStyle: { color: row.color }, point: row,
    }));
    const formattedPoint = item => pointLabel(item.data.point, format);
    options = {
      tooltip: { ...common.tooltip, formatter: formattedPoint },
      series: kind === "approval" ? [{
        type: "pie", radius: ["44%", "72%"], center: ["50%", "45%"], data,
        label: { show: false }, itemStyle: { borderColor: "#fff", borderWidth: 2 },
      }] : [{
        type: "treemap", data, roam: false, nodeClick: false, breadcrumb: { show: false },
        left: 0, top: 0, right: 0, bottom: 0, label: { overflow: "truncate" },
        itemStyle: { gapWidth: 3, borderColor: "#fff" },
      }],
    };
    if (kind === "approval") options.legend = { type: "scroll", bottom: 4 };
  } else {
    const labelWidth = Math.min(125, Math.floor(container.clientWidth * .35));
    const categories = { type: "category", data: rows.map(row => row.label),
      axisLabel: trend ? { hideOverlap: true } : { width: labelWidth, overflow: "truncate" } };
    const axis = { type: "value", minInterval: trend ? 1 : null,
      axisLabel: { formatter: value => Intl.NumberFormat(undefined, { notation: "compact" }).format(value) } };
    options = {
      tooltip: { ...common.tooltip, trigger: "item",
        formatter: item => trend
          ? item.name + " / " + item.seriesName + " / " + format(item.value)
          : pointLabel(rows[item.dataIndex], format) },
      grid: { left: trend ? 42 : labelWidth + 12, right: 22, top: trend ? 35 : 8, bottom: 30 },
      xAxis: trend ? categories : axis, yAxis: trend ? axis : { ...categories, inverse: true },
      series: trend ? series.map(item => ({ name: item.label, type: "bar", stack: "invoices",
        data: item.values, itemStyle: { color: item.color } }))
        : [{ type: "bar", data: rows.map(row => row.value), itemStyle: { color: "#117e72", borderRadius: [0, 4, 4, 0] } }],
    };
    if (trend) options.legend = { type: "scroll", top: 0 };
  }
  try {
    chart.setOption({ ...common, ...options });
    chart.on("click", event => {
      const point = event.data?.point ?? rows[event.dataIndex];
      if (!point) return;
      select(trend ? { ...point.filter, status: series[event.seriesIndex].key } : point.filter);
    });
  } catch (error) {
    chart.dispose();
    throw error;
  }
  return { destroy: () => chart.dispose(), resize: () => chart.resize() };
}
