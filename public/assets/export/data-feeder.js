async function loadRest(settings, filters, { signal } = {}) {
  if (!settings || typeof settings.url !== "string" || !settings.url) {
    throw new Error("The REST feeder URL is not configured.");
  }
  const url = new URL(settings.url, document.baseURI);
  if (url.origin !== window.location.origin) {
    throw new Error("The REST feeder URL must be on the same origin.");
  }
  if (filters.status) url.searchParams.set("status", filters.status);
  else url.searchParams.delete("status");
  const response = await fetch(url, { credentials: "same-origin", headers: { Accept: "application/json" }, signal });
  if (!response.ok) {
    if (response.status === 401) throw new Error("Sign in before loading finance data.");
    if (response.status === 403) throw new Error("Your account needs export read permission.");
    throw new Error("Finance data request failed (HTTP " + response.status + ").");
  }
  return response.json();
}

// Register additional loaders here. Every loader must return the same data contract.
const loaders = Object.create(null);
export function registerDataLoader(name, loader) {
  if (typeof name !== "string" || !name || typeof loader !== "function") throw new Error("A data loader needs a name and function.");
  if (Object.hasOwn(loaders, name)) throw new Error("Data loader already registered: " + name);
  loaders[name] = loader;
}
registerDataLoader("rest", loadRest);

export async function loadVendorSpend(config, filters = {}, context = {}) {
  if (!config || typeof config !== "object") throw new Error("The data feeder configuration is missing.");
  const loader = Object.hasOwn(loaders, config.loader) ? loaders[config.loader] : null;
  if (typeof loader !== "function") throw new Error("Unknown data loader: " + config.loader);
  const result = await loader(config[config.loader], filters, context);
  if (!result || result.currency !== "USD" || !Array.isArray(result.vendors) ||
      result.vendors.some(item => !item || typeof item.vendorId !== "string" || !item.vendorId ||
        typeof item.vendor !== "string" || !item.vendor.trim() ||
        typeof item.amount !== "number" || !Number.isFinite(item.amount) || item.amount < 0)) {
    throw new Error("The data loader returned an invalid USD vendor-spend response.");
  }
  const ids = new Set(result.vendors.map(item => item.vendorId));
  if (ids.size !== result.vendors.length || !Number.isFinite(result.vendors.reduce((sum, item) => sum + item.amount, 0))) {
    throw new Error("The data loader returned duplicate vendors or an unsupported total.");
  }
  return result.vendors;
}
