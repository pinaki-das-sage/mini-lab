import { chartAppearance } from "./appearance.js";
import { pointLabel } from "../chart-data.js";

export function renderChart(container, model, select) {
  const d3 = globalThis.d3;
  const { rows, series, kind, format, appearance } = chartAppearance("d3", model);
  function draw() {
    container.replaceChildren();
    const width = container.clientWidth;
    const height = container.clientHeight;
    if (!width || !height) return;
    const svg = d3.select(container).append("svg").attr("viewBox", [0, 0, width, height])
      .style("color", appearance.ink).attr("role", "group").attr("aria-label", kind + " chart");
    const tip = d3.select(container).append("div").attr("class", "ap-tooltip").attr("hidden", true);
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
      const legendHeight = Math.ceil(rows.length / 2) * 17;
      const centerY = (height - legendHeight - 5) / 2;
      const radius = Math.min(width / 2, centerY);
      const group = svg.append("g").attr("transform", "translate(" + width / 2 + "," + centerY + ")");
      const arcs = d3.pie().sort(null).value(row => row.value)(rows);
      const arc = d3.arc().innerRadius(radius * .57).outerRadius(radius * .9);
      bind(group.selectAll("path").data(arcs).join("path").attr("d", arc)
        .attr("fill", item => item.data.color).attr("stroke", "#fff").attr("stroke-width", 2),
      item => pointLabel(item.data, format), item => item.data.filter);
      const captions = svg.selectAll(".caption").data(rows).join("g")
        .attr("transform", (_, index) => "translate(" + ((index % 2) * width / 2 + 6) + "," + (height - legendHeight + 10 + Math.floor(index / 2) * 17) + ")");
      captions.append("circle").attr("r", 4).attr("cy", -4).attr("fill", row => row.color);
      captions.append("text").attr("x", 9).attr("font-size", 10).attr("fill", appearance.ink).text(row => {
        const limit = Math.max(8, Math.floor((width / 2 - 16) / 6));
        return row.label.length > limit ? row.label.slice(0, limit - 1) + "\u2026" : row.label;
      });
      return;
    }
    const compact = d3.format("~s");
    if (kind === "vendor" || kind === "currency") {
      const margin = Math.min(140, Math.floor(width * .35));
      const axisY = d3.scaleBand().domain(d3.range(rows.length)).range([5, height - 24]).padding(.24);
      const axisX = d3.scaleLinear().domain([0, d3.max(rows, row => row.value) || 1]).nice().range([margin, width - 18]);
      const center = index => axisY(index) + axisY.bandwidth() / 2;
      svg.append("g").attr("transform", "translate(0," + (height - 24) + ")").call(d3.axisBottom(axisX).ticks(4, "~s"));
      svg.append("g").attr("transform", "translate(" + margin + ",0)").call(d3.axisLeft(axisY).tickSize(0)
        .tickFormat(index => {
          const label = rows[index].label;
          const limit = Math.floor(margin / 6);
          return label.length > limit ? label.slice(0, limit - 1) + "…" : label;
        }));
      const marks = svg.selectAll(".ap-d3-point").data(rows).join("g").attr("class", "ap-d3-point");
      marks.append("line").attr("x1", margin).attr("x2", row => axisX(row.value))
        .attr("y1", (_, index) => center(index)).attr("y2", (_, index) => center(index))
        .attr("stroke", row => row.color).attr("stroke-width", 3);
      const radius = Math.min(6, axisY.bandwidth() / 2);
      marks.append("circle").attr("cx", row => axisX(row.value)).attr("cy", (_, index) => center(index))
        .attr("r", radius).attr("fill", row => row.color);
      // Make the full row clickable, even for very small values.
      marks.append("rect").attr("x", margin).attr("y", (_, index) => axisY(index))
        .attr("width", width - margin).attr("height", axisY.bandwidth()).attr("fill", "transparent");
      bind(marks, row => pointLabel(row, format), row => row.filter);
      return;
    }

    const columns = width < 420 ? 2 : 3;
    const top = Math.ceil(series.length / columns) * 16 + 8;
    const legend = svg.selectAll(".legend").data(series).join("g")
      .attr("transform", (_, index) => "translate(" + (index % columns * width / columns + 7) + "," + (Math.floor(index / columns) * 16 + 12) + ")");
    legend.append("circle").attr("r", 4).attr("cy", -3).attr("fill", item => item.color);
    legend.append("text").attr("x", 8).attr("font-size", 10).attr("fill", appearance.ink).text(item => width < 420 && item.key === "approved" ? "Approved" : item.label);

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
  let previousWidth = container.clientWidth;
  let previousHeight = container.clientHeight;
  return { destroy: () => container.replaceChildren(), resize() {
    const { clientWidth, clientHeight } = container;
    if (clientWidth === previousWidth && clientHeight === previousHeight) return;
    previousWidth = clientWidth;
    previousHeight = clientHeight;
    draw();
  } };
}
