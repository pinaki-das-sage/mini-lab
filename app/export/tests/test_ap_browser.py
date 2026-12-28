"""Verify the Export pages in Chromium through DevTools, using a disposable SQLite fixture."""
import base64
from contextlib import ExitStack
from http.cookiejar import CookieJar
import json
import os
from pathlib import Path
import shutil
import socket
import struct
import subprocess
import tempfile
import time
from urllib.error import HTTPError
from urllib.request import build_opener, HTTPCookieProcessor, Request, urlopen
from urllib.parse import urlsplit

ROOT = Path(__file__).resolve().parents[3]
PHP = os.getenv("PHP_BIN", "php")
CHROME = os.getenv("CHROMIUM_BIN", "chromium")
CDNS = ("https://cdn.jsdelivr.net/", "https://cdnjs.cloudflare.com/")


class DevTools:
    """Minimal WebSocket transport for the local Chromium DevTools endpoint."""

    def __init__(self, address):
        url = urlsplit(address)
        self.socket = socket.create_connection((url.hostname, url.port), timeout=30)
        self.reader = self.socket.makefile("rb")
        key = base64.b64encode(os.urandom(16)).decode()
        self.socket.sendall((
            f"GET {url.path} HTTP/1.1\r\nHost: {url.netloc}\r\n"
            f"Connection: Upgrade\r\nUpgrade: websocket\r\n"
            f"Sec-WebSocket-Key: {key}\r\nSec-WebSocket-Version: 13\r\n\r\n"
        ).encode())
        assert b" 101 " in self.reader.readline(), "DevTools WebSocket upgrade failed"
        while self.reader.readline() != b"\r\n":
            pass
        self.sequence = 0
        self.events = []

    def close(self):
        self.reader.close()
        self.socket.close()

    def receive(self):
        parts = []
        while True:
            header = self.reader.read(2)
            if len(header) != 2:
                raise ConnectionError("Chromium closed the DevTools socket")
            first, size = header
            if size == 126:
                size = struct.unpack("!H", self.reader.read(2))[0]
            elif size == 127:
                size = struct.unpack("!Q", self.reader.read(8))[0]
            parts.append(self.reader.read(size))
            if first & 128:
                return json.loads(b"".join(parts))

    def call(self, method, **params):
        self.sequence += 1
        body = json.dumps({"id": self.sequence, "method": method, "params": params}).encode()
        mask = os.urandom(4)
        header = bytes([129, 128 | len(body)]) if len(body) < 126 else bytes([129, 254]) + struct.pack("!H", len(body))
        self.socket.sendall(header + mask + bytes(byte ^ mask[i % 4] for i, byte in enumerate(body)))
        while True:
            message = self.receive()
            if "id" not in message:
                self.events.append(message)
                continue
            assert message["id"] == self.sequence, message
            if "error" in message:
                raise AssertionError(message["error"])
            return message.get("result", {})

    def evaluate(self, expression):
        result = self.call("Runtime.evaluate", expression=expression, returnByValue=True)
        assert "exceptionDetails" not in result, result
        return result["result"].get("value")

    def wait(self, expression):
        for _ in range(200):
            if self.evaluate(expression):
                return
            time.sleep(.05)
        raise AssertionError(f"Timed out waiting for {expression}")

    def click(self, selector):
        self.evaluate(f"document.querySelector({json.dumps(selector)}).click()")

    def change(self, selector, value):
        self.evaluate(f"""(() => {{
          const field = document.querySelector({json.dumps(selector)});
          field.value = {json.dumps(value)};
          field.dispatchEvent(new Event('change', {{ bubbles: true }}));
        }})()""")

    def requests(self, prefix=CDNS):
        self.evaluate("true")
        return [event["params"]["request"]["url"] for event in self.events
                if event["method"] == "Network.requestWillBeSent"
                and event["params"]["request"]["url"].startswith(prefix)]


def stop(process):
    process.terminate()
    process.wait(timeout=10)


