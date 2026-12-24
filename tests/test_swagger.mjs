import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { runInNewContext } from "node:vm";

const page = "https://example.test/mini/public/swagger.html";
const base = new URL(".", page);
const api = "api/index.php/";
const spec = new URL("docs/index.php/spec/openapi.yaml", base);
const calls = [];
const root = { dataset: { specPrefix: "./docs/index.php/spec/" } };
const selector = {
  add(option) { this.value = option.value; this.selectedOptions = [option]; },
  addEventListener() {},
};
const elements = {
  "#swagger-ui": root, "#swagger-specification": selector,
  "#swagger-status": {}, "#swagger-source": {}, "#swagger-sign-in": {},
};
let intercept;
let sessionStatus = 200;
let sessions = 0;
await runInNewContext(readFileSync(new URL("../public/assets/js/swagger.js", import.meta.url), "utf8"), {
  URL, URLSearchParams, Headers, Response,
  document: { querySelector: key => elements[key] },
  Option: class { constructor(textContent, value) { Object.assign(this, { textContent, value }); } },
  window: {
    location: { href: page, search: "" },
    SwaggerUIBundle(options) {
      assert.equal(options.validatorUrl, null);
      assert.equal(options.showMutatedRequest, false);
      intercept = options.requestInterceptor;
      return {
        errActions: { clear() {} },
        specActions: { updateUrl() {}, updateSpec() {}, updateLoadingStatus() {} },
      };
    },
  },
  fetch: async (resource, options) => {
    const url = new URL(resource, page);
    calls.push(url.href);
    assert.equal(options.credentials, "same-origin");
    assert.equal(options.redirect, "error");
    if (url.pathname.endsWith("/catalog")) {
      return Response.json({ complete: { label: "Complete API", file: "openapi.yaml" } });
    }
    if (url.href === new URL(api + "session", base).href) {
      assert.equal(options.cache, "no-store");
      return Response.json({ csrf_token: "token-" + ++sessions }, { status: sessionStatus });
    }
    return new Response("openapi: 3.1.0", { headers: { "Content-Type": "application/yaml" } });
  },
});

const specRequest = await intercept({ url: spec.href });
assert.equal(await (await specRequest.userFetch(spec)).text(), "openapi: 3.1.0");
assert.equal(calls.filter(url => url === spec.href).length, 1);
await assert.rejects(specRequest.userFetch("https://outside.test/openapi.yaml"), /outside IntelliFlow Hub/);
await assert.rejects(intercept({ method: "POST", url: "https://outside.test/api/index.php/users" }), /only send requests/);
await assert.rejects(intercept({ method: "POST", url: new URL("login/index.php", base).href }), /only send requests/);

const get = await intercept({ url: new URL(api + "export/dashboard", base).href, method: "GET" });
const signIn = await intercept({ url: new URL(api + "session", base).href, method: "POST" });
assert.equal(get.headers, undefined);
assert.equal(signIn.headers, undefined);
assert.equal(sessions, 0);
const headers = { Accept: "application/json", "X-CSRF-Token": "stale" };
const write = await intercept({ url: new URL(api + "master_data/vendors", base).href, method: "POST", headers });
assert.equal(new Headers(write.headers).get("X-CSRF-Token"), "token-1");
assert.equal(new Headers(write.headers).get("Accept"), "application/json");
assert.equal(headers["X-CSRF-Token"], "stale");
const signOut = await intercept({ url: new URL(api + "session", base).href, method: "DELETE" });
assert.equal(new Headers(signOut.headers).get("X-CSRF-Token"), "token-2");
sessionStatus = 401;
await assert.rejects(intercept({ url: new URL(api + "users/1/update", base).href, method: "POST" }), /Sign in again/);
console.log("Swagger caches local documents, restricts requests to the mounted application, and fetches fresh CSRF tokens for writes.");
