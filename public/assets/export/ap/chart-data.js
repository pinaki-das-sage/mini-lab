export const statusLabels = {
  DRAFT: "Draft", EXTRACTED: "Extracted", PENDING_REVIEW: "Pending review",
  PENDING_APPROVAL: "Pending approval", PARTIALLY_APPROVED: "Partially approved", APPROVED: "Approved", REJECTED: "Rejected",
  EXPORTED: "Exported", EXPORT_FAILED: "Export failed", SUBMITTED: "Submitted for approval",
  READY: "Ready to export", VENDOR_SETUP: "Vendor setup",
};

const statusColors = {
  DRAFT: "#94a3b8", EXTRACTED: "#799ab1", PENDING_REVIEW: "#d4a04d",
  PENDING_APPROVAL: "#657ac3", APPROVED: "#69ad92", REJECTED: "#b46c75",
  EXPORTED: "#469780", EXPORT_FAILED: "#9a5d60",
  READY: "#69ad92", VENDOR_SETUP: "#b36f79",
};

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

function calendarPeriods(source, state) {
  if (!source.length) return { periods: [], limited: false };
  const align = value => {
    const date = new Date(value + "T00:00:00Z");
    if (state.group === "month") date.setUTCDate(1);
    if (state.group === "week") date.setUTCDate(date.getUTCDate() - (date.getUTCDay() + 6) % 7);
    return date;
  };
  const start = align(state.from || source[0]);
  const date = align(state.to || source.at(-1));
  const periods = [];
  while (date >= start && periods.length < 120) {
    periods.unshift(date.toISOString().slice(0, 10));
    if (state.group === "month") date.setUTCMonth(date.getUTCMonth() - 1);
    else date.setUTCDate(date.getUTCDate() - (state.group === "week" ? 7 : 1));
  }
  return { periods, limited: date >= start };
}

export function buildChartData(data, state) {
  const format = value => money(value, data.currency);
  const { periods, limited } = calendarPeriods([...new Set(data.trend.map(row => row.PERIOD_START))].sort(), state);
  const counts = new Map();
  for (const row of data.trend) {
    const key = row.PERIOD_START + (row.STATUS === "EXPORTED" ? "exported" : row.STATUS === "APPROVED" ? "approved" : "open");
    counts.set(key, (counts.get(key) ?? 0) + Number(row.INVOICE_COUNT));
  }
  const trend = {
    kind: "trend", limited,
    billCount: data.summary.INVOICE_COUNT,
    period: state.from && state.to ? state.from + " to " + state.to : state.from || state.to ? (state.from ? "From " + state.from : "Through " + state.to) : "All dates",
    rows: periods.map(start => ({ label: periodLabel(start, state.group), filter: {
      from: state.from && state.from > start ? state.from : start,
      to: state.to && state.to < periodEnd(start, state.group) ? state.to : periodEnd(start, state.group),
    } })),
    series: [["exported", "Exported", "#469780"], ["approved", "Approved, awaiting export", "#657ac3"], ["open", "In progress", "#b6dbd0"]].map(([key, label, color]) => ({
      key, label, color, filter: { stage: key },
      values: periods.map(start => counts.get(start + key) ?? 0),
    })),
    format: number,
  };
  const vendor = {
    kind: "vendor", format: state.vendorSort === "value" ? format : number,
    rows: data.vendors.map(row => ({
      label: row.VENDOR_NAME + " (#" + row.VENDOR_ID + ")", value: Number(state.vendorSort === "value" ? row.TOTAL_VALUE : row.INVOICE_COUNT),
      color: "#70af9c", filter: { vendor: String(row.VENDOR_ID) },
      description: state.vendorSort === "value" ? number(row.INVOICE_COUNT) + " bills"
        : data.currency === "all" ? "" : format(row.TOTAL_VALUE),
    })),
  };
  if (state.vendorSort === "name") vendor.rows.sort((a, b) => a.label.localeCompare(b.label));
  if (state.vendorSort === "value") vendor.rows.sort((a, b) => b.value - a.value || a.label.localeCompare(b.label));

  const needsCurrency = state.approvalMode === "value" && data.currency === "all";
  function workflowModel(source) {
    const groups = (needsCurrency ? [] : source).map(row => [row.WORKFLOW,
      Number(state.approvalMode === "count" ? row.INVOICE_COUNT : row.TOTAL_VALUE)]);
    const total = groups.reduce((sum, [, value]) => sum + value, 0);
    return {
      kind: "approval", measureLabel: state.approvalMode === "count" ? "Total bills" : "Total bill value", emptyMessage: needsCurrency ? "Choose a currency to show bill value." : "", format: state.approvalMode === "count" ? number : format,
      rows: groups.filter(([, value]) => value > 0).map(([key, value]) => ({
        label: statusLabels[key] ?? key, value, color: statusColors[key],
        filter: key === "READY" ? { flag: "ready", status: "" }
          : key === "VENDOR_SETUP" ? { flag: "vendor_setup", status: "" } : { status: key },
        selected: key === "READY" ? state.flag === "ready"
          : key === "VENDOR_SETUP" ? state.flag === "vendor_setup" : state.status === key && !state.flag,
        description: new Intl.NumberFormat(undefined, { style: "percent", maximumFractionDigits: 1 }).format(value / total),
      })),
    };
  }
  const currency = {
    kind: "currency", format: number,
    rows: data.currencyMix.map(row => ({
      label: row.CODE, value: Number(row.INVOICE_COUNT), color: "#9bc9bd",
      filter: { currency: row.CODE }, description: money(row.TOTAL_VALUE, row.CODE),
    })),
  };
  return {
    trend, vendor, currency,
    approval: workflowModel(data.workflow),
    workflowOverview: workflowModel(data.workflowOptions ?? data.workflow),
  };
}

export function pointLabel(point, format) {
  return point.label + " · " + format(point.value) + (point.description ? " · " + point.description : "");
}
