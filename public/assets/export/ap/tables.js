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
  const draft = data?.statuses.find(row => row.STATUS === "DRAFT");
  const cards = [
    ["Bills in selection", summary?.INVOICE_COUNT, "teal", "▤", "Bills in the selected period", { status: "", flag: "", stage: "" }],
    ["Awaiting approval", pending?.INVOICE_COUNT, "blue", "◷",
      number(summary?.AGING_COUNT) + " submitted more than two days ago", { status: "PENDING_APPROVAL", flag: "" }],
    ["Ready to export", summary?.READY_COUNT, "teal", "⇧", "Approved bills with a valid Intacct payload", { status: "", flag: "ready" }],
    ["Needs attention", summary?.EXCEPTION_COUNT, "amber", "!", "Vendor setup, review, aging or export retry", { status: "", flag: "exceptions" }],
    ["Draft", draft?.INVOICE_COUNT, "blue", "✎", "Bills saved as drafts", { status: "DRAFT", flag: "" }],
  ];
  container.replaceChildren(...cards.map(([label, value, tone, symbol, caption, change]) => {
    const card = button("", () => filter(change, label === "Bills in selection" ? "Showing all workflow statuses" : ""));
    card.className = "ap-panel ap-kpi";
    card.dataset.tone = tone;
    card.dataset.metric = change.flag || (change.status ? "pending" : "documents");
    card.disabled = !data;
    card.setAttribute("aria-pressed", String(state.status === change.status && state.flag === change.flag && !state.stage));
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
  const valueCard = document.createElement("article");
  valueCard.id = "ap-bill-value";
  valueCard.className = "ap-panel ap-kpi ap-bill-value";
  valueCard.setAttribute("aria-label", "Bill value");
  const label = document.createElement("span");
  label.textContent = "Bill value";
  const totals = document.createElement("div");
  totals.className = "ap-value-totals";
  const values = !data ? [] : data.currency === "all" ? data.currencyMix
    : [{ CODE: data.currency, TOTAL_VALUE: data.summary.TOTAL_VALUE }];
  valueCard.dataset.multiple = String(values.length > 1);
  if (values.length > 3) {
    totals.tabIndex = 0;
    totals.setAttribute("role", "region");
    totals.setAttribute("aria-label", "Bill value by currency");
  }
  if (values.length) {
    values.forEach(row => {
      const figure = document.createElement("strong");
      figure.textContent = row.CODE + " " + money(row.TOTAL_VALUE, row.CODE);
      totals.append(figure);
    });
  } else {
    const figure = document.createElement("strong");
    figure.textContent = "\u2014";
    totals.append(figure);
  }
  const note = document.createElement("small");
  note.textContent = !data ? "For the current filters" : !values.length ? "No matching bills"
    : data.currency === "all" ? "Separate totals by currency" : "Total for matching bills";
  valueCard.append(label, totals, note);
  container.append(valueCard);
  const rejected = button("", () => filter({ status: "REJECTED" }));
  rejected.className = "ap-panel ap-prototype-only ap-report-metric";
  rejected.dataset.metric = "rejected";
  rejected.disabled = !data;
  rejected.setAttribute("aria-pressed", String(state.status === "REJECTED" && !state.flag && !state.stage));
  const rejectedLabel = document.createElement("span");
  rejectedLabel.textContent = "Rejected";
  const rejectedValue = document.createElement("strong");
  rejectedValue.textContent = data ? number(data.statuses.find(row => row.STATUS === "REJECTED")?.INVOICE_COUNT) : "\u2014";
  const noteRejected = document.createElement("small");
  noteRejected.textContent = "View rejected bills";
  rejected.append(rejectedLabel, rejectedValue, noteRejected);
  container.append(rejected);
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
  const days = median == null ? null : Number(Number(median).toFixed(1));
  cycle.replaceChildren(...[
    ["Median approval time", median == null ? "—" : number(days) + (days === 1 ? " day" : " days")],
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
