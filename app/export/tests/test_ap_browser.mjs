import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { cp, mkdir, mkdtemp, rm, writeFile } from "node:fs/promises";
import { createServer } from "node:net";
import { join } from "node:path";
import { fileURLToPath } from "node:url";

const { chromium } = await import(process.env.PLAYWRIGHT_MODULE ?? "playwright");
const root = fileURLToPath(new URL("../../../", import.meta.url));
const temporary = await mkdtemp(join(root, "storage", "ap-browser-"));
const port = await new Promise((resolve, reject) => {
  const listener = createServer();
  listener.on("error", reject);
  listener.listen(0, "127.0.0.1", () => {
    const { port } = listener.address();
    listener.close(() => resolve(port));
  });
});
const base = "http://127.0.0.1:" + port;
const api = base + "/api/index.php";
let server;
let browser;
try {
  for (const directory of ["app", "public", "vendor"]) {
    await cp(join(root, directory), join(temporary, directory), { recursive: true });
  }
  await mkdir(join(temporary, "storage"));
  await writeFile(join(temporary, "app", "bootstrap.php"), "<?php require_once __DIR__ . '/export/tests/ap_fixture.php';");
  server = spawn(process.env.PHP_BIN ?? "php", ["-S", "127.0.0.1:" + port, "-t", "public"], {
    cwd: temporary, env: { ...process.env, APP_BASE_PATH: "", TMP: temporary, TEMP: temporary }, windowsHide: true,
  });
  let serverLog = "";
  server.stderr.on("data", chunk => { serverLog = (serverLog + chunk).slice(-4000); });
  let signedOut;
  for (let attempt = 0; attempt < 50; attempt++) {
    signedOut = await fetch(api + "/export/dashboard").catch(() => null);
    if (signedOut) break;
    await new Promise(resolve => setTimeout(resolve, 80));
  }
  assert.equal(signedOut?.status, 401, serverLog);
  const login = username => fetch(api + "/session", {
    method: "POST", headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ username, password: "dashboard-test" }),
  });
  async function cookieFor(username) {
    const response = await login(username);
    assert.equal(response.status, 200, serverLog);
    return response.headers.get("set-cookie").split(";")[0];
  }
  const admin = await cookieFor("admin");
  const restricted = await cookieFor("blocked");
  const get = (path, cookie = admin, method = "GET") => fetch(api + "/export/" + path, { headers: { cookie }, method });
  assert.equal((await get("dashboard", restricted)).status, 403);
  assert.equal((await get("dashboard/csv", restricted)).status, 403);
  assert.equal((await get("invoices/1", restricted)).status, 403);
  assert.equal((await get("dashboard", admin, "POST")).status, 405);
  assert.equal((await get("dashboard?from=2025-05-05&to=2025-05-04")).status, 422);
  assert.equal((await get("invoices/999")).status, 404);
  assert.equal((await get("invoices/abc")).status, 422);
  const dashboard = await (await get("dashboard?gl=1&group=day")).json();
  assert.equal(dashboard.summary.TOTAL_VALUE, 110);
  assert.equal(dashboard.summary.LINE_VALUE, 40);
  assert.deepEqual((await (await get("dashboard?q=absent")).json()).invoices, []);
  const csv = await get("dashboard/csv?status=PENDING_APPROVAL");
  assert.match(csv.headers.get("content-type"), /^text\/csv/);
  assert.match(await csv.text(), /'=FORMULA/);
  const details = await (await get("invoices/1")).json();
  assert.equal(details.items.length, 3);
  assert.equal(details.history[0].ACTION_TYPE, "APPROVED");
  console.log("AP HTTP tests passed (SQLite fixture).");

  browser = await chromium.launch({ headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
  const [name, value] = admin.split("=");
  await context.addCookies([{ name, value, url: base }]);
  const page = await context.newPage();
  const errors = [];
  page.on("pageerror", error => errors.push(error.message));
  if (!process.env.AP_TEST_CHART_CDN) await page.route("https://cdn.jsdelivr.net/**", route => route.abort());
  const response = await page.goto(base + "/export/index.php?view=ap");
  assert.equal(response.status(), 200, serverLog);
  await page.getByRole("heading", { name: "Accounts Payable", exact: true }).waitFor();
  await page.getByText("21 invoices", { exact: true }).waitFor();
  await page.getByRole("button", { name: "Next", exact: true }).click();
  await page.getByText("Page 2 of 2", { exact: true }).waitFor();
  await page.getByRole("button", { name: "Previous", exact: true }).click();
  await page.getByRole("button", { name: "INV-001" }).click();
  await page.getByRole("heading", { name: "Invoice INV-001" }).waitFor();
  await page.getByText("Consulting", { exact: true }).waitFor();
  await page.getByText("Reviewed", { exact: true }).waitFor();
  await page.getByRole("button", { name: "Close", exact: true }).click();

  await page.getByLabel("GL account", { exact: true }).selectOption("1");
  await page.getByText("1 invoice", { exact: true }).waitFor();
  const engineSelect = page.getByLabel("Chart engine");
  const before = await page.locator("#ap-rows").innerText();
  let reloads = 0;
  page.on("request", request => {
    if (request.url().includes("/export/dashboard?")) reloads++;
  });
  for (const engine of ["echarts", "chartjs", "d3"]) {
    await engineSelect.selectOption(engine);
    if (process.env.AP_TEST_CHART_CDN) {
      const selector = engine === "d3" ? ".ap-plot > svg" : ".ap-plot canvas";
      await page.waitForFunction(({ engine, selector }) =>
        document.querySelector("#ap-engine").value === engine &&
        document.querySelectorAll(selector).length === 4 &&
        !document.querySelector("[data-widget=trend] .ap-chart-note").textContent, { engine, selector });
      if (engine === "d3") {
        await page.locator("[data-widget=gl] .ap-plot [role=button]").first().focus();
        await page.locator(".ap-tooltip:visible").waitFor();
      }
    }
  }
  assert.equal(await page.getByLabel("GL account", { exact: true }).inputValue(), "1");
  assert.equal(await page.locator("#ap-rows").innerText(), before);
  assert.equal(reloads, 0);
  if (!process.env.AP_TEST_CHART_CDN) await page.getByText("Chart engines are unavailable. Use Chart data and filters.").first().waitFor();
  await page.locator("[data-widget=vendor] summary").click();
  await page.getByLabel("Filter from Vendor Spending Analysis").selectOption("1");
  await page.getByRole("button", { name: /Remove Vendor filter Apex Office/ }).waitFor();
  await page.getByRole("button", { name: /Remove GL account filter/ }).click();
  await page.getByText("2 invoices", { exact: true }).waitFor();
  await page.getByRole("button", { name: "Clear all", exact: true }).click();
  await page.getByText("21 invoices", { exact: true }).waitFor();
  await page.getByRole("button", { name: "Pending approvals" }).click();
  await page.getByText("1 invoice", { exact: true }).waitFor();
  const downloadEvent = page.waitForEvent("download");
  await page.getByRole("button", { name: "Download CSV" }).click();
  assert.equal((await downloadEvent).suggestedFilename(), "ap-invoices.csv");
  await page.getByLabel("Search documents").fill("absent");
  await page.getByText("No invoices match these filters.", { exact: true }).waitFor();
  await page.getByRole("button", { name: "Clear all", exact: true }).click();
  await page.getByText("21 invoices", { exact: true }).waitFor();

  for (const width of [800, 390, 320]) {
    await page.setViewportSize({ width, height: 900 });
    const viewport = await page.evaluate(() => ({
      visible: document.documentElement.clientWidth, actual: document.documentElement.scrollWidth,
      columns: getComputedStyle(document.querySelector(".ap-chart-grid")).gridTemplateColumns.split(" ").length,
    }));
    assert.ok(viewport.actual <= viewport.visible + 1, "Unexpected page overflow at " + width);
    assert.equal(viewport.columns, 1);
  }
  assert.deepEqual(errors, []);
  console.log("AP browser interaction, fallback, CSV, and responsive layout checks passed."
    + (process.env.AP_TEST_CHART_CDN ? " All three CDN renderers exercised." : " CDN rendering skipped by offline test mode."));
} finally {
  await browser?.close();
  if (server) {
    const exited = new Promise(resolve => server.once("close", resolve));
    server.kill();
    await exited;
  }
  await rm(temporary, { recursive: true, force: true, maxRetries: 3 });
}
