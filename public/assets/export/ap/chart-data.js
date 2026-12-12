export const statusLabels = {
  DRAFT: "Draft", EXTRACTED: "Extracted", PENDING_REVIEW: "Pending review",
  PENDING_APPROVAL: "Pending approval", APPROVED: "Approved", REJECTED: "Rejected",
  EXPORTED: "Exported", EXPORT_FAILED: "Export failed", OTHER: "Other workflow states",
};

const statusColors = {
  DRAFT: "#64748b", EXTRACTED: "#397aaf", PENDING_REVIEW: "#8065c0",
  PENDING_APPROVAL: "#b66c12", APPROVED: "#117e72", REJECTED: "#b44d58",
  EXPORTED: "#3478b9", EXPORT_FAILED: "#883955", OTHER: "#64748b",
};
const allocationColors = ["#116e61", "#1c8578", "#3d7ba5", "#6259a0", "#926219", "#5a7192"];

export const number = value => Number(value ?? 0).toLocaleString();
export const money = (value, currency) => new Intl.NumberFormat(undefined, { style: "currency", currency }).format(Number(value ?? 0));

function dateOffset(value, days) {
  const date = new Date(value + "T00:00:00Z");
  date.setUTCDate(date.getUTCDate() + days);
  return date.toISOString().slice(0, 10);
}

function periodEnd(start, group) {
  if (group === "month") {
    const date = new Date(start + "T00:00:00Z");
    date.setUTCMonth(date.getUTCMonth() + 1, 0);
    return date.toISOString().slice(0, 10);
  }
  return dateOffset(start, group === "week" ? 6 : 0);
}

function periodLabel(start, group) {
  return group === "month" ? start.slice(0, 7) : start;
}

export function buildChartData(data, state) {
  const format = value => money(value, data.currency);
  const periods = [...new Set(data.trend.map(row => row.PERIOD_START))];
  const activeStatuses = [...new Set(data.trend.map(row => row.STATUS))];
  const counts = new Map(data.trend.map(row => [row.PERIOD_START + row.STATUS, Number(row.INVOICE_COUNT)]));
  const trend = {
    kind: "trend",
    rows: periods.map(start => ({ label: periodLabel(start, state.group), filter: {
      from: state.from && state.from > start ? state.from : start,
      to: state.to && state.to < periodEnd(start, state.group) ? state.to : periodEnd(start, state.group),
    } })),
    series: activeStatuses.map(key => ({
      key, label: statusLabels[key], color: statusColors[key],
      values: periods.map(start => counts.get(start + key) ?? 0),
    })),
    format: number,
  };
  const vendor = {
    kind: "vendor", format,
    rows: data.vendors.map(row => ({
      label: row.VENDOR_NAME, value: Number(row.TOTAL_VALUE), color: "#117e72",
      filter: { vendor: String(row.VENDOR_ID) }, description: number(row.INVOICE_COUNT) + " invoices",
    })),
  };
  if (state.vendorSort === "name") vendor.rows.sort((a, b) => a.label.localeCompare(b.label));

  const groups = { PENDING_APPROVAL: 0, APPROVED: 0, REJECTED: 0, OTHER: 0 };
  for (const row of data.statuses) {
    const key = Object.hasOwn(groups, row.STATUS) ? row.STATUS : "OTHER";
    groups[key] += Number(state.approvalMode === "count" ? row.INVOICE_COUNT : row.TOTAL_VALUE);
  }
  const total = Object.values(groups).reduce((sum, value) => sum + value, 0);
  const approval = {
    kind: "approval", format: state.approvalMode === "count" ? number : format,
    rows: Object.entries(groups).filter(([, value]) => value > 0).map(([key, value]) => ({
      label: statusLabels[key], value, color: statusColors[key], filter: { approval: key },
      description: new Intl.NumberFormat(undefined, { style: "percent", maximumFractionDigits: 1 }).format(value / total),
    })),
  };
  const gl = {
    kind: "gl", format,
    rows: data.accounts.map((row, index) => ({
      label: row.GL_ACCOUNT_ID == null ? "Unassigned" : row.ACCOUNT_NUMBER + " " + row.ACCOUNT_NAME,
      value: Number(row.TOTAL_VALUE), color: allocationColors[index % allocationColors.length],
      filter: { gl: String(row.GL_ACCOUNT_ID ?? "unassigned") }, description: number(row.LINE_COUNT) + " lines",
    })),
  };
  return { trend, vendor, approval, gl };
}

export function pointLabel(point, format) {
  return point.label + " · " + format(point.value) + (point.description ? " · " + point.description : "");
}
