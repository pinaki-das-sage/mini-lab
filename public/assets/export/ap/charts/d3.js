import { reportPlot } from "./report-presentation.js";
import { chartAppearance } from "./appearance.js";
import { pointLabel } from "../chart-data.js";

let nextGradientId = 0;

export function renderChart(container, model, select) {
  const d3 = globalThis.d3;
  const { rows, series, kind, format, appearance } = chartAppearance("d3", model);
  const plot = reportPlot(container, { ...model, rows, series }, select);
  function draw() {
    plot.replaceChildren();
    const width = plot.clientWidth;
    const height = plot.clientHeight;
    if (!width || !height) return;
    const svg = d3.select(plot).append("svg").attr("viewBox", [0, 0, width, height])
      .style("color", appearance.ink).attr("role", "group").attr("aria-label", kind + " chart");
    const tip = d3.select(plot).append("div").attr("class", "ap-tooltip").attr("hidden", true);
    const bind = (marks, label, filter) => marks.attr("tabindex", 0).attr("role", "button").attr("aria-label", label)
      .on("mouseenter focus", (_, datum) => tip.text(label(datum)).attr("hidden", null))
      .on("mouseleave blur", () => tip.attr("hidden", true))
      .on("click", (_, datum) => select(filter(datum)))
      .on("keydown", (event, datum) => {
        if (event.key === "Enter" || event.key === " ") {
          event.preventDefault();
          select(filter(datum));
        }
      });

    if (kind === "approval") {
      const centerY = height / 2;
      const radius = Math.min(width / 2, centerY);
      const group = svg.append("g").attr("transform", "translate(" + width / 2 + "," + centerY + ")");
      const arcs = d3.pie().sort(null).value(row => row.value)(rows);
      const arc = d3.arc().innerRadius(radius * .57).outerRadius(radius * .9);
      bind(group.selectAll("path").data(arcs).join("path").attr("d", arc)
        .attr("fill", item => item.data.color).attr("stroke", "#fff").attr("stroke-width", 2),
      item => pointLabel(item.data, format), item => item.data.filter);
      return;
    }
    const compact = d3.format("~s");
    if (kind === "vendor" || kind === "currency") {
      const margin = Math.min(140, Math.floor(width * .35));
      const axisY = d3.scaleBand().domain(d3.range(rows.length)).range([5, height - 24]).padding(.24);
      const axisX = d3.scaleLinear().domain([0, d3.max(rows, row => row.value) || 1]).nice().range([margin, width - 50]);
      const center = index => axisY(index) + axisY.bandwidth() / 2;
      svg.append("g").attr("transform", "translate(0," + (height - 24) + ")").call(d3.axisBottom(axisX).ticks(4, "~s"));
      svg.append("g").attr("transform", "translate(" + margin + ",0)").call(d3.axisLeft(axisY).tickSize(0)
        .tickFormat(index => {
          const label = rows[index].label;
          const limit = Math.floor(margin / 6);
          return label.length > limit ? label.slice(0, limit - 1) + "…" : label;
        }));
      const gradientId = "ap-d3-line-" + nextGradientId++;
      const gradient = svg.append("defs").append("linearGradient").attr("id", gradientId)
        .attr("gradientUnits", "userSpaceOnUse").attr("x1", margin).attr("x2", width - 50);
      gradient.append("stop").attr("offset", "0%").attr("stop-color", appearance.ink);
      gradient.append("stop").attr("offset", "100%").attr("stop-color", appearance.accent);
      const marks = svg.selectAll(".ap-d3-point").data(rows).join("g").attr("class", "ap-d3-point");
      marks.append("line").attr("x1", margin).attr("x2", row => axisX(row.value))
        .attr("y1", (_, index) => center(index)).attr("y2", (_, index) => center(index))
        .attr("stroke", "url(#" + gradientId + ")").attr("stroke-width", 3);
      const radius = Math.min(6, axisY.bandwidth() / 2);
      marks.append("circle").attr("cx", row => axisX(row.value)).attr("cy", (_, index) => center(index))
        .attr("r", radius).attr("fill", row => row.color);
      marks.append("text").attr("x", row => axisX(row.value) + radius + 4)
        .attr("y", (_, index) => center(index)).attr("dominant-baseline", "central")
        .attr("font-size", 11).attr("fill", appearance.ink).text(row => compact(row.value));
      // Make the full row clickable, even for very small values.
      marks.append("rect").attr("x", margin).attr("y", (_, index) => axisY(index))
        .attr("width", width - margin).attr("height", axisY.bandwidth()).attr("fill", "transparent");
      bind(marks, row => pointLabel(row, format), row => row.filter);
      return;
    }

    const top = 12;
    const stacked = d3.stack().keys(d3.range(series.length)).value((index, key) => series[key].values[index])(d3.range(rows.length));
    const axisX = d3.scaleBand().domain(d3.range(rows.length)).range([42, width - 10]).padding(.17);
    const axisY = d3.scaleLinear().domain([0, d3.max(stacked.at(-1), point => point[1]) || 1]).nice().range([height - 27, top]);
    const step = Math.max(1, Math.ceil(rows.length / Math.max(2, Math.floor(width / 85))));
    svg.append("g").attr("transform", "translate(0," + (height - 27) + ")")
      .call(d3.axisBottom(axisX).tickValues(axisX.domain().filter(index => index % step === 0)).tickFormat(index => rows[index].label));
    svg.append("g").attr("transform", "translate(42,0)").call(d3.axisLeft(axisY)
      .tickValues(axisY.ticks(5).filter(Number.isInteger)).tickFormat(compact));
    stacked.forEach((layer, key) => {
      bind(svg.append("g").attr("fill", series[key].color).selectAll("rect")
        .data(layer.filter(point => point[1] > point[0])).join("rect")
        .attr("x", point => axisX(point.data)).attr("y", point => axisY(point[1]))
        .attr("height", point => axisY(point[0]) - axisY(point[1])).attr("width", axisX.bandwidth()),
      point => rows[point.data].label + " / " + series[key].label + " / " + format(point[1] - point[0]),
      point => ({ ...rows[point.data].filter, ...series[key].filter }));
    });
  }
  draw();
  let previousWidth = plot.clientWidth;
  let previousHeight = plot.clientHeight;
  return { destroy: () => plot.replaceChildren(), resize() {
    const { clientWidth, clientHeight } = container;
    if (clientWidth === previousWidth && clientHeight === previousHeight) return;
    previousWidth = clientWidth;
    previousHeight = clientHeight;
    draw();
  } };
}
