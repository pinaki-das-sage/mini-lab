import { initialState, filterKeys } from "./filters.js";
import { statusLabels } from "./chart-data.js";

export function readReportState(search, defaultEngine, engines) {
  const params = new URLSearchParams(search);
  const state = { ...initialState, engine: defaultEngine };
  const choices = {
    status: ["", ...Object.keys(statusLabels)], type: ["", "invoice", "expense"],
    flag: ["", "ready", "exceptions", "vendor_setup", "review", "aging", "retry"], stage: ["", "exported", "approved", "open"],
    group: ["month", "week", "day"], sort: ["date", "number", "vendor", "status", "amount", "due"],
    direction: ["asc", "desc"], vendorSort: ["count", "value", "name"], approvalMode: ["count", "value"], engine: engines,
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
  return state;
}
export function writeReportState(state, defaultEngine, replace = false) {
  const defaults = { ...initialState, engine: defaultEngine };
  const url = new URL(location.href);
  for (const key of Object.keys(defaults)) {
    if (state[key] === defaults[key]) url.searchParams.delete(key);
    else url.searchParams.set(key, String(state[key]));
  }
  if (url.href !== location.href) history[replace ? "replaceState" : "pushState"]({}, "", url);
}
export function reportKey(state) {
  return JSON.stringify([...filterKeys, "group", "vendorSort"].map(key => state[key]));
}

export function createSavedViews(root, storageKey, snapshot, restore, notify) {
  const select = root.querySelector("select");
  const input = root.querySelector("input");
  let views = [];
  try {
    const stored = JSON.parse(localStorage.getItem(storageKey) || "[]");
    if (Array.isArray(stored)) views = stored.filter(item => item && typeof item.name === "string" && typeof item.query === "string").slice(0, 20);
  } catch { /* Saved views are optional when browser storage is unavailable. */ }
  function render() {
    const selected = select.value;
    select.replaceChildren(new Option("Choose a saved view", ""), ...views.map((item, index) => new Option(item.name, String(index))));
    select.value = [...select.options].some(option => option.value === selected) ? selected : "";
  }
  function save(next) {
    try { localStorage.setItem(storageKey, JSON.stringify(next)); views = next; render(); return true; }
    catch { notify("Saved views could not be stored in this browser."); return false; }
  }
  root.querySelector("[data-save-view]").addEventListener("click", () => {
    const name = input.value.trim();
    if (!name) { input.setCustomValidity("Enter a name for this view."); input.reportValidity(); return; }
    const existing = views.findIndex(item => item.name === name);
    if (existing < 0 && views.length >= 20) { notify("Delete a saved view before adding more than 20."); return; }
    const next = views.filter(item => item.name !== name);
    next.push({ name, query: new URLSearchParams({ ...snapshot(), page: 1 }).toString() });
    if (save(next)) { input.value = ""; notify("View saved in this browser."); }
  });
  input.addEventListener("input", () => input.setCustomValidity(""));
  select.addEventListener("change", () => { if (select.value !== "") restore(views[Number(select.value)].query); });
  root.querySelector("[data-delete-view]").addEventListener("click", () => {
    if (select.value !== "" && save(views.filter((_item, index) => index !== Number(select.value)))) { select.value = ""; notify("Saved view deleted."); }
  });
  render();
}
