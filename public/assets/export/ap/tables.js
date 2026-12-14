import { money, number, statusLabels } from "./chart-data.js";

export function button(label, action) {
  const element = document.createElement("button");
  element.type = "button";
  element.textContent = label;
  element.addEventListener("click", action);
  return element;
}

export function renderKpis(container, data, state, filter) {
  const summary = data?.summary;
  const pending = data?.statuses.find(row => row.STATUS === "PENDING_APPROVAL");
  const cards = [
    ["Bills processed", summary?.INVOICE_COUNT, "teal", "▤", "Bills in the selected period", { status: "", flag: "" }],
    ["Awaiting approval", pending?.INVOICE_COUNT, "blue", "◷",
      number(summary?.AGING_COUNT) + " submitted more than two days ago", { status: "PENDING_APPROVAL", flag: "" }],
    ["Ready to export", summary?.READY_COUNT, "teal", "⇧", "Approved with a resolved vendor", { status: "", flag: "ready" }],
    ["Needs attention", summary?.EXCEPTION_COUNT, "amber", "!", "Vendor setup, review, aging or export retry", { status: "", flag: "exceptions" }],
  ];
  container.replaceChildren(...cards.map(([label, value, tone, symbol, caption, change]) => {
    const card = button("", () => filter(change, label === "Bills processed" ? "Showing all workflow statuses" : ""));
    card.className = "ap-panel ap-kpi";
    card.dataset.tone = tone;
    card.disabled = !data;
    card.setAttribute("aria-pressed", String(state.status === change.status && state.flag === change.flag));
    const name = document.createElement("span");
    name.textContent = label;
    const figure = document.createElement("strong");
    figure.textContent = data ? number(value) : "—";
    const note = document.createElement("small");
    note.textContent = caption;
    const icon = document.createElement("span");
    icon.className = "ap-metric-icon";
    icon.setAttribute("aria-hidden", "true");
    icon.textContent = symbol;
    card.append(name, figure, note, icon);
    return card;
  }));
}

export function renderInsights(attention, cycle, data, filter) {
  const queues = [
    ["Vendor setup required", "Approved bills waiting for a vendor ID", "VENDOR_SETUP_COUNT", "vendor_setup"],
    ["Review or correction needed", "Check rejected bills and missing coding", "REVIEW_COUNT", "review"],
    ["Approval queue aging", "Submitted more than two days ago", "AGING_COUNT", "aging"],
    ["Export needs a retry", "Bills with a recorded export failure", "RETRY_COUNT", "retry"],
  ];
  attention.replaceChildren(...queues.map(([label, description, field, flag]) => {
    const row = button("", () => filter({ flag, status: "" }));
    row.className = "ap-queue";
    row.disabled = !data;
    const text = document.createElement("span");
    text.textContent = label;
    const note = document.createElement("small");
    note.textContent = description;
    text.append(note);
    const count = document.createElement("strong");
    count.textContent = data ? number(data.summary[field]) : "—";
    row.append(text, count);
    return row;
  }));
  const median = data?.cycle.MEDIAN_APPROVAL_DAYS;
  cycle.replaceChildren(...[
    ["Median approval time", median == null ? "—" : Number(median).toLocaleString(undefined, { maximumFractionDigits: 1 }) + " days"],
    ["Bills with a timed approval", data ? number(data.cycle.TIMED_APPROVALS) : "—"],
    ["Awaiting approval over two days", data ? number(data.summary.AGING_COUNT) : "—"],
  ].map(([name, value]) => {
    const item = document.createElement("div");
    const label = document.createElement("dt");
    const metric = document.createElement("dd");
    label.textContent = name;
    metric.textContent = value;
    item.append(label, metric);
    return item;
  }));
}

export function tableMessage(rows, message) {
  rows.replaceChildren();
  const cell = rows.insertRow().insertCell();
  cell.colSpan = 6;
  cell.textContent = message;
}

export function renderInvoices(rows, data, openDetails) {
  if (data.invoices.length === 0) {
    tableMessage(rows, "No bills match these filters.");
    return;
  }
  rows.replaceChildren();
  for (const invoice of data.invoices) {
    const row = rows.insertRow();
    row.insertCell().append(button(invoice.INVOICE_NUMBER, () => openDetails(invoice.INVOICE_ID)));
    for (const value of [invoice.VENDOR_NAME, invoice.INVOICE_DATE]) {
      row.insertCell().textContent = value ?? "—";
    }
    const amount = row.insertCell();
    amount.className = "ap-number";
    amount.textContent = money(invoice.TOTAL_AMOUNT, invoice.CURRENCY_CODE);
    const status = document.createElement("span");
    status.className = "ap-badge";
    status.dataset.status = invoice.STATUS;
    status.textContent = Number(invoice.READY_FOR_EXPORT) ? "Ready to export"
      : Number(invoice.VENDOR_SETUP_REQUIRED) ? "Vendor setup" : statusLabels[invoice.STATUS] ?? invoice.STATUS;
    row.insertCell().append(status);
    const details = button("View details", () => openDetails(invoice.INVOICE_ID));
    details.setAttribute("aria-label", "View details for " + invoice.INVOICE_NUMBER);
    row.insertCell().append(details);
  }
}
