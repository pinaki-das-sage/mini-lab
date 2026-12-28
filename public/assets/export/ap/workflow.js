import { money, number, statusLabels } from "./chart-data.js";
import { validateReport } from "./data-feeder.js";
import { button } from "./tables.js";
import { createToast } from "./toast.js";

const workflow = document.querySelector("#ap-export-workflow");
const get = name => workflow.querySelector("[data-" + name + "]");
let page = 1;
async function request(path, signal) {
  const response = await fetch(workflow.dataset.api + path, { signal, headers: { Accept: "application/json" } });
  const data = response.headers.get("content-type")?.includes("application/json") ? await response.json() : null;
  if (response.status === 401) throw new Error("Your session has expired. Sign in again to review bills.");
  if (!response.ok) throw new Error(data?.error ?? "The export request failed.");
  if (!data) throw new Error("Unexpected response from the export API.");
  return data;
}
const list = get("queue-bills");
const previewTitle = workflow.querySelector("#ap-preview-title");
const previewContent = get("preview-content");
const json = get("preview-json");
const exportButton = get("preview-export");
const notify = createToast(get("export-toast"), get("export-toast-text"), get("export-announcement"), get("export-toast-close"));
let selection;
let queueRequest;
let previewRequest;

function text(tag, value) {
  return Object.assign(document.createElement(tag), { textContent: value ?? "—" });
}

function message(target, value, error = false) {
  const element = get(target + "-status");
  element.textContent = value;
  element.dataset.error = String(error);
}

function renderPreview({ invoice, items, ready, validationErrors, payload }) {
  previewTitle.textContent = "AP Bill request · " + invoice.INVOICE_NUMBER;
  const details = document.createElement("dl");
  for (const [label, value] of [
    ["Vendor", invoice.VENDOR_NAME], ["Vendor code", invoice.VENDOR_CODE],
    ["Intacct vendor ID", invoice.INTACCT_VENDOR_ID],
    ["Bill date", invoice.INVOICE_DATE], ["Due date", invoice.DUE_DATE],
    ["Currency", invoice.CURRENCY_CODE], ["Subtotal", money(invoice.SUBTOTAL_AMOUNT, invoice.CURRENCY_CODE)],
    ["Tax", money(invoice.TAX_AMOUNT, invoice.CURRENCY_CODE)], ["Total", money(invoice.TOTAL_AMOUNT, invoice.CURRENCY_CODE)],
    ["Approval status", statusLabels[invoice.STATUS]], ["Export readiness", ready ? "Ready to export" : "Needs attention"],
  ]) {
    const field = document.createElement("div");
    field.append(text("dt", label), text("dd", value));
    details.append(field);
  }
  const table = document.createElement("table");
  const head = table.createTHead().insertRow();
  for (const label of ["Line", "Description", "GL account", "Intacct GL ID", "Project", "Quantity", "Unit price", "Amount"]) {
    const cell = text("th", label);
    cell.scope = "col";
    head.append(cell);
  }
  const body = table.createTBody();
  for (const item of items) {
    const row = body.insertRow();
    const account = item.ACCOUNT_NUMBER ? [item.ACCOUNT_NUMBER, item.ACCOUNT_NAME].join(" ") : "Unassigned";
    for (const value of [item.LINE_NUMBER, item.DESCRIPTION, account, item.INTACCT_GL_ACCOUNT_ID, item.PROJECT_CODE,
      item.QUANTITY, money(item.UNIT_PRICE, invoice.CURRENCY_CODE), money(item.LINE_AMOUNT, invoice.CURRENCY_CODE)]) {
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
  validations.append(...validationErrors.map(error => text("li", error)));
  get("preview-details").replaceChildren(details, ...(validationErrors.length ? [validations] : []), text("h3", "Line items and GL allocations"),
    items.length ? scroll : text("p", "No line items recorded."));
  json.value = ready ? JSON.stringify(payload, null, 2) : "";
  json.hidden = json.labels[0].hidden = exportButton.hidden = !ready;
  exportButton.disabled = false;
  previewContent.hidden = false;
  message("preview", ready ? "" : "Resolve the validation issues before exporting.", !ready);
}

async function selectInvoice(id) {
  previewRequest?.abort();
  previewRequest = new AbortController();
  const { signal } = previewRequest;
  selection = id;
  get("export-toast-close").click();
  list.querySelectorAll("button").forEach(control => control.setAttribute("aria-pressed", String(control.dataset.invoiceId === id)));
  json.value = "";
  previewContent.hidden = true;
  previewTitle.textContent = "JSON payload preview";
  previewTitle.focus();
  message("preview", "Loading AP Bill details…");
  try {
    const preview = await request("/invoices/" + encodeURIComponent(id) + "/intacct-preview", signal);
    if (String(preview.invoiceId) !== id || !preview.invoice || !Array.isArray(preview.items)
        || !Array.isArray(preview.validationErrors) || (preview.ready && !preview.payload)) {
      throw new Error("Invalid Intacct preview response.");
    }
    if (!signal.aborted) renderPreview(preview);
  } catch (error) {
    if (!signal.aborted) message("preview", error.message, true);
  }
}

async function loadQueue() {
  queueRequest?.abort();
  queueRequest = new AbortController();
  const { signal } = queueRequest;
  get("queue").setAttribute("aria-busy", "true");
  get("queue-previous").disabled = get("queue-next").disabled = true;
  get("queue-empty").hidden = true;
  message("queue", "Loading bills…");
  try {
    const data = validateReport(await request("/ready-bills?page=" + page, signal), "invoices");
    if (signal.aborted) return;
    const { invoices, total, pages } = data;
    page = data.page;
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
  if (selection) selectInvoice(selection);
  loadQueue();
});
get("queue-previous").addEventListener("click", () => { page--; loadQueue(); });
get("queue-next").addEventListener("click", () => { page++; loadQueue(); });
loadQueue();
