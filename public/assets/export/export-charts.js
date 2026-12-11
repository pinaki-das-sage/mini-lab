import { buildSpendModel } from "./export-chart-model.js";

const colors = ["#657be4", "#20a89b", "#e8ad57", "#ad81d6", "#e37f8b", "#9ba8bd"];
const money = new Intl.NumberFormat("en-US", { style: "currency", currency: "USD" });
const adapters = Object.create(null);

export function registerChartAdapter(name, adapter) {
  if (typeof name !== "string" || !name || typeof adapter !== "function") throw new Error("A chart adapter needs a name and factory.");
  if (Object.hasOwn(adapters, name)) throw new Error("Chart adapter already registered: " + name);
  adapters[name] = adapter;
}

registerChartAdapter("echarts", (container, model, { kind, overview }) => {
  if (typeof echarts === "undefined") throw new Error("Apache ECharts could not load from the CDN.");
  const chart = echarts.init(container);
  const common = { color: colors, aria: { enabled: true }, tooltip: { trigger: "item", renderMode: "richText" } };
  let option;
  if (kind === "allocation") {
    const data = model.allocation.map(item => ({ name: item.label, value: item.amount }));
    option = overview ? { series: [{ type: "pie", radius: ["60%", "80%"], label: { show: false }, data }],
      legend: { bottom: 0, type: "scroll" } } :
      { series: [{ type: "treemap", roam: false, nodeClick: false, breadcrumb: { show: false },
        label: { formatter: "{b}\n{c} USD", overflow: "truncate" }, data }] };
  } else if (kind === "concentration") {
    option = { tooltip: { trigger: "axis", renderMode: "richText", valueFormatter: value => Number(value).toFixed(1) + "%" },
      grid: { left: 55, right: 25, top: 25, bottom: 60 },
      xAxis: { type: "category", data: model.concentration.map(item => item.label), axisLabel: { show: false }, name: "Vendor rank", nameLocation: "middle", nameGap: 20 },
      yAxis: { type: "value", min: 0, max: 100, axisLabel: { formatter: "{value}%" } },
      series: [{ name: "Cumulative spend share", type: "line", areaStyle: { opacity: 0.12 }, data: model.concentration.map(item => item.amount) }] };
  } else {
    const zoom = !overview && model.ranking.length > 12;
    option = { tooltip: { trigger: "axis", renderMode: "richText", valueFormatter: value => money.format(value) },
      grid: { left: 150, right: zoom ? 55 : 25, top: 15, bottom: 35 },
      xAxis: { type: "value", min: 0, axisLabel: { formatter: value => Intl.NumberFormat("en", { notation: "compact" }).format(value) } },
      yAxis: { type: "category", data: model.ranking.map(item => item.label), inverse: true, axisLabel: { width: 120, overflow: "truncate" } },
      dataZoom: zoom ? [{ type: "slider", yAxisIndex: 0, startValue: 0, endValue: 11, right: 0 }, { type: "inside", yAxisIndex: 0, startValue: 0, endValue: 11 }] : [],
      series: [{ name: "Invoice value (USD)", type: "bar", data: model.ranking.map(item => item.amount), itemStyle: { color: colors[0], borderRadius: [0, 5, 5, 0] } }] };
  }
  try { chart.setOption({ ...common, ...option }); }
  catch (error) { chart.dispose(); throw error; }
  return { destroy: () => chart.dispose(), resize: () => chart.resize() };
});

registerChartAdapter("chartjs", (container, model, { kind, overview }) => {
  if (typeof Chart === "undefined") throw new Error("Chart.js could not load from the CDN.");
  const canvas = document.createElement("canvas");
  container.append(canvas);
  const allocation = kind === "allocation";
  const concentration = kind === "concentration";
  const values = allocation ? model.allocation : concentration ? model.concentration : model.ranking;
  const options = { responsive: true, maintainAspectRatio: false,
    plugins: { legend: { display: allocation, position: "bottom" }, tooltip: { callbacks: {
      label: context => (concentration ? context.parsed.y.toFixed(1) + "%" : money.format(allocation ? context.parsed : context.parsed.x))
    } } } };
  if (!allocation) {
    options.indexAxis = concentration ? "x" : "y";
    options.scales = concentration ? { x: { ticks: { display: false }, title: { display: true, text: "Vendor rank (highest spend first)" } }, y: { min: 0, max: 100, ticks: { callback: value => value + "%" } } } :
      { x: { beginAtZero: true }, y: { ticks: { autoSkip: false } } };
  } else options.cutout = overview ? "75%" : "55%";
  // Give every vendor a readable row; the surrounding panel scrolls on long reports.
  if (kind === "ranking" && !overview) container.style.height = Math.max(360, values.length * 30) + "px";
  let chart;
  try {
    chart = new Chart(canvas, { type: allocation ? "doughnut" : concentration ? "line" : "bar",
      data: { labels: values.map(item => item.label), datasets: [{ label: concentration ? "Cumulative spend share (%)" : "Invoice value (USD)",
        data: values.map(item => item.amount), backgroundColor: allocation ? colors : concentration ? "#657be422" : colors[0],
        borderColor: colors[0], borderRadius: allocation ? 0 : 5, fill: concentration, tension: 0 }] }, options });
  } catch (error) {
    Chart.getChart?.(canvas)?.destroy();
    canvas.remove();
    throw error;
  }
  return { destroy: () => chart.destroy(), resize: () => chart.resize() };
});

export function createSpendChart(container, library, data, options = {}) {
  const adapter = Object.hasOwn(adapters, library) ? adapters[library] : null;
  if (!adapter) throw new Error("Unknown chart library: " + library);
  const settings = { kind: "ranking", overview: false, ...options };
  if (!["ranking", "allocation", "concentration"].includes(settings.kind)) throw new Error("Unknown chart kind: " + settings.kind);
  return adapter(container, buildSpendModel(data, settings), settings);
}
