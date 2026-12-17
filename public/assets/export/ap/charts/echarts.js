import { chartAppearance } from "./appearance.js";
import { pointLabel } from "../chart-data.js";

export function renderChart(container, model, select) {
  const { rows, series, kind, format, appearance } = chartAppearance("echarts", model);
  const chart = globalThis.echarts.init(container, null, { renderer: "canvas" });
  const trend = kind === "trend";
  const common = { animation: false, textStyle: { fontFamily: "system-ui", color: appearance.ink },
    tooltip: { confine: true, renderMode: "richText" } };
  let options;
  if (kind === "approval") {
    const data = rows.map(row => ({
      name: row.label, value: row.value, itemStyle: { color: row.color }, point: row,
    }));
    const formattedPoint = item => pointLabel(item.data.point, format);
    options = {
      tooltip: { ...common.tooltip, formatter: formattedPoint },
      series: [{
        type: "pie", radius: ["35%", "78%"], center: ["50%", "45%"], data,
        label: { show: false }, itemStyle: { borderColor: "#fff", borderWidth: 2 },
      }],
    };
    options.legend = { type: "scroll", bottom: 4 };
  } else {
    const labelWidth = Math.min(125, Math.floor(container.clientWidth * .35));
    const categories = { type: "category", data: rows.map(row => row.label),
      axisLabel: trend ? { hideOverlap: true, color: appearance.ink } : { width: labelWidth, overflow: "truncate", color: appearance.ink } };
    const axis = { type: "value", minInterval: trend ? 1 : null,
      splitLine: { lineStyle: { color: appearance.grid, type: "dashed" } },
      axisLabel: { color: appearance.ink, formatter: value => Intl.NumberFormat(undefined, { notation: "compact" }).format(value) } };
    options = {
      tooltip: { ...common.tooltip, trigger: "item",
        formatter: item => trend
          ? item.name + " / " + item.seriesName + " / " + format(item.value)
          : pointLabel(rows[item.dataIndex], format) },
      grid: { left: trend ? 42 : labelWidth + 12, right: 22, top: trend ? 35 : 8, bottom: 30 },
      xAxis: trend ? categories : axis, yAxis: trend ? axis : { ...categories, inverse: true },
      series: trend ? series.map(item => ({ name: item.label, type: "bar", stack: "invoices",
        data: item.values, itemStyle: { color: item.color } }))
        : [{ type: "bar", barMaxWidth: 24, data: rows.map(row => ({ value: row.value, itemStyle: { color: row.color } })),
          itemStyle: { borderRadius: [0, 2, 2, 0] } }],
    };
    if (trend) options.legend = { type: "scroll", top: 0 };
  }
  try {
    chart.setOption({ ...common, ...options });
    chart.on("click", event => {
      const point = event.data?.point ?? rows[event.dataIndex];
      if (!point) return;
      select({ ...point.filter, ...(trend ? series[event.seriesIndex].filter : {}) });
    });
  } catch (error) {
    chart.dispose();
    throw error;
  }
  return { destroy: () => chart.dispose(), resize: () => chart.resize() };
}
