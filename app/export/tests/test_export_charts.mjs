import assert from "node:assert/strict";
import { createSpendChart, registerChartAdapter } from "../../../public/assets/export/export-charts.js";

const data = [{ vendorId: "9", vendor: "Example", amount: 12.34 }];
const container = { style: {}, children: [], append(element) { this.children.push(element); } };
let options;
let destroyed = 0;
let resized = 0;
globalThis.document = { createElement: () => ({}) };
globalThis.echarts = { init: () => ({
  setOption(value) { options = value; },
  dispose() { destroyed++; },
  resize() { resized++; }
}) };
let chart = createSpendChart(container, "echarts", data);
assert.deepEqual(options.yAxis.data, ["Example (9)"]);
assert.deepEqual(options.series[0].data, [12.34]);
chart.resize();
chart.destroy();
assert.equal(destroyed, 1);
assert.equal(resized, 1);

globalThis.Chart = class {
  constructor(canvas, value) { options = value; }
  destroy() { destroyed++; }
  resize() { resized++; }
};
chart = createSpendChart(container, "chartjs", data);
assert.deepEqual(options.data.labels, ["Example (9)"]);
assert.deepEqual(options.data.datasets[0].data, [12.34]);
chart.destroy();
assert.equal(destroyed, 2);
assert.throws(() => createSpendChart(container, "missing", data), /Unknown chart library/);
delete globalThis.Chart;
assert.throws(() => createSpendChart(container, "chartjs", data), /could not load/);
console.log("Export chart adapter checks passed.");

chart = createSpendChart(container, "echarts", data, { kind: "allocation", overview: false });
assert.equal(options.series[0].type, "treemap");
assert.equal(options.series[0].data[0].value, 12.34);
chart.destroy();
chart = createSpendChart(container, "echarts", data, { kind: "allocation", overview: true });
assert.equal(options.series[0].type, "pie");
chart.destroy();
chart = createSpendChart(container, "echarts", data, { kind: "concentration" });
assert.equal(options.series[0].type, "line");
assert.deepEqual(options.series[0].data, [100]);
chart.destroy();
// A long report keeps all data and enables ECharts navigation.
const many = Array.from({ length: 20 }, (_, i) => ({ vendorId: String(i), vendor: "Vendor " + i, amount: 20 - i }));
chart = createSpendChart(container, "echarts", many);
assert.equal(options.series[0].data.length, 20);
assert.equal(options.dataZoom[0].endValue, 11);
chart.destroy();
globalThis.Chart = class {
  constructor(canvas, value) { options = value; }
  destroy() {}
  resize() {}
};
chart = createSpendChart(container, "chartjs", data, { kind: "allocation" });
assert.equal(options.type, "doughnut");
assert.equal(options.options.plugins.tooltip.callbacks.label({ parsed: 12.34 }), "$12.34");
chart.destroy();
chart = createSpendChart(container, "chartjs", data, { kind: "concentration" });
assert.equal(options.type, "line");
assert.deepEqual(options.data.datasets[0].data, [100]);
assert.equal(options.options.scales.y.max, 100);
chart.destroy();
registerChartAdapter("test-consumer", (element, model, settings) => {
  assert.equal(element, container);
  assert.equal(model.total, 12.34);
  assert.equal(settings.kind, "allocation");
  return { destroy() {}, resize() {} };
});
createSpendChart(container, "test-consumer", data, { kind: "allocation" }).destroy();
assert.throws(() => registerChartAdapter("echarts", () => {}), /already registered/);
assert.throws(() => createSpendChart(container, "toString", data), /Unknown chart library/);
assert.throws(() => createSpendChart(container, "echarts", data, { kind: "missing" }), /Unknown chart kind/);
let disposed = false;
globalThis.echarts = { init: () => ({ setOption() { throw new Error("render failed"); }, dispose() { disposed = true; } }) };
assert.throws(() => createSpendChart(container, "echarts", data), /render failed/);
assert.equal(disposed, true);
console.log("Detailed chart, registration and cleanup checks passed.");
