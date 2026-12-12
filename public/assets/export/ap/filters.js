import { statusLabels } from "./chart-data.js";

export const filterKeys = ["q", "from", "to", "currency", "vendor", "gl", "type", "status", "flag"];
export const initialState = {
  q: "", from: "", to: "", currency: "all", vendor: "", gl: "", type: "", status: "", flag: "",
  group: "month", sort: "date", direction: "desc", page: 1,
  vendorSort: "count", approvalMode: "count",
};
const labels = { q: "Search", from: "From", to: "Through", currency: "Currency", vendor: "Vendor",
  gl: "GL account", status: "Bill status", type: "Type", flag: "Queue" };
const flags = { ready: "Ready to export", exceptions: "Needs attention", vendor_setup: "Vendor setup required",
  review: "Review or correction needed", aging: "Approval queue aging", retry: "Export needs a retry" };

export function queryParams(state, displayCurrency = "") {
  const params = new URLSearchParams();
  for (const key of [...filterKeys, "group", "sort", "direction", "page"]) {
    const value = key === "currency" ? state.currency || displayCurrency : state[key];
    if (value !== "") params.set(key, value);
  }
  return params;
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
    const name = field?.selectedOptions?.[0]?.textContent ?? statusLabels[state[key]] ?? flags[state[key]] ?? state[key];
    const chip = document.createElement("button");
    chip.type = "button";
    chip.textContent = labels[key] + " · " + name + " ×";
    chip.setAttribute("aria-label", "Remove " + labels[key] + " filter " + name);
    chip.addEventListener("click", () => {
      change({ [key]: initialState[key] });
      (field ?? document.querySelector("#ap-clear")).focus();
    });
    chips.append(chip);
  }
}
