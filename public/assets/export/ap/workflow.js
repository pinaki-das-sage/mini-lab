import { money, number, statusLabels } from "./chart-data.js";
import { createDataFeeder } from "./data-feeder.js";
import { initialState, queryParams, sharedReportFilters } from "./filters.js";
import { readReportState } from "./report-state.js";
import { button } from "./tables.js";
import { createToast } from "./toast.js";
import { createVendorQueue } from "./vendor-queue.js";

const workflow = document.querySelector("#ap-export-workflow");
const get = name => workflow.querySelector("[data-" + name + "]");
const feeder = createDataFeeder(JSON.parse(workflow.dataset.feeder));
const dashboardScope = sharedReportFilters(readReportState(location.search));
const state = { ...initialState, ...Object.fromEntries(dashboardScope) };
get("queue-clear").hidden = dashboardScope.size === 0;
const dashboardLink = document.querySelector("[data-dashboard-link]");
const dashboardUrl = new URL(dashboardLink.href);
dashboardUrl.search = dashboardScope.toString();
dashboardLink.href = dashboardUrl.href;
const list = get("queue-bills");
const previewTitle = workflow.querySelector("#ap-preview-title");
const previewContent = get("preview-content");
const json = get("preview-json");
const exportButton = get("preview-export");
const notify = createToast(get("export-toast"), get("export-toast-text"), get("export-announcement"), get("export-toast-close"));
let selection;
let queueRequest;
let previewRequest;
let verifiedBills;

function text(tag, value) {
  return Object.assign(document.createElement(tag), { textContent: value ?? "—" });
}

function message(target, value, error = false) {
  const element = get(target + "-status");
  element.textContent = value;
  element.dataset.error = String(error);
}

function renderPreview({ invoice, items, ready, validationErrors, payload, manualPayload, mappingWarnings = [] }) {
  previewTitle.textContent = "AP Bill request · " + invoice.INVOICE_NUMBER;
  const amount = value => /^[A-Z]{3}$/.test(invoice.CURRENCY_CODE) ? money(value, invoice.CURRENCY_CODE) : value;
  const details = document.createElement("dl");
  for (const [label, value] of [
    ["Vendor", invoice.VENDOR_NAME], ["Vendor code", invoice.VENDOR_CODE],
    ["Intacct vendor ID", invoice.RESOLVED_INTACCT_VENDOR_ID],
    ["Reference", invoice.EXTERNAL_REFERENCE],
    ["Bill date", invoice.INVOICE_DATE], ["Due date", invoice.DUE_DATE],
    ["Currency", invoice.CURRENCY_CODE], ["Subtotal", amount(invoice.SUBTOTAL_AMOUNT)],
    ["Tax", amount(invoice.TAX_AMOUNT)], ["Total", amount(invoice.TOTAL_AMOUNT)],
    ["Approval status", statusLabels[invoice.STATUS]], ["Export readiness", ready ? "Ready to export" : "Needs attention"],
  ]) {
    const field = document.createElement("div");
    field.append(text("dt", label), text("dd", value));
    details.append(field);
  }
  const table = document.createElement("table");
  const head = table.createTHead().insertRow();
  for (const label of ["Line", "Description", "GL account", "Intacct GL ID", "Project", "Tax code", "Quantity", "Unit price", "Amount"]) {
    const cell = text("th", label);
    cell.scope = "col";
    head.append(cell);
  }
  const body = table.createTBody();
  for (const item of items) {
    const row = body.insertRow();
    const account = item.ACCOUNT_NUMBER ? [item.ACCOUNT_NUMBER, item.ACCOUNT_NAME].join(" ") : "Unassigned";
    for (const value of [item.LINE_NUMBER, item.DESCRIPTION, account, item.RESOLVED_INTACCT_GL_ID, item.PROJECT_CODE, item.TAX_CODE,
      item.QUANTITY, amount(item.UNIT_PRICE), amount(item.LINE_AMOUNT)]) {
      row.insertCell().textContent = value ?? "—";
    }
  }
  const scroll = document.createElement("div");
  scroll.className = "ap-table-scroll";
  scroll.tabIndex = 0;
  scroll.setAttribute("role", "region");
  scroll.setAttribute("aria-label", "Line items and GL allocations");
  scroll.append(table);
  const validations = document.createElement("ul");
  const issues = [...validationErrors, ...mappingWarnings];
  validations.append(...issues.map(issue => text("li", issue)));
  get("preview-details").replaceChildren(details, ...(issues.length ? [text("h3", "Review before testing"), validations] : []), text("h3", "Line items and GL allocations"),
    items.length ? scroll : text("p", "No line items recorded."));
  const copyPayload = payload ?? manualPayload;
  json.value = copyPayload ? JSON.stringify(copyPayload, null, 2) : "";
  json.hidden = json.labels[0].hidden = exportButton.hidden = !copyPayload;
  exportButton.textContent = ready ? "Export" : "Copy test JSON";
  exportButton.disabled = false;
  previewContent.hidden = false;
  message("preview", ready ? "" : copyPayload ? "Manual test payload. Review the unresolved fields before using it."
    : "Resolve the validation issues before exporting.", !ready);
}

