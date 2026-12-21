import { initialState, filterKeys } from "./filters.js";
import { statusLabels } from "./chart-data.js";

export function readReportState(search) {
  const params = new URLSearchParams(search);
  const state = { ...initialState };
  const choices = {
    status: ["", ...Object.keys(statusLabels)], type: ["", "invoice", "expense"],
    flag: ["", "ready", "intacct_ready", "exceptions", "vendor_setup", "review", "aging", "retry"], stage: ["", "exported", "approved", "open"],
    group: ["month", "week", "day"], sort: ["date", "number", "vendor", "status", "amount", "due"],
    direction: ["asc", "desc"], vendorSort: ["count", "value", "name"], approvalMode: ["count", "value"],
  };
  for (const key of Object.keys(state)) {
    const value = params.get(key);
    if (value == null || value.length > 400) continue;
    if (choices[key] && !choices[key].includes(value)) continue;
    if (key === "page" && (!/^[1-9]\d{0,8}$/.test(value))) continue;
    if (["vendor", "gl"].includes(key) && value !== "" && !(key === "gl" && value === "unassigned") && !/^[1-9]\d{0,11}$/.test(value)) continue;
    if (["from", "to"].includes(key) && value && !/^\d{4}-\d{2}-\d{2}$/.test(value)) continue;
    if (key === "currency" && value !== "all" && !/^[A-Z]{3}$/.test(value)) continue;
    state[key] = key === "page" ? Number(value) : value;
  }
  if (state.currency === "all") {
    if (state.vendorSort === "value") state.vendorSort = "count";
  }
  if (state.flag === "intacct_ready") state.flag = "ready";
  return state;
}
export function writeReportState(state, replace = false) {
  const url = new URL(location.href);
  ["view", "engine", "q"].forEach(key => url.searchParams.delete(key));
  for (const key of Object.keys(initialState)) {
    if (state[key] === initialState[key]) url.searchParams.delete(key);
    else url.searchParams.set(key, String(state[key]));
  }
  if (url.href !== location.href) history[replace ? "replaceState" : "pushState"]({}, "", url);
}
export function reportKey(state) {
  return JSON.stringify([...filterKeys, "group", "vendorSort"].map(key => state[key]));
}
