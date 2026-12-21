import { statusLabels } from "./chart-data.js";

export const filterKeys = ["from", "to", "currency", "vendor", "gl", "type", "status", "flag", "stage"];
export const initialState = {
  from: "", to: "", currency: "all", vendor: "", gl: "", type: "", status: "", flag: "", stage: "",
  group: "month", sort: "date", direction: "desc", page: 1,
  vendorSort: "count", approvalMode: "count",
};
const labels = { from: "From", to: "Through", currency: "Currency", vendor: "Vendor",
  gl: "GL account", status: "Bill status", type: "Type", flag: "Queue", stage: "Progress" };
const flags = { ready: "Ready to export", intacct_ready: "Ready to export", exceptions: "Needs attention", vendor_setup: "Vendor setup required",
  review: "Review or correction needed", aging: "Approval queue aging", retry: "Export needs a retry" };

export function applyReportChanges(state, changes) {
  const next = { ...changes };
  // Workflow selections from KPIs and charts replace each other.
  if (next.flag || Object.hasOwn(next, "status")) next.stage = "";
  if (next.flag) next.status = "";
  else if (Object.hasOwn(next, "status")) next.flag = "";
  const changed = Object.keys(next).filter(key => state[key] !== next[key]);
  if (changed.length) Object.assign(state, next, { page: 1 });
  return changed;
}

export function queryParams(state) {
  const params = new URLSearchParams();
  for (const key of [...filterKeys, "group", "sort", "direction", "page"]) {
    if (state[key] !== "") params.set(key, state[key]);
  }
  params.set("vendor_order", state.vendorSort);
  return params;
}

export function sharedReportFilters(state) {
  const query = new URLSearchParams();
  for (const key of filterKeys) {
    if (state[key] !== initialState[key]) query.set(key, state[key]);
  }
  return query;
}

function localDate(date) {
  return [date.getFullYear(), String(date.getMonth() + 1).padStart(2, "0"), String(date.getDate()).padStart(2, "0")].join("-");
}

export function quickRange(value, today = new Date()) {
  const start = new Date(today.getFullYear(), today.getMonth(), today.getDate());
  if (value === "quarter") start.setMonth(Math.floor(today.getMonth() / 3) * 3, 1);
  else start.setDate(start.getDate() - Number(value) + 1);
  return { from: localDate(start), to: localDate(today) };
}

export function updateOptions(form, options, state) {
  const items = {
    currency: [new Option("All currencies", "all"), ...options.currencies.map(value => new Option(value, value))],
    vendor: [new Option("All vendors", ""), ...options.vendors.map(row => new Option(row.VENDOR_NAME + " (" + row.VENDOR_CODE + ")", row.VENDOR_ID))],
    gl: [new Option("All accounts", ""), new Option("Unassigned", "unassigned"),
      ...options.accounts.map(row => new Option(row.ACCOUNT_NUMBER + " " + row.ACCOUNT_NAME, row.GL_ACCOUNT_ID))],
  };
  for (const [key, values] of Object.entries(items)) {
    if (state[key] && !values.some(option => option.value === state[key])) values.push(new Option(state[key], state[key]));
    form.elements[key].replaceChildren(...values);
  }
}

export function syncFilters(form, chips, state, change) {
  chips.replaceChildren();
  for (const key of filterKeys) {
    const field = form.elements[key];
    if (field && field.value !== state[key]) field.value = state[key];
    if (state[key] === initialState[key]) continue;
    const name = filterName(form, state, key);
    const chip = document.createElement("button");
    chip.type = "button";
    chip.textContent = labels[key] + " · " + name + " ×";
    chip.setAttribute("aria-label", "Remove " + labels[key] + " filter " + name);
    chip.addEventListener("click", () => {
      change({ [key]: initialState[key] }, labels[key] + " filter cleared");
      (field ?? document.querySelector("#ap-clear")).focus();
    });
    chips.append(chip);
  }
}

function filterName(form, state, key) {
  if (key === "stage") return { exported: "Exported", approved: "Approved, awaiting export", open: "In progress" }[state.stage];
  if (key === "flag") return flags[state.flag];
  if (key === "status") return statusLabels[state.status] ?? state.status;
  return form.elements[key]?.selectedOptions?.[0]?.textContent ?? state[key];
}

export function describeFilterChange(form, state, changed) {
  const key = ["flag", "status", "vendor", "gl", "currency", "type", "from", "to"].find(name => changed.includes(name));
  if (!key) return "";
  if (key === "from" || key === "to") return state.from || state.to ? "Date range applied" : "Date range cleared";
  if (key === "flag" || key === "status") {
    if (state.flag === "ready") return "Showing bills ready to export";
    if (state.flag) return "Showing " + flags[state.flag].toLowerCase();
    if (state.status === "PENDING_APPROVAL") return "Showing pending invoices";
    return state.status ? "Showing " + filterName(form, state, "status").toLowerCase() + " bills" : "Showing all statuses";
  }
  if (state[key] === initialState[key]) return labels[key] + " filter cleared";
  return "Filtered by " + labels[key].toLowerCase().replace("gl account", "GL account") + ": " + filterName(form, state, key);
}
