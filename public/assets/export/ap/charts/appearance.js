// Keep workflow colors stable when a filter removes a category.
const workflowKeys = ["DRAFT", "EXTRACTED", "PENDING_REVIEW", "PENDING_APPROVAL", "PARTIALLY_APPROVED",
  "APPROVED", "READY", "VENDOR_SETUP", "REJECTED", "EXPORTED", "EXPORT_FAILED"];
const profiles = {
  chartjs: {
    accent: "#5145cd", ink: "#29234c", grid: "#dedaf1",
    trend: ["#087b69", "#5145cd", "#a1358c"],
    workflow: ["#575d7c", "#176d93", "#a65309", "#5145cd", "#7651a7", "#067c68", "#007142", "#9b410c", "#a32662", "#146278", "#aa2736"],
  },
  echarts: {
    accent: "#134bad", ink: "#10244a", grid: "#d4e0f5",
    trend: ["#017b70", "#134bad", "#a35000"],
    workflow: ["#475b79", "#006da1", "#a35000", "#134bad", "#713bb0", "#087250", "#0a6d30", "#8a4a0f", "#a31e50", "#017675", "#ae2631"],
  },
  d3: {
    accent: "#126542", ink: "#183a2c", grid: "#d6e6dc",
    trend: ["#126542", "#2562a6", "#a54b15"],
    workflow: ["#536455", "#25727e", "#a54b15", "#2562a6", "#654ab1", "#258456", "#126542", "#86511f", "#9f345d", "#197779", "#ab302d"],
  },
  apexcharts: {
    accent: "#5548d6", ink: "#17233c", grid: "#dce4ef",
    trend: ["#007e73", "#5548d6", "#a55b00"],
    workflow: ["#5548d6", "#176d93", "#875700", "#a55b00", "#7747ac", "#007e73", "#007e73", "#965211", "#b53d61", "#12697f", "#ab302d"],
  },
};

export function chartAppearance(engine, model) {
  const profile = profiles[engine];
  return {
    ...model,
    appearance: profile,
    rows: model.rows.map(row => {
      const key = row.filter.status || { ready: "READY", vendor_setup: "VENDOR_SETUP" }[row.filter.flag];
      const color = model.kind === "approval" ? profile.workflow[workflowKeys.indexOf(key)] || profile.ink : profile.accent;
      return { ...row, color };
    }),
    series: model.series?.map((item, index) => ({ ...item, color: profile.trend[index] })),
  };
}
