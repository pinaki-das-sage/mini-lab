import assert from "node:assert/strict";

globalThis.document = { baseURI: "https://example.test/mini/export/index.php" };
globalThis.window = { location: { origin: "https://example.test" } };
const { loadVendorSpend, registerDataLoader } = await import("../../../public/assets/export/data-feeder.js");
const config = { loader: "rest", rest: { url: "../api/index.php/export/vendor-spend" } };

const expected = [{ vendorId: "1", vendor: "Example", amount: 12.34 }];
globalThis.fetch = async (url, options) => {
  assert.equal(url.href, "https://example.test/mini/api/index.php/export/vendor-spend");
  assert.equal(options.credentials, "same-origin");
  return { ok: true, json: async () => ({ currency: "USD", vendors: expected }) };
};
assert.deepEqual(await loadVendorSpend(config), expected);
globalThis.fetch = async (url) => {
  assert.equal(url.href, "https://example.test/mini/api/index.php/export/vendor-spend?status=APPROVED");
  return { ok: true, json: async () => ({ currency: "USD", vendors: expected }) };
};
assert.deepEqual(await loadVendorSpend(config, { status: "APPROVED" }), expected);

globalThis.fetch = async () => ({ ok: true, json: async () => ({ currency: "USD", vendors: [] }) });
assert.deepEqual(await loadVendorSpend(config), []);
globalThis.fetch = async () => ({ ok: false, status: 401 });
await assert.rejects(loadVendorSpend(config), /Sign in/);
globalThis.fetch = async () => ({ ok: false, status: 403 });
await assert.rejects(loadVendorSpend(config), /permission/);
globalThis.fetch = async () => ({ ok: false, status: 500 });
await assert.rejects(loadVendorSpend(config), /HTTP 500/);
globalThis.fetch = async () => { throw new Error("Network unavailable"); };
await assert.rejects(loadVendorSpend(config), /Network unavailable/);
globalThis.fetch = async () => ({ ok: true, json: async () => ({ currency: "EUR", vendors: expected }) });
await assert.rejects(loadVendorSpend(config), /invalid USD/);
globalThis.fetch = async () => ({ ok: true, json: async () => ({ currency: "USD", vendors: [{ ...expected[0], amount: "12.34" }] }) });
await assert.rejects(loadVendorSpend(config), /invalid USD/);
config.loader = "missing";
await assert.rejects(loadVendorSpend(config), /Unknown data loader/);
config.loader = "rest";
config.rest.url = "https://other.example.test/data";
await assert.rejects(loadVendorSpend(config), /same origin/);
await assert.rejects(loadVendorSpend(null), /configuration is missing/);
console.log("Export feeder checks passed.");

registerDataLoader("oracle-service", async (settings, filters, context) => {
  assert.deepEqual(settings, { endpoint: "/private-service" });
  assert.equal(filters.status, "APPROVED");
  assert.equal(context.marker, true);
  return { currency: "USD", vendors: expected };
});
assert.deepEqual(await loadVendorSpend({ loader: "oracle-service", "oracle-service": { endpoint: "/private-service" } },
  { status: "APPROVED" }, { marker: true }), expected);
assert.throws(() => registerDataLoader("rest", async () => {}), /already registered/);
await assert.rejects(loadVendorSpend({ loader: "toString" }), /Unknown data loader/);
config.rest.url = "../api/index.php/export/vendor-spend";
const controller = new AbortController();
globalThis.fetch = async (url, options) => {
  assert.equal(options.signal, controller.signal);
  return { ok: true, json: async () => ({ currency: "USD", vendors: expected }) };
};
assert.deepEqual(await loadVendorSpend(config, {}, { signal: controller.signal }), expected);
globalThis.fetch = async () => ({ ok: true, json: async () => ({ currency: "USD", vendors: [expected[0], expected[0]] }) });
await assert.rejects(loadVendorSpend(config), /duplicate vendors/);
globalThis.fetch = async () => ({ ok: true, json: async () => ({ currency: "USD", vendors: [
  { ...expected[0], amount: Number.MAX_VALUE }, { ...expected[0], vendorId: "2", amount: Number.MAX_VALUE }
] }) });
await assert.rejects(loadVendorSpend(config), /unsupported total/);
console.log("Alternative loader, cancellation and contract checks passed.");