async function selectInvoice(id) {
  previewRequest?.abort();
  previewRequest = new AbortController();
  const { signal } = previewRequest;
  selection = id;
  get("preview-close").hidden = false;
  get("export-toast-close").click();
  list.querySelectorAll("button").forEach(control => control.setAttribute("aria-pressed", String(control.dataset.invoiceId === id)));
  json.value = "";
  previewContent.hidden = true;
  previewTitle.textContent = "JSON payload preview";
  previewTitle.focus();
  message("preview", "Loading AP Bill details…");
  try {
    const preview = await (await feeder).loadPreview(id, signal);
    if (!signal.aborted) renderPreview(preview);
  } catch (error) {
    if (!signal.aborted) message("preview", error.message, true);
  }
}

async function verifiedCandidates(flag, signal) {
  const source = await feeder;
  const params = queryParams(state);
  params.set('flag', flag);
  params.delete('ready_only');
  params.set('page', '1');
  const first = await source.loadInvoices(params, signal);
  const invoices = [...first.invoices];
  for (let page = 2; page <= first.pages; page++) {
    params.set('page', String(page));
    invoices.push(...(await source.loadInvoices(params, signal)).invoices);
  }
  const result = [];
  for (let offset = 0; offset < invoices.length; offset += 4) {
    const batch = invoices.slice(offset, offset + 4);
    const previews = await Promise.all(batch.map(invoice => source.loadPreview(String(invoice.INVOICE_ID), signal)));
    batch.forEach((invoice, index) => {
      const preview = previews[index];
      if (flag === 'intacct_ready' ? preview.ready : !preview.vendorMappingResolved && preview.validationErrors.length === 1) result.push(invoice);
    });
  }
  return result;
}

const vendorQueue = createVendorQueue(workflow, signal => verifiedCandidates('vendor_pending', signal), notify,
  async () => { verifiedBills = undefined; await loadQueue(); if (selection) await selectInvoice(selection); });

