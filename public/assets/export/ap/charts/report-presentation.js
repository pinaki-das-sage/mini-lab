import { number } from "../chart-data.js";

/** Builds the shared report chrome and returns the element the adapter draws into. */
export function reportPlot(container, model, select) {
  const { rows, series, kind, format } = model;
  const trend = kind === "trend";
  const approval = kind === "approval";
  let plot = container;
  if (trend) {
    container.classList.add("ap-report-trend-layout");
    const summary = document.createElement("div");
    summary.className = "ap-report-trend-summary";
    const total = document.createElement("span");
    total.textContent = "Total bills";
    const count = document.createElement("strong");
    count.textContent = number(model.billCount);
    total.append(count);
    const period = document.createElement("span");
    period.textContent = model.period;
    summary.append(total, period);
    plot = document.createElement("div");
    plot.className = "ap-report-trend-plot";
    const legend = document.createElement("ul");
    legend.className = "ap-report-trend-legend";
    legend.setAttribute("aria-label", "Bill progress series");
    for (const item of series) {
      const entry = document.createElement("li");
      const marker = document.createElement("span");
      marker.style.backgroundColor = item.color;
      marker.setAttribute("aria-hidden", "true");
      entry.append(marker, item.label);
      legend.append(entry);
    }
    container.append(summary, plot, legend);
  }
  if (approval) {
    container.classList.add("ap-report-status-layout");
    plot = document.createElement("div");
    plot.className = "ap-report-status-pie";
    const legend = document.createElement("div");
    legend.className = "ap-report-status-legend";
    legend.setAttribute("role", "group");
    legend.setAttribute("aria-label", "Workflow status filters");
    for (const point of rows) {
      const control = document.createElement("button");
      control.type = "button";
      control.setAttribute("aria-pressed", String(Boolean(point.selected)));
      const dot = document.createElement("span");
      dot.className = "ap-report-status-dot";
      dot.style.backgroundColor = point.color;
      dot.setAttribute("aria-hidden", "true");
      const label = document.createElement("span");
      label.textContent = point.label;
      const value = document.createElement("strong");
      value.textContent = [format(point.value), point.description].filter(Boolean).join(" \u00b7 ");
      control.append(dot, label, value);
      control.addEventListener("click", () => select(point.filter));
      legend.append(control);
    }
    const ring = document.createElement("div");
    ring.className = "ap-report-status-ring";
    const center = document.createElement("div");
    center.className = "ap-report-status-total";
    const value = document.createElement("strong");
    value.textContent = format(rows.reduce((sum, point) => sum + point.value, 0));
    const label = document.createElement("span");
    label.textContent = model.measureLabel;
    center.append(value, label);
    ring.append(plot, center);
    container.append(ring, legend);
  }

  return plot;
}
