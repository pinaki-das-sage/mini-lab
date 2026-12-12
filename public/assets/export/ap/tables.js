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
  const counts = Object.fromEntries((data?.statuses ?? []).map(row => [row.STATUS, Number(row.INVOICE_COUNT)]));
  const cards = [
    ["Total invoices", summary?.INVOICE_COUNT, "teal"],
    ["Invoice value", summary && money(summary.TOTAL_VALUE, data.currency), "teal"],
    ["Pending approvals", counts.PENDING_APPROVAL ?? 0, "amber", { approval: "PENDING_APPROVAL", status: "" }],
    ["Approved invoices", counts.APPROVED ?? 0, "teal", { approval: "APPROVED", status: "" }],
    ["Rejected invoices", counts.REJECTED ?? 0, "red", { approval: "REJECTED", status: "" }],
    ["Ready for export", summary?.READY_COUNT, "teal", { flag: "ready", status: "", approval: "" }],
    ["Exported invoices", counts.EXPORTED ?? 0, "teal", { status: "EXPORTED", approval: "" }],
    ["Vendors", summary?.VENDOR_COUNT, "neutral"],
    ["GL accounts", summary?.GL_COUNT, "neutral"],
    ["Exceptions", summary?.EXCEPTION_COUNT, "red", { flag: "exceptions" }],
  ];
  container.replaceChildren(...cards.map(([label, value, tone, change]) => {
    const card = change ? button("", () => filter(change)) : document.createElement("div");
    card.className = "ap-panel ap-kpi";
    card.dataset.tone = tone;
    if (change) {
      card.disabled = !data;
      const key = Object.keys(change)[0];
      card.setAttribute("aria-pressed", String(state[key] === change[key]));
    }
    const name = document.createElement("span");
    name.textContent = label;
    const figure = document.createElement("strong");
    figure.textContent = !data ? "—" : label === "Invoice value" ? value : number(value);
    card.append(name, figure);
    return card;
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
    tableMessage(rows, "No invoices match these filters.");
    return;
  }
  rows.replaceChildren();
  for (const invoice of data.invoices) {
    const row = rows.insertRow();
    row.insertCell().append(button(invoice.INVOICE_NUMBER, () => openDetails(invoice.INVOICE_ID)));
    for (const value of [invoice.VENDOR_NAME, invoice.INVOICE_DATE, invoice.DUE_DATE]) {
      row.insertCell().textContent = value ?? "—";
    }
    const status = document.createElement("span");
    status.className = "ap-badge";
    status.dataset.status = invoice.STATUS;
    status.textContent = statusLabels[invoice.STATUS] ?? invoice.STATUS;
    row.insertCell().append(status);
    const amount = row.insertCell();
    amount.className = "ap-number";
    amount.textContent = money(invoice.TOTAL_AMOUNT, data.currency);
  }
}
