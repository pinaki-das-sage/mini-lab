// Source-neutral operations. Custom loaders use the same contract as REST.
const factories = new Map();
export function registerDataLoader(name, factory) {
  if (typeof name !== "string" || !name || typeof factory !== "function") throw new Error("A loader requires a name and factory.");
  if (factories.has(name)) throw new Error("Data loader already registered: " + name);
  factories.set(name, factory);
}
const numeric = value => (typeof value === "number" || typeof value === "string" && value.trim() !== "") && Number.isFinite(Number(value));
const count = value => numeric(value) && Number.isInteger(Number(value)) && Number(value) >= 0;
const amount = value => value === null || numeric(value);
const code = value => typeof value === "string" && /^[A-Z]{3}$/.test(value);
function workflowRows(rows) {
  return Array.isArray(rows) && rows.every(row => row && typeof row.WORKFLOW === "string"
    && count(row.INVOICE_COUNT) && amount(row.TOTAL_VALUE));
}
function invoiceRows(rows) {
  return Array.isArray(rows) && rows.every(row => row && row.INVOICE_ID != null && typeof row.INVOICE_NUMBER === "string"
    && typeof row.VENDOR_NAME === "string" && typeof row.STATUS === "string" && code(row.CURRENCY_CODE) && numeric(row.TOTAL_AMOUNT)
    && count(row.READY_FOR_EXPORT) && count(row.VENDOR_SETUP_REQUIRED));
}
export function validateReport(data, section = "report") {
  if (!data || !invoiceRows(data.invoices) || !Number.isInteger(data.page) || data.page < 1 ||
      !Number.isInteger(data.pages) || data.pages < data.page) throw new Error("Invalid invoice-page response.");
  if (section === "invoices") {
    if (!count(data.total)) throw new Error("Invalid invoice count.");
    return data;
  }
  const counts = ["INVOICE_COUNT", "VENDOR_COUNT", "READY_COUNT", "EXCEPTION_COUNT", "GL_COUNT", "LINE_COUNT",
    "VENDOR_SETUP_COUNT", "REVIEW_COUNT", "AGING_COUNT", "RETRY_COUNT"];
  if (!data.summary || !counts.every(key => count(data.summary[key])) ||
      !["TOTAL_VALUE", "LINE_VALUE"].every(key => amount(data.summary[key])) ||
      !data.cycle || !count(data.cycle.TIMED_APPROVALS) || !amount(data.cycle.MEDIAN_APPROVAL_DAYS) || !data.options ||
      !(data.currency === "all" || code(data.currency)) ||
      !["statuses", "workflow", "currencyMix", "trend", "vendors", "accounts"].every(key => Array.isArray(data[key])) ||
      !["currencies", "vendors", "accounts"].every(key => Array.isArray(data.options[key])) ||
      !data.currencyMix.every(row => code(row.CODE) && count(row.INVOICE_COUNT) && numeric(row.TOTAL_VALUE)) ||
      !data.trend.every(row => typeof row.PERIOD_START === "string" && /^\d{4}-\d{2}-\d{2}$/.test(row.PERIOD_START) && count(row.INVOICE_COUNT)) ||
      !data.vendors.every(row => typeof row.VENDOR_NAME === "string" && row.VENDOR_ID != null && count(row.INVOICE_COUNT) && amount(row.TOTAL_VALUE)) ||
      !workflowRows(data.workflow) || (data.workflowOptions !== undefined && !workflowRows(data.workflowOptions))) {
    throw new Error("Invalid dashboard response from the data loader.");
  }
  return data;
}
registerDataLoader("rest", settings => {
  if (typeof settings.url !== "string" || !settings.url.trim()) throw new Error("The REST reporting URL is missing.");
  const base = new URL(settings.url, document.baseURI);
  if (base.origin !== location.origin || base.username || base.password) throw new Error("The reporting URL must use the same origin.");
  async function request(path, signal, csv = false) {
    const response = await fetch(base.href.replace(/\/$/, "") + path, {
      credentials: "same-origin", signal, headers: { Accept: csv ? "text/csv" : "application/json" },
    });
    const type = response.headers.get("content-type") ?? "";
    if (!response.ok) {
      if (response.status === 401) throw new Error("Your session has expired. Sign in again to load bills.");
      const error = type.includes("application/json") ? await response.json() : {};
      throw new Error(error.error ?? "Report request failed (HTTP " + response.status + ").");
    }
    if (!type.includes(csv ? "text/csv" : "application/json")) throw new Error("Unexpected response from the reporting API.");
    return csv ? response.blob() : response.json();
  }
  return {
    loadReport: (params, signal) => request("/dashboard?" + params, signal),
    loadInvoices: (params, signal) => request("/dashboard?" + params + "&section=invoices", signal),
    loadInvoice: (id, signal) => request("/invoices/" + encodeURIComponent(id), signal),
    loadPreview: (id, signal) => request("/invoices/" + encodeURIComponent(id) + "/intacct-preview", signal),
    downloadCsv: (params, signal) => request("/dashboard/csv?" + params, signal, true),
  };
});
export async function createDataFeeder(config) {
  if (!config || typeof config.loader !== "string") throw new Error("Data feeder configuration is missing.");
  let factory = factories.get(config.loader);
  if (config.module) {
    const url = new URL(config.module, document.baseURI);
    if (url.origin !== location.origin) throw new Error("Loader modules must use the same origin.");
    factory = (await import(url.href)).createLoader;
  }
  if (typeof factory !== "function") throw new Error("Unknown data loader: " + config.loader);
  const loader = await factory(config.settings ?? {});
  const methods = ["loadReport", "loadInvoices", "loadInvoice", "downloadCsv"];
  if (!loader || methods.some(key => typeof loader[key] !== "function")) throw new Error("Data loaders must implement reports, invoice pages, details and CSV.");
  return {
    async loadReport(params, signal) { return validateReport(await loader.loadReport(params, signal)); },
    async loadInvoices(params, signal) { return validateReport(await loader.loadInvoices(params, signal), "invoices"); },
    async loadInvoice(id, signal) {
      const data = await loader.loadInvoice(id, signal);
      if (!data?.invoice || !invoiceRows([data.invoice]) || !numeric(data.invoice.SUBTOTAL_AMOUNT) || !numeric(data.invoice.TAX_AMOUNT) ||
          !count(data.invoice.HAS_EXCEPTION) || !Array.isArray(data.items) || !data.items.every(row => numeric(row.LINE_AMOUNT) && numeric(row.UNIT_PRICE)) || !Array.isArray(data.history)) throw new Error("Invalid bill-detail response.");
      return data;
    },
    async loadPreview(id, signal) {
      if (typeof loader.loadPreview !== "function") throw new Error("The configured data source does not support Intacct previews.");
      const data = await loader.loadPreview(id, signal);
      if (!data?.invoice || String(data.invoiceId) !== String(id) || data.invoice.STATUS !== "APPROVED"
          || typeof data.ready !== "boolean" || !Array.isArray(data.items) || !Array.isArray(data.validationErrors)
          || (data.ready ? !Array.isArray(data.payload?.lines) || !data.payload.lines.length : data.payload !== null)
          || (data.manualPayload != null && (data.ready || !Array.isArray(data.manualPayload.lines) || !data.manualPayload.lines.length))
          || (data.mappingWarnings != null && !Array.isArray(data.mappingWarnings))) {
        throw new Error("Invalid Intacct preview response.");
      }
      return data;
    },
    async downloadCsv(params, signal) {
      const blob = await loader.downloadCsv(params, signal);
      if (!(blob instanceof Blob)) throw new Error("The data loader returned an invalid CSV response.");
      return blob;
    },
  };
}