async function loadQueue() {
  queueRequest?.abort();
  queueRequest = new AbortController();
  const { signal } = queueRequest;
  get("queue").setAttribute("aria-busy", "true");
  get("queue-previous").disabled = get("queue-next").disabled = true;
  get("queue-empty").hidden = true;
  if (!verifiedBills) { list.replaceChildren(); get("queue-pagination").hidden = true; }
  message("queue", "Loading bills…");
  try {
    const bills = verifiedBills ?? await verifiedCandidates('intacct_ready', signal);
    if (signal.aborted) return;
    verifiedBills = bills;
    const total = verifiedBills.length;
    const pages = Math.max(1, Math.ceil(total / 15));
    const page = Math.min(state.page, pages);
    const invoices = verifiedBills.slice((page - 1) * 15, page * 15);
    if (signal.aborted) return;
    state.page = page;
    list.replaceChildren(...invoices.map(invoice => {
      const id = String(invoice.INVOICE_ID);
      const row = document.createElement("li");
      row.className = "ap-panel ap-row";
      const heading = text("h3", invoice.VENDOR_NAME + " · " + invoice.INVOICE_NUMBER);
      const ready = text("p", "Ready to export");
      ready.className = "ap-export-ready";
      const summary = document.createElement("div");
      summary.append(heading, text("p", invoice.CURRENCY_CODE + " " + money(invoice.TOTAL_AMOUNT, invoice.CURRENCY_CODE)), ready);
      const action = button("Preview details", () => selectInvoice(id));
      action.dataset.invoiceId = id;
      action.setAttribute("aria-label", "Preview details for " + invoice.INVOICE_NUMBER);
      action.setAttribute("aria-pressed", String(id === selection));
      row.append(summary, action);
      return row;
    }));
    message("queue", Number(total) ? number(total) + (Number(total) === 1 ? " ready bill" : " ready bills") : "No bills are ready to export.");
    get("queue-empty").hidden = Number(total) > 0;
    get("queue-pagination").hidden = pages <= 1;
    get("queue-page").textContent = "Page " + number(page) + " of " + number(pages);
    get("queue-previous").disabled = page <= 1;
    get("queue-next").disabled = page >= pages;
  } catch (error) {
    if (!signal.aborted) message("queue", error.message, true);
  } finally {
    if (!signal.aborted) get("queue").setAttribute("aria-busy", "false");
  }
}

exportButton.addEventListener("click", async () => {
  const { signal } = previewRequest;
  const value = json.value;
  if (!value) return;
  exportButton.disabled = true;
  try {
    await navigator.clipboard.writeText(value);
    if (!signal.aborted) {
      message("preview", "");
      notify("Export JSON copied to clipboard.");
    }
  } catch {
    if (!signal.aborted) {
      json.focus();
      json.select();
      message("preview", "Clipboard access is blocked. The JSON is selected for manual copying.", true);
    }
  } finally {
    if (!signal.aborted) exportButton.disabled = false;
  }
});

get("queue-refresh").addEventListener("click", () => {
  verifiedBills = undefined;
  if (selection) selectInvoice(selection);
  loadQueue();
  vendorQueue.load();
});
get("preview-close").addEventListener("click", () => {
  previewRequest?.abort();
  selection = undefined;
  json.value = "";
  previewContent.hidden = true;
  get("preview-close").hidden = true;
  previewTitle.textContent = "JSON payload preview";
  message("preview", "Select an AP Bill request to preview its details.");
  list.querySelectorAll("button").forEach(control => control.setAttribute("aria-pressed", "false"));
});
const tabs = [...workflow.querySelectorAll('[role="tab"]')];
function selectTab(tab) {
  for (const item of tabs) {
    const active = item === tab;
    item.setAttribute('aria-selected', String(active));
    item.tabIndex = active ? 0 : -1;
    workflow.querySelector('[data-panel="' + item.dataset.tab + '"]').hidden = !active;
  }
}
tabs.forEach((tab, index) => {
  tab.addEventListener('click', () => selectTab(tab));
  tab.addEventListener('keydown', event => {
    if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return;
    event.preventDefault();
    const next = tabs[(index + (event.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
    selectTab(next); next.focus();
  });
});
get("queue-previous").addEventListener("click", () => { state.page--; loadQueue(); });
get("queue-next").addEventListener("click", () => { state.page++; loadQueue(); });
loadQueue();
vendorQueue.load();
const requestedInvoice = new URLSearchParams(location.search).get("invoice");
if (requestedInvoice && /^[1-9][0-9]{0,11}$/.test(requestedInvoice)) selectInvoice(requestedInvoice);