def start_browser(stack, directory):
    options = [CHROME, "--headless", "--disable-background-networking", "--remote-debugging-port=0",
               "--no-first-run", "--disable-gpu", f"--user-data-dir={directory}", "about:blank"]
    if hasattr(os, "geteuid") and os.geteuid() == 0:
        options.append("--no-sandbox")
    chrome = subprocess.Popen(options, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    stack.callback(stop, chrome)
    port_file = directory / "DevToolsActivePort"
    for _ in range(100):
        if port_file.is_file():
            break
        assert chrome.poll() is None, "Chromium exited before opening DevTools"
        time.sleep(.05)
    port = port_file.read_text().splitlines()[0]
    with urlopen(f"http://127.0.0.1:{port}/json/list", timeout=5) as response:
        targets = json.load(response)
    cdp = DevTools(next(target["webSocketDebuggerUrl"] for target in targets if target["type"] == "page"))
    stack.callback(cdp.close)
    cdp.call("Network.enable")
    cdp.call("Runtime.enable")
    cdp.call("Network.setCacheDisabled", cacheDisabled=True)
    cdp.call("Network.emulateNetworkConditions", offline=False, latency=250, downloadThroughput=-1, uploadThroughput=-1)
    return cdp


def request(opener, base, path, payload=None):
    target = Request(base + path, data=None if payload is None else json.dumps(payload).encode(),
                     headers={"Content-Type": "application/json"})
    try:
        response = opener.open(target, timeout=5)
    except HTTPError as error:
        response = error
    with response:
        body = response.read().decode()
        if response.headers.get_content_type() == "application/json":
            body = json.loads(body)
        return response.status, body


def check_http(base):
    api = "/api/index.php"
    jar = CookieJar()
    admin = build_opener(HTTPCookieProcessor(jar))
    restricted = build_opener(HTTPCookieProcessor(CookieJar()))
    assert request(admin, base, api + "/export/dashboard")[0] == 401
    assert request(admin, base, api + "/export/invoices/1/intacct-preview")[0] == 401
    docs = "/swagger.html?spec=export"
    catalog = "/docs/index.php/catalog"
    spec = "/docs/index.php/spec/export/openapi.yaml"
    assert request(admin, base, catalog)[0] == 401
    for username, opener in [("admin", admin), ("blocked", restricted)]:
        assert request(opener, base, api + "/session",
                       {"username": username, "password": "dashboard-test"})[0] == 200
    for path in ["dashboard", "dashboard/csv", "invoices/1", "invoices/1/intacct-preview"]:
        assert request(restricted, base, api + "/export/" + path)[0] == 403
    assert request(restricted, base, "/export/index.php?view=export")[0] == 403
    assert request(restricted, base, "/dashboard/index.php")[0] == 403
    assert request(restricted, base, catalog)[0] == 403
    assert request(restricted, base, spec)[0] == 403
    assert "swagger-ui-dist@5.34.1" in request(admin, base, docs)[1]
    assert "openapi: 3.1.0" in request(admin, base, spec)[1]
    assert request(admin, base, "/export/index.php?view=api-docs")[0] == 404
    assert request(admin, base, "/export/index.php/spec/export/openapi.yaml")[0] == 404
    assert request(admin, base, "/export/index.php/spec/common/starter-api.yaml")[0] == 404
    assert request(admin, base, api + "/export/dashboard?from=2025-05-05&to=2025-05-04")[0] == 422
    assert request(admin, base, api + "/export/invoices/999")[0] == 404
    preview_path = api + "/export/invoices/"
    assert request(admin, base, preview_path + "999/intacct-preview")[0] == 404
    assert request(admin, base, preview_path + "bad/intacct-preview")[0] == 422
    assert request(admin, base, preview_path + "6/intacct-preview")[0] == 409
    assert request(admin, base, preview_path + "1/intacct-preview", {})[0] == 405
    code, preview = request(admin, base, preview_path + "1/intacct-preview")
    assert code == 200 and preview["ready"] and preview["payload"] is not None
    scope = api + "/export/dashboard?currency=all"
    code, report = request(admin, base, scope)
    assert code == 200
    code, ready = request(admin, base, scope + "&section=invoices&ready_only=1")
    assert code == 200 and ready["total"] == int(report["summary"]["READY_COUNT"]) == 1
    assert request(admin, base, scope + "&ready_only=invalid")[0] == 422
    code, report = request(admin, base, api + "/export/dashboard?gl=1")
    assert code == 200 and report["summary"]["TOTAL_VALUE"] == 110 and report["summary"]["LINE_VALUE"] == 40
    code, invoice = request(admin, base, api + "/export/invoices/1")
    assert code == 200 and len(invoice["items"]) == 3 and invoice["history"][0]["ACTION_TYPE"] == "APPROVED"
    code, csv = request(admin, base, api + "/export/dashboard/csv?status=PENDING_APPROVAL")
    assert code == 200 and "'=FORMULA" in csv
    code, csv = request(admin, base, api + "/export/dashboard/csv?currency=all&vendor=1")
    assert code == 200 and len(csv.splitlines()) == 4 and "Birch Services" not in csv
    code, table_page = request(admin, base, api + "/export/dashboard?currency=all&section=invoices&page=2")
    assert code == 200 and table_page["total"] == 22 and len(table_page["invoices"]) == 7
    assert "summary" not in table_page and "options" not in table_page
    assert request(admin, base, api + "/export/dashboard?section=invalid")[0] == 422
    assert request(admin, base, api + "/export/dashboard?section[]=invoices")[0] == 422
    assert request(admin, base, api + "/export/dashboard?currency=all&vendor_order=value")[0] == 422
    code, exported = request(admin, base, api + "/export/dashboard?currency=all&stage=exported")
    assert code == 200 and exported["summary"]["INVOICE_COUNT"] == 1
    print("AP permissions, report, invoice details and CSV HTTP checks passed.")
    return next(iter(jar))


def check_browser(cdp, base, cookie):
    cdp.call("Network.setCookie", url=base, name=cookie.name, value=cookie.value)
    cdp.call("Page.navigate", url=base + "/dashboard/index.php")
    cdp.wait("document.querySelectorAll('[data-chart-engine=chartjs]').length === 4")
    assert cdp.evaluate("document.querySelector('h1').textContent === 'Welcome, Administrator'")
    assert cdp.evaluate("""[...document.querySelectorAll('nav a')].map(link => link.textContent)""") == [
        "Home", "Master Data", "Ingestion", "Approvals", "Dashboard", "Export", "Users"
    ]
    assert cdp.evaluate("!document.querySelector('.ap-view-tabs, #ap-engine, #ap-saved-views, input[type=search], select[name=status]')")
    assert len(cdp.requests()) == 1 and "chart.js@4.4.8" in cdp.requests()[0], cdp.requests()
    cdp.wait("document.querySelector('#ap-result-count').textContent === '22 bills'")
    assert cdp.evaluate("document.querySelectorAll('.ap-kpi').length === 7")
    cdp.call("Emulation.setDeviceMetricsOverride", width=1440, height=900, deviceScaleFactor=1, mobile=False)
    assert cdp.evaluate("""(() => {
      const fields = [...document.querySelectorAll('#ap-filters .ap-fields :is(input, select)')];
      const boxes = fields.map(field => field.getBoundingClientRect());
      return fields.map(field => field.name).join(',') === 'from,to,currency,vendor,gl,type'
        && boxes.every(box => box.top === boxes[0].top && box.height === boxes[0].height);
    })()""")
    cdp.call("Emulation.clearDeviceMetricsOverride")
    assert cdp.evaluate("""(() => {
      const values = [...document.querySelectorAll('#ap-bill-value strong')].map(node => node.textContent);
      return values.length === 2 && values.some(value => value.startsWith('USD ') && value.includes('206.00'))
        && values.some(value => value.startsWith('EUR ') && value.includes('800.00'));
    })()""")

    cdp.change("select[name=gl]", "1")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '2 bills'")
    assert cdp.evaluate("document.querySelector('#ap-toast-text').textContent.startsWith('Filtered by GL account:')")
    cdp.click("#ap-toast-close")
    assert cdp.evaluate("document.querySelector('#ap-toast').hidden")
    cdp.call("Network.emulateNetworkConditions", offline=False, latency=0, downloadThroughput=-1, uploadThroughput=-1)

    def count(text):
        cdp.wait(f"document.querySelector('#ap-result-count').textContent === {json.dumps(text)}")

    def reset():
        cdp.click("#ap-clear")
        count("22 bills")
        cdp.wait("document.querySelectorAll('[data-chart-engine=chartjs]').length === 4")

    reset()
    chart_requests = len(cdp.requests(base + "/api/index.php/export/dashboard?"))
    cdp.change("#ap-bill-filters [name=vendor]", "2")
    cdp.click("#ap-bill-filters button[type=submit]")
    count("19 bills")
    assert cdp.evaluate("document.querySelector('#ap-message').textContent.startsWith('22 bills')")
    report_requests = cdp.requests(base + "/api/index.php/export/dashboard?")
    assert len(report_requests) == chart_requests + 1 and "section=invoices" in report_requests[-1]
    cdp.click("#ap-csv")
    cdp.wait("document.querySelector('#ap-message').textContent === 'Filtered CSV downloaded.'")
    assert "vendor=2" in cdp.requests(base + "/api/index.php/export/dashboard/csv?")[-1]
    cdp.click("#ap-bill-filter-clear")
    count("22 bills")

    cdp.change("#ap-period", "30")
    count("0 bills")
    assert cdp.evaluate("document.querySelector('input[name=from]').value !== ''")
    cdp.change("#ap-period", "90")
    count("0 bills")
    cdp.change("#ap-period", "quarter")
    count("0 bills")
    cdp.change("#ap-period", "custom")
    assert cdp.evaluate("document.activeElement.name === 'from'")
    cdp.change("input[name=from]", "2025-05-04")
    cdp.change("input[name=to]", "2025-05-04")
    count("1 bill")
    cdp.change("input[name=to]", "2025-05-03")
    cdp.wait("document.querySelector('#ap-message').dataset.error === 'true'")
    cdp.change("input[name=to]", "2025-05-04")
    count("1 bill")
    reset()

    cdp.change("select[name=type]", "expense")
    count("0 bills")
    assert cdp.evaluate("document.querySelector('#ap-message').textContent === 'Expense reporting is not available in the current invoice schema.'")
    cdp.change("select[name=type]", "invoice")
    count("22 bills")
    cdp.change("select[name=vendor]", "1")
    count("3 bills")
    cdp.change("select[name=gl]", "1")
    count("2 bills")
    cdp.change("select[name=currency]", "USD")
    count("1 bill")
    cdp.change("#ap-approval-mode", "value")
    cdp.change("#ap-group", "week")
    count("1 bill")
    cdp.change("#ap-group", "day")
    count("1 bill")
    cdp.change("#ap-group", "month")
    count("1 bill")
    for value in ("value", "name", "count"):
        cdp.change("#ap-vendor-sort", value)
        assert cdp.evaluate("document.querySelector('#ap-vendor-sort').value") == value
    cdp.evaluate("""[...document.querySelectorAll('#ap-chips button')]
      .find(item => item.getAttribute('aria-label').startsWith('Remove Vendor')).click()""")
    count("1 bill")
    assert cdp.evaluate("document.querySelector('select[name=vendor]').value === ''")
    reset()

    cdp.click("#ap-next")
    cdp.wait("document.querySelector('#ap-page').textContent === 'Page 2 of 2'")
    cdp.click("#ap-back")
    cdp.wait("document.querySelector('#ap-page').textContent === 'Page 1 of 2'")
    for column in ("number", "vendor", "date", "amount", "status"):
        cdp.click(f"[data-sort={column}]")
        count("22 bills")
        assert cdp.evaluate(f"document.querySelector('[data-sort={column}]').parentElement.hasAttribute('aria-sort')")
    cdp.change("input[name=from]", "2025-05-04")
    cdp.change("input[name=to]", "2025-05-04")
    count("1 bill")
    cdp.click("#ap-rows [aria-label='View details for INV-001']")
    cdp.wait("document.querySelector('#ap-detail-title').textContent === 'Bill INV-001'")
    cdp.wait("document.querySelector('#ap-detail').innerText.includes('Reviewed')")
    cdp.click("#ap-detail button")
    cdp.wait("!document.querySelector('#ap-detail').open")
    cdp.click("#ap-csv")
    cdp.wait("document.querySelector('#ap-message').textContent === 'Filtered CSV downloaded.'")
    assert "from=2025-05-04" in cdp.requests(base + "/api/index.php/export/dashboard/csv?")[-1]
    reset()

    for position, bills in [(2, "1 bill"), (3, "1 bill"), (4, "20 bills"), (1, "22 bills")]:
        cdp.click(f"#ap-kpis .ap-kpi:nth-child({position})")
        count(bills)
        expected = {1: "", 2: "status=PENDING_APPROVAL", 3: "flag=ready", 4: "flag=exceptions"}[position]
        assert cdp.evaluate("location.search.includes(" + json.dumps(expected) + ")")
    cdp.change('[name=vendor]', "2")
    count("19 bills")
    cdp.click("#ap-kpis .ap-kpi:nth-child(5)")
    count("17 bills")
    assert cdp.evaluate("new URLSearchParams(location.search).get('status')") == "DRAFT"
    assert cdp.evaluate("document.querySelector('[name=vendor]').value") == "2"
    assert cdp.evaluate("document.querySelector('#ap-chips').textContent.includes('Draft')")
    assert cdp.evaluate("document.querySelector('#ap-toast-text').textContent") == "Showing draft bills"
    reset()
    cdp.click("#ap-kpis .ap-kpi:nth-child(4)")
    count("20 bills")
    cdp.wait("document.querySelector('.ap-report-status-legend') && !document.querySelector('[data-widget=approval] .ap-chart-layer').inert")
    cdp.evaluate("""[...document.querySelectorAll('.ap-report-status-legend button')]
      .find(item => item.textContent.startsWith('Draft')).click()""")
    count("17 bills")
    assert cdp.evaluate("new URLSearchParams(location.search).get('status')") == "DRAFT"
    assert "flag=" not in cdp.requests(base + "/api/index.php/export/dashboard?")[-1]
    reset()
    for position, bills in [(1, "0 bills"), (2, "20 bills"), (3, "1 bill"), (4, "1 bill")]:
        cdp.click(f"#ap-attention button:nth-child({position})")
        count(bills)
        reset()

    for widget, label, bills in [
        ("currency", "EUR", "1 bill"), ("vendor", "Apex Office", "3 bills"),
        ("approval", "Draft", "17 bills"), ("trend", "2025-03", "17 bills"),
    ]:
        cdp.wait("document.querySelectorAll('[data-chart-engine=chartjs]').length === 4")
        cdp.evaluate(f"""(() => {{
          const select = document.querySelector('[data-widget={widget}] .ap-chart-options select');
          select.value = [...select.options].find(option => option.textContent.startsWith({json.dumps(label)})).value;
          select.dispatchEvent(new Event('change', {{ bubbles: true }}));
        }})()""")
        count(bills)
        if widget == "vendor":
            assert cdp.evaluate("document.querySelector('select[name=vendor]').value") == "1"
            assert cdp.evaluate("document.querySelector('#ap-kpis strong').textContent") == "3"
            assert cdp.evaluate("document.querySelector('#ap-chips').textContent.includes('Apex Office')")
            assert cdp.evaluate("document.querySelector('#ap-toast-text').textContent.startsWith('Filtered by vendor: Apex Office')")
            assert cdp.evaluate("""[...document.querySelectorAll('#ap-rows tr')]
              .every(row => row.cells[1].textContent === 'Apex Office')""")
            assert cdp.evaluate("document.querySelectorAll('.ap-chart-options select').length") == 4
            cdp.click("#ap-csv")
            cdp.wait("document.querySelector('#ap-message').textContent === 'Filtered CSV downloaded.'")
            assert "vendor=1" in cdp.requests(base + "/api/index.php/export/dashboard/csv?")[-1]
        cdp.click(f"[data-widget={widget}] [data-chart-back]")
        count("22 bills")
        cdp.wait(f"document.querySelector('[data-widget={widget}] [data-chart-back]').disabled")
    cdp.click("#ap-clear")
    assert cdp.evaluate("document.querySelectorAll('#ap-toast:not([hidden])').length === 1")
    assert cdp.evaluate("document.querySelector('#ap-toast-text').textContent === 'All filters cleared'")
    cdp.wait("document.querySelector('#ap-toast').hidden")
    cdp.call("Emulation.setEmulatedMedia", features=[{"name": "prefers-reduced-motion", "value": "reduce"}])
    cdp.click("#ap-clear")
    assert cdp.evaluate("getComputedStyle(document.querySelector('#ap-toast')).animationName") == "none"

    cdp.wait("document.querySelectorAll('[data-chart-engine=chartjs]').length === 4")
    x, y = cdp.evaluate("""(() => {
      const layer = document.querySelector('[data-widget=vendor] [data-chart-engine]');
      layer.scrollIntoView({ block: 'center' });
      const canvas = layer.querySelector('canvas');
      const point = Chart.getChart(canvas).getDatasetMeta(0).data[0].getCenterPoint();
      const rect = canvas.getBoundingClientRect();
      return [rect.left + point.x, rect.top + point.y];
    })()""")
    for mouse_event in ("mousePressed", "mouseReleased"):
        cdp.call("Input.dispatchMouseEvent", type=mouse_event, x=x, y=y, button="left", clickCount=1)
    count("19 bills")
    cdp.click("[data-widget=vendor] [data-chart-back]")
    count("22 bills")
    cdp.wait("document.querySelector('.ap-report-status-legend button') !== null && !document.querySelector('[data-widget=approval] .ap-chart-layer').inert")
    cdp.evaluate("""[...document.querySelectorAll('.ap-report-status-legend button')]
      .find(button => button.textContent.startsWith('Draft')).click()""")
    count("17 bills")
    cdp.wait("""(() => {
      const legend = document.querySelector('.ap-report-status-legend');
      return legend && !legend.closest('.ap-chart-layer').inert
        && [...legend.querySelectorAll('button')].some(button => button.textContent.startsWith('Pending approval'))
        && legend.querySelector('[aria-pressed=true]')?.textContent.includes('77.3%');
    })()""")
    cdp.evaluate("""[...document.querySelectorAll('.ap-report-status-legend button')]
      .find(button => button.textContent.startsWith('Pending approval')).click()""")
    count("1 bill")
    cdp.wait("document.querySelector('.ap-report-status-legend [aria-pressed=true]')?.textContent.startsWith('Pending approval')")
    assert cdp.evaluate("document.querySelector('#ap-dashboard').dataset.chartTheme === 'chartjs'")
    cdp.click("[data-widget=approval] [data-chart-back]")
    count("17 bills")
    cdp.wait("!document.querySelector('[data-widget=approval] [data-chart-back]').disabled")
    cdp.click("[data-widget=approval] [data-chart-back]")
    count("22 bills")
    print("Chromium: Chart.js clicks, cross-filtering, per-chart Back, KPI actions, filters, sorting, pagination, details and CSV passed.")

    for width in (390, 320):
        cdp.call("Emulation.setDeviceMetricsOverride", width=width, height=900, deviceScaleFactor=1, mobile=False)
        try:
            cdp.wait("document.documentElement.scrollWidth <= innerWidth + 1")
        except AssertionError as error:
            sizes = cdp.evaluate("""[...document.querySelectorAll('#ap-dashboard, #ap-dashboard > *')]
              .map(node => [node.id || node.className, Math.round(node.getBoundingClientRect().right), node.scrollWidth])""")
            raise AssertionError(f"Overflow at {width}px: {sizes}") from error

    cdp.call("Network.setBlockedURLs", urls=["*chart.js@4.4.8*"])
    cdp.call("Page.navigate", url=base + "/dashboard/index.php?test=blocked")
    cdp.wait("document.querySelector('#ap-chart-state')?.dataset.error === 'true'")
    assert cdp.evaluate("document.querySelectorAll('.ap-chart-options select').length === 4")
    cdp.call("Network.setBlockedURLs", urls=[])
    cdp.click("#ap-refresh")
    cdp.wait("document.querySelectorAll('[data-chart-engine=chartjs]').length === 4")
    print("Chromium: CDN failure left chart filters available and Refresh restored charts.")


def check_report_state(cdp, base):
    cdp.call("Emulation.clearDeviceMetricsOverride")
    cdp.call("Page.navigate", url=base + "/dashboard/index.php")
    cdp.wait("document.querySelectorAll('[data-chart-engine=chartjs]').length === 4 && document.querySelector('#ap-result-count').textContent === '22 bills'")
    assert cdp.evaluate("document.querySelector('option[value=expense]').disabled")
    assert cdp.evaluate("[...document.querySelectorAll('[data-chart-back]')].every(button => button.disabled)")
    cdp.change("select[name=currency]", "USD")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '21 bills'")
    assert cdp.evaluate("document.querySelectorAll('#ap-bill-value strong').length === 1 && document.querySelector('#ap-bill-value strong').textContent.startsWith('USD ') && document.querySelector('#ap-bill-value strong').textContent.includes('206.00')")
    cdp.wait("document.querySelector('[data-widget=approval] .ap-chart-options select') !== null")
    cdp.evaluate("""(() => {
      const select = document.querySelector('[data-widget=approval] .ap-chart-options select');
      select.value = [...select.options].find(option => option.textContent.startsWith('Draft')).value;
      select.dispatchEvent(new Event('change', {bubbles:true}));
    })()""")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '17 bills'")
    assert cdp.evaluate("document.querySelector('#ap-bill-value strong').textContent.startsWith('USD ') && document.querySelector('#ap-bill-value strong').textContent.includes('0.00')")
    cdp.wait("!document.querySelector('[data-widget=approval] [data-chart-back]').disabled")
    cdp.click("[data-widget=approval] [data-chart-back]")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '21 bills'")
    assert cdp.evaluate("document.querySelector('select[name=currency]').value === 'USD'")
    assert cdp.evaluate("!new URLSearchParams(location.search).has('status')")
    cdp.click("#ap-clear")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '22 bills'")
    assert cdp.evaluate("!document.querySelector('#ap-approval-mode option[value=value]').disabled")
    cdp.change("#ap-approval-mode", "value")
    cdp.wait("!document.querySelector('#ap-workflow-currency-field').hidden && document.querySelector('[data-widget=approval] .ap-chart-note').textContent.includes('Choose a currency')")
    assert cdp.evaluate("document.querySelector('select[name=currency]').value === 'all'")
    cdp.change("#ap-workflow-currency", "USD")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '21 bills' && document.querySelectorAll('[data-chart-engine=chartjs]').length === 4")
    cdp.wait("""(() => {
      const canvas = document.querySelector('[data-widget=approval] [data-chart-engine=chartjs] canvas');
      return canvas && Chart.getChart(canvas).data.datasets[0].data.reduce((sum, value) => sum + value, 0) === 206;
    })()""")
    assert cdp.evaluate("document.querySelector('#ap-approval-mode').value === 'value' && document.querySelector('select[name=currency]').value === 'USD'")
    cdp.click("#ap-clear")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '22 bills'")
    assert cdp.evaluate("document.querySelector('#ap-approval-mode').value === 'count' && document.querySelector('#ap-workflow-currency-field').hidden")
    cdp.evaluate("window.reviewLayers = [...document.querySelectorAll('[data-chart-engine]')]")
    cdp.click("#ap-next")
    cdp.wait("document.querySelector('#ap-page').textContent === 'Page 2 of 2'")
    assert "section=invoices" in cdp.requests(base + "/api/index.php/export/dashboard?")[-1]
    assert cdp.evaluate("reviewLayers.every(node => node.isConnected)")
    cdp.click("#ap-back")
    cdp.wait("document.querySelector('#ap-page').textContent === 'Page 1 of 2'")
    cdp.click("#ap-kpis .ap-kpi:nth-child(2)")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '1 bill'")
    assert cdp.evaluate("new URLSearchParams(location.search).get('status') === 'PENDING_APPROVAL'")
    cdp.call("Page.reload")
    cdp.wait("document.querySelector('#ap-result-count')?.textContent === '1 bill' && document.querySelectorAll('[data-chart-engine=chartjs]').length === 4")
    cdp.click("#ap-clear")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '22 bills'")
    cdp.evaluate("history.back()")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '1 bill'")
    cdp.evaluate("history.forward()")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '22 bills'")
    cdp.wait("document.querySelector('[data-widget=trend] .ap-chart-options select') !== null")
    cdp.evaluate("""(() => {
      const select = document.querySelector('[data-widget=trend] .ap-chart-options select');
      select.value = [...select.options].find(option => option.textContent.includes('Approved, awaiting export')).value;
      select.dispatchEvent(new Event('change', {bubbles:true}));
    })()""")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '1 bill'")
    assert cdp.evaluate("new URLSearchParams(location.search).get('stage') === 'approved'")
    assert "stage=approved" in cdp.requests(base + "/api/index.php/export/dashboard?")[-1]
    screenshots = os.getenv("EXPORT_REVIEW_SCREENSHOTS")
    if screenshots:
        destination = Path(screenshots)
        destination.mkdir(parents=True, exist_ok=True)
        cdp.call("Page.navigate", url=base + "/dashboard/index.php")
        cdp.wait("document.querySelectorAll('[data-chart-engine=chartjs]').length === 4")
        for width, suffix in [(1440, "desktop"), (390, "mobile")]:
            cdp.call("Emulation.setDeviceMetricsOverride", width=width, height=1100, deviceScaleFactor=1, mobile=False)
            cdp.wait("document.documentElement.scrollWidth <= innerWidth + 1")
            time.sleep(.2)
            image = cdp.call("Page.captureScreenshot", captureBeyondViewport=True)
            (destination / ("dashboard-" + suffix + ".png")).write_bytes(base64.b64decode(image["data"]))
    print("Chromium: single dashboard, table-only paging, URL reload, Back/Forward, and stage drill-down passed.")


def check_swagger(cdp, base):
    docs = base + "/swagger.html"
    specs = base + "/docs/index.php/spec/"
    chart_requests = len(cdp.requests())
    cdp.call("Page.navigate", url=docs)
    cdp.wait("document.querySelectorAll('#swagger-ui .opblock').length === 24")
    assert cdp.evaluate("!document.querySelector('nav[aria-label=\"Primary navigation\"]')")
    assert cdp.evaluate("document.querySelector('#swagger-specification').selectedOptions[0].textContent") == "Complete API"
    initial = cdp.requests(specs)
    assert initial[0] == specs + "openapi.yaml"
    assert len(initial) == len(set(initial)), initial
    assert not any(url.endswith("/openapi.yaml") for url in initial[1:]), initial
    assert len(cdp.requests()) == chart_requests + 2, cdp.requests()
    for manifest, paths in [
        ("master_data/openapi.yaml", ["/master_data/gl_accounts", "/master_data/gl_accounts/{glAccountId}",
                                      "/master_data/vendors", "/master_data/vendors", "/master_data/vendors/payment_terms",
                                      "/master_data/vendors/{vendorId}", "/master_data/vendors/{vendorId}/sync"]),
        ("ingestion/openapi.yaml", ["/ingestion/uploads", "/ingestion/uploads/{uploadId}/extraction"]),
        ("approvals/openapi.yaml", ["/approvals/invoices/{invoiceId}/decision"]),
        ("export/openapi.yaml", ["/export/dashboard", "/export/dashboard/csv", "/export/invoices/{invoiceId}",
                                 "/export/invoices/{invoiceId}/intacct-preview", "/export/vendor-spend"]),
    ]:
        before = len(cdp.requests(specs))
        cdp.change("#swagger-specification", "/docs/index.php/spec/" + manifest)
        cdp.wait(f"document.querySelectorAll('#swagger-ui:not([hidden]) .opblock').length === {len(paths)}")
        assert cdp.evaluate("""[...document.querySelectorAll('.opblock-summary-path')]
          .map(node => node.textContent).sort()""") == paths
        assert cdp.requests(specs)[before:] == [specs + manifest], cdp.requests(specs)[before:]
    before = len(cdp.requests(specs))
    cdp.change("#swagger-specification", "/docs/index.php/spec/master_data/openapi.yaml")
    cdp.wait("document.querySelectorAll('#swagger-ui:not([hidden]) .opblock').length === 7")
    cdp.change("#swagger-specification", "/docs/index.php/spec/export/openapi.yaml")
    cdp.wait("document.querySelectorAll('#swagger-ui:not([hidden]) .opblock').length === 5")
    assert len(cdp.requests(specs)) == before
    assert len(cdp.requests(base + "/docs/index.php/catalog")) == 1
    cdp.evaluate("""[...document.querySelectorAll('.opblock')].find(block =>
      block.querySelector('.opblock-summary-path').textContent === '/export/dashboard')
      .querySelector('.opblock-summary-control').click()""")
    cdp.wait("document.querySelector('.opblock.is-open .try-out__btn') !== null")
    cdp.click(".opblock.is-open .try-out__btn")
    cdp.wait("document.querySelector('.opblock.is-open input[placeholder*=vendor]') !== null || "
             "document.querySelector('.opblock.is-open .parameters')?.textContent.includes('vendor')")
    cdp.click(".opblock.is-open .execute")
    cdp.wait("document.querySelector('.live-responses-table tbody .response-col_status')?.textContent.trim() === '200'")
    assert cdp.requests(base + "/api/index.php/export/dashboard")
    assert not cdp.evaluate("Boolean(document.querySelector('#swagger-ui .errors-wrapper'))")

    before = len(cdp.requests(specs))
    cdp.call("Page.navigate", url=docs + "?spec=export")
    cdp.wait("location.search === '?spec=export' && document.querySelectorAll('#swagger-ui .opblock').length === 5")
    direct_export = cdp.requests(specs)[before:]
    assert direct_export[0] == specs + "export/openapi.yaml"
    assert all(url.startswith((specs + "export/", specs + "common/")) for url in direct_export), direct_export
    assert len(direct_export) == len(set(direct_export)), direct_export
    print("Shared Swagger renders all five selections, loads only their dependencies, reuses requests, and executes an authenticated report.")


def check_bill_workflow(cdp, base):
    cdp.call("Page.navigate", url=base + "/dashboard/index.php?currency=USD&vendor=1&status=APPROVED")
    ready = '#ap-kpis [data-metric=ready]'
    workflow = '#ap-bill-filters [name=workflow]'
    cdp.wait(f"document.querySelector('{ready} strong')?.textContent === '1'")
    assert cdp.evaluate(f"""[...document.querySelector('{workflow}').options]
      .some(option => option.textContent === 'Ready to Export')""")
    assert not cdp.evaluate(f"""[...document.querySelector('{workflow}').options]
      .some(option => option.textContent === 'Approved')""")
    cdp.click(ready)
    cdp.wait("document.querySelector('#ap-result-count').textContent === '1 bill'")
    assert cdp.evaluate(f"document.querySelector('{workflow}').value") == "ready"
    assert cdp.evaluate(f"document.querySelector('{ready}').getAttribute('aria-pressed')") == "true"
    assert cdp.evaluate("document.querySelector('#ap-rows').textContent.includes('INV-001')")
    assert not cdp.evaluate("document.querySelector('#ap-rows').textContent.includes('INV-005')")
    assert cdp.evaluate("document.querySelector('#ap-chips').textContent.includes('Ready to export')")
    assert cdp.evaluate("document.querySelector('#ap-toast-text').textContent") == "Showing bills ready to export"
    cdp.wait("document.querySelector('.ap-report-status-legend [aria-pressed=true]')?.textContent.startsWith('Ready to export')")
    cdp.click(ready)
    cdp.wait("document.querySelector('#ap-result-count').textContent === '2 bills'")
    assert cdp.evaluate(f"document.querySelector('{workflow}').value") == ""
    assert not cdp.evaluate("document.querySelector('#ap-chips').textContent.includes('Ready to export')")
    assert cdp.evaluate("document.querySelector('#ap-toast-text').textContent") == "Ready to export filter cleared"
    cdp.change(workflow, "ready")
    cdp.click("#ap-bill-filters button[type=submit]")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '1 bill'")
    cdp.click("#ap-bill-filter-clear")
    cdp.wait("document.querySelector('#ap-result-count').textContent === '2 bills'")
    cdp.change("#ap-filters [name=vendor]", "2")
    extracted = '#ap-kpis [data-metric=extracted]'
    cdp.wait(f"document.querySelector('{extracted} strong')?.textContent === '1'")
    cdp.click(extracted)
    cdp.wait("document.querySelector('#ap-result-count').textContent === '1 bill'")
    assert cdp.evaluate(f"document.querySelector('{workflow}').value") == "extracted"
    assert cdp.evaluate("document.querySelector('#ap-rows').textContent.includes('INV-006')")
    assert cdp.evaluate("document.querySelector('#ap-chips').textContent.includes('Extracted')")
    cdp.wait("document.querySelector('.ap-report-status-legend [aria-pressed=true]')?.textContent.startsWith('Extracted')")
    print("Chromium: Ready to Export and Extracted KPIs synchronize the bill filter, results, charts, and chips. Ready toggles off.")


def check_export_workflow(cdp, base, cookie):
    cdp.call("Network.setCookie", url=base, name=cookie.name, value=cookie.value)
    cdp.call("Page.navigate", url=base + "/dashboard/index.php?currency=USD&vendor=1&gl=1&from=2025-05-04&to=2025-05-04")
    cdp.wait("document.querySelector('#ap-kpis .ap-kpi:nth-child(3) strong')?.textContent === '1'")
    assert cdp.evaluate("document.querySelector('#ap-rows .ap-badge').textContent") == "Ready to export"
    cdp.click("nav [data-export-link]")
    cdp.wait("location.pathname === '/export/index.php' && location.search.includes('vendor=1')")
    cdp.wait("document.querySelector('[data-queue-bills] button') !== null")
    assert cdp.evaluate("document.querySelector('[data-queue-status]').textContent") == "1 ready bill"
    cdp.click('[data-queue-bills] button')
    cdp.wait("document.querySelector('[data-preview-json]')?.value.includes('INV-001')")
    assert cdp.evaluate("document.querySelector('[data-preview-details]').textContent.includes('Apex Office')")
    assert cdp.evaluate("document.querySelector('[data-preview-details]').textContent.includes('6200')")
    cdp.call("Browser.grantPermissions", origin=base, permissions=["clipboardReadWrite", "clipboardSanitizedWrite"])
    cdp.call("Page.bringToFront")
    cdp.evaluate("""(() => {
      const nativeWrite = navigator.clipboard.writeText.bind(navigator.clipboard);
      navigator.clipboard.writeText = value => {
        window.copiedPreviewText = value;
        return nativeWrite(value);
      };
    })()""")
    x, y = cdp.evaluate("""(() => {
      const button = document.querySelector('[data-preview-export]');
      button.scrollIntoView({ block: 'center' });
      const rect = button.getBoundingClientRect();
      return [rect.x + rect.width / 2, rect.y + rect.height / 2];
    })()""")
    for mouse_event in ("mousePressed", "mouseReleased"):
        cdp.call("Input.dispatchMouseEvent", type=mouse_event, x=x, y=y, button="left", clickCount=1)
    cdp.wait("""document.querySelector('[data-export-toast-text]').textContent === 'Export JSON copied to clipboard.'
      || document.querySelector('[data-preview-status]').dataset.error === 'true'""")
    assert cdp.evaluate("document.querySelector('[data-export-toast-text]').textContent") == "Export JSON copied to clipboard.", (
        cdp.evaluate("document.querySelector('[data-preview-status]').textContent")
    )
    result = cdp.call("Runtime.evaluate", expression="navigator.clipboard.readText()", awaitPromise=True, returnByValue=True)
    preview_text = cdp.evaluate("document.querySelector('[data-preview-json]').value")
    assert cdp.evaluate("window.copiedPreviewText") == preview_text
    assert result["result"]["value"].replace("\r\n", "\n") == preview_text
    copied = json.loads(result["result"]["value"])
    assert copied["referenceNumber"] == "ref-arc" and "term" not in copied
    assert [line["txnAmount"] for line in copied["lines"]] == ["20.00", "20.00", "60.00"]
    assert not any(f'"{key}"' in preview_text for key in (
        "taxEntries", "purchasingTaxDetail", "txnTaxAmount", "taxSolution", "isTaxInclusive"
    ))
    copied_line = copied["lines"][2]
    assert copied_line["txnAmount"] == "60.00"
    assert "dimensions" not in copied_line
    cdp.evaluate("""Object.defineProperty(navigator, 'clipboard', {value: {
      writeText: () => Promise.reject(new Error('Clipboard blocked'))
    }}); true""")
    cdp.click("[data-preview-export]")
    cdp.wait("document.querySelector('[data-preview-status]').textContent.includes('selected for manual copying')")
    assert cdp.evaluate("""(() => {
      const json = document.querySelector('[data-preview-json]');
      return json.selectionStart === 0 && json.selectionEnd === json.value.length;
    })()""")
    assert len(cdp.requests(base + "/api/index.php/export/invoices/1/intacct-preview")) >= 1
    cdp.click('[data-preview-close]')
    assert cdp.evaluate("document.querySelector('[data-preview-content]').hidden")
    assert cdp.evaluate("document.querySelector('[data-queue-bills] button') !== null")
    cdp.click('#ap-vendors-tab')
    assert cdp.evaluate("!document.querySelector('#ap-vendors-panel').hidden")
    cdp.click('#ap-bills-tab')
    assert cdp.evaluate("!document.querySelector('#ap-bills-panel').hidden")
    cdp.click("nav [data-dashboard-link]")
    cdp.wait("document.querySelector('#ap-dashboard') !== null")
    cdp.call("Page.navigate", url=base + "/dashboard/index.php?vendor=2")
    cdp.wait("document.querySelector('[aria-label=\"View details for INV-004\"]') !== null")
    cdp.click('[aria-label="View details for INV-004"]')
    cdp.wait("document.querySelector('#ap-detail a[href*=\"invoice=4\"]') !== null")
    cdp.click('#ap-detail a[href*="invoice=4"]')
    cdp.wait("!document.querySelector('[data-preview-content]').hidden")
    assert cdp.evaluate("document.querySelector('[data-preview-export]').hidden")
    assert cdp.evaluate("document.querySelector('[data-preview-json]').value") == ""
    assert cdp.evaluate("document.querySelector('[data-preview-details]').textContent.includes('unresolved')")
    assert cdp.evaluate("!document.querySelector('[data-queue-bills] [data-invoice-id=\"4\"]')")
    print("Chromium: Dashboard and Export navigation, AP Bill preview, clipboard copy and unresolved mappings passed.")


def check_ready_http(base, cookie):
    jar = CookieJar()
    jar.set_cookie(cookie)
    admin = build_opener(HTTPCookieProcessor(jar))
    for filters, expected in [
        ("currency=USD&vendor=1&gl=1&from=2025-05-04&to=2025-05-04", [1]),
        ("currency=USD&vendor=2", []),
        ("currency=USD&vendor=1&status=DRAFT", []),
    ]:
        scope = "/api/index.php/export/dashboard?" + filters
        code, report = request(admin, base, scope)
        assert code == 200
        code, ready = request(admin, base, scope + "&section=invoices&ready_only=1")
        assert code == 200 and ready["total"] == int(report["summary"]["READY_COUNT"]) == len(expected)
        assert [int(bill["INVOICE_ID"]) for bill in ready["invoices"]] == expected
    path = "/api/index.php/export/invoices/1"
    code, preview = request(admin, base, path + "/intacct-preview")
    assert code == 200 and preview["ready"] and preview["payload"]["vendor"] == {"id": "V-1"}
    code, details = request(admin, base, path)
    assert code == 200 and details["invoice"]["STATUS"] == "APPROVED" and details["invoice"]["EXPORTED_AT"] is None
    print("AP ready queue and Dashboard counts match for equivalent filters. Preview leaves the approved record unchanged.")


def main():
    with ExitStack() as stack:
        temporary = Path(stack.enter_context(tempfile.TemporaryDirectory(prefix="intelliflow-ap-")))
        for name in ("app", "openapi", "public", "vendor"):
            shutil.copytree(ROOT / name, temporary / name)
        shutil.copyfile(ROOT / "app/export/tests/master_data_browser_fixture.php",
                        temporary / "app/master_data/services/IntacctMasterDataService.php")
        (temporary / "storage").mkdir()
        (temporary / "app/bootstrap.php").write_text(
            "<?php require_once __DIR__ . '/export/tests/ap_fixture.php';", encoding="utf8")
        with socket.socket() as listener:
            listener.bind(("127.0.0.1", 0))
            port = listener.getsockname()[1]
        base = f"http://127.0.0.1:{port}"
        log = stack.enter_context(open(temporary / "php.log", "w+", encoding="utf8"))
        server = subprocess.Popen(
            [PHP, "-d", f"session.save_path={temporary}", "-S", f"127.0.0.1:{port}", "-t", "public"],
            cwd=temporary, env={**os.environ, "APP_BASE_PATH": "",
                                "INTELLIFLOW_TEST_MODIFIED_APPROVAL_COLUMNS": "1"}, stdout=log, stderr=log)
        stack.callback(stop, server)
        for _ in range(50):
            try:
                with socket.create_connection(("127.0.0.1", port), timeout=1):
                    break
            except OSError:
                time.sleep(.1)
        else:
            log.seek(0)
            raise RuntimeError(log.read())
        cookie = check_http(base)
        cdp = start_browser(stack, temporary / "chrome")
        check_browser(cdp, base, cookie)
        check_report_state(cdp, base)
        check_swagger(cdp, base)
        # Exercise ready, approved but ineligible, and extracted bills in the isolated fixture.
        with (temporary / "app/bootstrap.php").open("a", encoding="utf8") as bootstrap:
            bootstrap.write("\nintelliFlowDatabase()->execute(\"UPDATE INVOICE_ITEMS SET TAX_CODE = 'SALES_TAX' WHERE INVOICE_ID = 1\");")
            bootstrap.write("\nintelliFlowDatabase()->execute(\"UPDATE INVOICE_ITEMS SET PROJECT_CODE = 'TRAINING' WHERE INVOICE_ID = 1 AND LINE_NUMBER = 3\");")
            bootstrap.write("\nintelliFlowDatabase()->execute(\"UPDATE INVOICES SET STATUS = 'APPROVED' WHERE INVOICE_ID = 5\");")
            bootstrap.write("\nintelliFlowDatabase()->execute(\"UPDATE INVOICES SET STATUS = 'APPROVED' WHERE INVOICE_ID = 4\");")
            bootstrap.write("\nintelliFlowDatabase()->execute(\"INSERT INTO INVOICE_ITEMS (INVOICE_ID, LINE_NUMBER, DESCRIPTION, QUANTITY, UNIT_PRICE, LINE_AMOUNT, GL_ACCOUNT_ID) VALUES (4, 1, 'Manual test line', 1, 35, 35, 1)\");")
            bootstrap.write("\nintelliFlowDatabase()->execute(\"UPDATE INVOICES SET STATUS = 'EXTRACTED' WHERE INVOICE_ID = 6\");")
        check_ready_http(base, cookie)
        check_bill_workflow(cdp, base)
        check_export_workflow(cdp, base, cookie)


if __name__ == "__main__":
    main()
