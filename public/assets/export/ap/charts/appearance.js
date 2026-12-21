// Keep workflow colors stable when a filter removes a category.
const workflowKeys = ["DRAFT", "EXTRACTED", "PENDING_REVIEW", "PENDING_APPROVAL", "PARTIALLY_APPROVED",
  "APPROVED", "READY", "VENDOR_SETUP", "REJECTED", "EXPORTED", "EXPORT_FAILED"];
const profile = {
  accent: "#5145cd", ink: "#29234c", grid: "#dedaf1",
  trend: ["#087b69", "#5145cd", "#a1358c"],
  workflow: ["#575d7c", "#176d93", "#a65309", "#5145cd", "#7651a7", "#067c68", "#007142", "#9b410c", "#a32662", "#146278", "#aa2736"],
};

export function chartAppearance(model) {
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
