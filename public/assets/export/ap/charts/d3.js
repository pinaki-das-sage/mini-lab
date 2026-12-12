import { pointLabel } from "../chart-data.js";

export function renderChart(container, model, select) {
  const d3 = globalThis.d3;
  const { rows, series, kind, format } = model;
  function draw() {
    container.replaceChildren();
    const width = container.clientWidth;
    const height = container.clientHeight;
    if (!width || !height) return;
    const svg = d3.select(container).append("svg").attr("viewBox", [0, 0, width, height])
      .attr("role", "group").attr("aria-label", kind + " chart");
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
      const radius = Math.min(width / 2, (height - 54) / 2);
      const group = svg.append("g").attr("transform", "translate(" + width / 2 + "," + (height - 42) / 2 + ")");
      const arcs = d3.pie().sort(null).value(row => row.value)(rows);
      const arc = d3.arc().innerRadius(radius * .57).outerRadius(radius * .9);
      bind(group.selectAll("path").data(arcs).join("path").attr("d", arc)
        .attr("fill", item => item.data.color).attr("stroke", "#fff").attr("stroke-width", 2),
      item => pointLabel(item.data, format), item => item.data.filter);
      const captions = svg.selectAll(".caption").data(rows).join("g")
        .attr("transform", (_, index) => "translate(" + ((index % 2) * width / 2 + 6) + "," + (height - 25 + Math.floor(index / 2) * 17) + ")");
      captions.append("circle").attr("r", 4).attr("cy", -4).attr("fill", row => row.color);
      captions.append("text").attr("x", 9).attr("font-size", 10).text(row => row.label);
      return;
    }
    if (kind === "gl") {
      const root = d3.hierarchy({ children: rows.filter(row => row.value > 0) }).sum(row => row.value ?? 0);
      const layout = d3.treemap().size([width, height]).paddingInner(3)(root);
      const cells = svg.selectAll("svg").data(layout.leaves()).join("svg")
        .attr("x", node => node.x0).attr("y", node => node.y0)
        .attr("width", node => node.x1 - node.x0).attr("height", node => node.y1 - node.y0);
      bind(cells.append("rect").attr("width", "100%").attr("height", "100%").attr("rx", 3)
        .attr("fill", node => node.data.color), node => pointLabel(node.data, format), node => node.data.filter);
      cells.append("text").attr("x", 8).attr("y", 17).attr("fill", "#fff").attr("font-size", 11)
        .attr("pointer-events", "none").text(node => node.data.label);
      return;
    }
    const compact = d3.format("~s");
    if (kind === "vendor") {
      const margin = Math.min(140, Math.floor(width * .35));
      const axisY = d3.scaleBand().domain(d3.range(rows.length)).range([5, height - 24]).padding(.24);
      const axisX = d3.scaleLinear().domain([0, d3.max(rows, row => row.value) || 1]).nice().range([margin, width - 14]);
      svg.append("g").attr("transform", "translate(0," + (height - 24) + ")").call(d3.axisBottom(axisX).ticks(4, "~s"));
      svg.append("g").attr("transform", "translate(" + margin + ",0)").call(d3.axisLeft(axisY).tickSize(0)
        .tickFormat(index => {
          const label = rows[index].label;
          const limit = Math.floor(margin / 6);
          return label.length > limit ? label.slice(0, limit - 1) + "…" : label;
        }));
      bind(svg.selectAll("rect").data(rows).join("rect").attr("x", margin)
        .attr("y", (_, index) => axisY(index)).attr("height", axisY.bandwidth())
        .attr("width", row => Math.max(2, axisX(row.value) - margin)).attr("rx", 3).attr("fill", row => row.color),
      row => pointLabel(row, format), row => row.filter);
      return;
    }

    const columns = width < 420 ? 2 : 3;
    const top = Math.ceil(series.length / columns) * 16 + 8;
    const legend = svg.selectAll(".legend").data(series).join("g")
      .attr("transform", (_, index) => "translate(" + (index % columns * width / columns + 7) + "," + (Math.floor(index / columns) * 16 + 12) + ")");
    legend.append("circle").attr("r", 4).attr("cy", -3).attr("fill", item => item.color);
    legend.append("text").attr("x", 8).attr("font-size", 10).text(item => item.label);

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
      point => ({ ...rows[point.data].filter, status: series[key].key }));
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
