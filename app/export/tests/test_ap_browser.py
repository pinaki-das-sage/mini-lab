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
    for username, opener in [("admin", admin), ("blocked", restricted)]:
        assert request(opener, base, api + "/session",
                       {"username": username, "password": "dashboard-test"})[0] == 200
    for path in ["dashboard", "dashboard/csv", "invoices/1"]:
        assert request(restricted, base, api + "/export/" + path)[0] == 403
    assert request(admin, base, api + "/export/dashboard?from=2025-05-05&to=2025-05-04")[0] == 422
    assert request(admin, base, api + "/export/invoices/999")[0] == 404
    code, report = request(admin, base, api + "/export/dashboard?gl=1")
    assert code == 200 and report["summary"]["TOTAL_VALUE"] == 110 and report["summary"]["LINE_VALUE"] == 40
    code, invoice = request(admin, base, api + "/export/invoices/1")
    assert code == 200 and len(invoice["items"]) == 3 and invoice["history"][0]["ACTION_TYPE"] == "APPROVED"
    code, csv = request(admin, base, api + "/export/dashboard/csv?status=PENDING_APPROVAL")
    assert code == 200 and "'=FORMULA" in csv
    print("AP permissions, report, invoice details and CSV HTTP checks passed.")
    return next(iter(jar))


def check_browser(cdp, base, cookie):
    cdp.call("Network.setCookie", url=base, name=cookie.name, value=cookie.value)
    # Both smaller reports also defer their CDN scripts.
    for view in ("overview", "echarts"):
        cdp.call("Page.navigate", url=f"{base}/export/index.php?view={view}")
        cdp.wait(f"document.querySelector('#export-config')?.dataset.view === '{view}' && "
                 "document.querySelector('#load-spend-charts')?.disabled === false")
        cdp.change("#chart-library", "chartjs")
        assert not cdp.requests(), cdp.requests()
    cdp.call("Page.navigate", url=base + "/export/index.php?view=ap")
    cdp.wait("document.querySelector('#ap-load-charts')?.disabled === false")
    assert cdp.evaluate("document.querySelectorAll('.ap-chart-placeholder').length") == 4
    cdp.change("#ap-engine", "d3")
    cdp.change("select[name=gl]", "1")
    cdp.wait("document.querySelector('#ap-result-count')?.textContent === '1 invoice'")
    cdp.change("#ap-engine", "echarts")
    assert not cdp.requests(), cdp.requests()
    print("Chromium Network: 0 chart-library requests on startup, selector changes or pre-load filtering.")

    row = cdp.evaluate("document.querySelector('#ap-rows').innerText")
    dashboard_requests = len(cdp.requests(base + "/api/index.php/export/dashboard?"))
    for index, (engine, url_fragment) in enumerate([
        ("echarts", "echarts@5.6.0"), ("chartjs", "chart.js@4.4.8"),
        ("d3", "d3@7.9.0"), ("apexcharts", "apexcharts/3.54.1"),
    ]):
        cdp.change("#ap-engine", engine)
        assert len(cdp.requests()) == index
        if index:
            assert cdp.evaluate("document.querySelectorAll('[data-chart-engine]').length") == 4
        cdp.click("#ap-load-charts")
        if index:
            assert cdp.evaluate(f"document.querySelectorAll('[data-chart-engine]:not([data-chart-engine={engine}])').length") == 4
        cdp.wait(f"document.querySelectorAll('[data-chart-engine={engine}]').length === 4")
        assert cdp.evaluate(f"document.querySelectorAll('[data-chart-engine]:not([data-chart-engine={engine}])').length") == 0
        assert len(cdp.requests()) == index + 1 and url_fragment in cdp.requests()[-1], cdp.requests()
        assert cdp.evaluate("document.querySelector('select[name=gl]').value") == "1"
        assert cdp.evaluate("document.querySelector('#ap-rows').innerText") == row
    assert len(cdp.requests(base + "/api/index.php/export/dashboard?")) == dashboard_requests

    cdp.change("#ap-engine", "echarts")
    cdp.click("#ap-load-charts")
    cdp.wait("document.querySelectorAll('[data-chart-engine=echarts]').length === 4")
    assert len(cdp.requests()) == 4, cdp.requests()
    cdp.click("#ap-rows button")
    cdp.wait("document.querySelector('#ap-detail-title').textContent === 'Invoice INV-001'")
    cdp.click("#ap-detail button")
    print("Chromium Network: one request per clicked engine and zero requests when reusing a cached engine.")
    for width in (390, 320):
        cdp.call("Emulation.setDeviceMetricsOverride", width=width, height=900, deviceScaleFactor=1, mobile=False)
        cdp.wait("document.documentElement.scrollWidth <= innerWidth + 1")

    cdp.call("Network.setBlockedURLs", urls=["*d3@7.9.0*"])
    cdp.call("Page.navigate", url=base + "/export/index.php?view=ap&test=blocked")
    cdp.wait("document.querySelector('#ap-load-charts')?.disabled === false")
    cdp.click("#ap-load-charts")
    cdp.wait("document.querySelectorAll('[data-chart-engine=echarts]').length === 4")
    cdp.change("#ap-engine", "d3")
    cdp.click("#ap-load-charts")
    cdp.wait("document.querySelector('#ap-chart-state').dataset.error === 'true'")
    assert cdp.evaluate("document.querySelectorAll('[data-chart-engine=echarts]').length") == 4
    assert len(cdp.requests()) == 6, cdp.requests()
    cdp.call("Network.setBlockedURLs", urls=[])
    cdp.click("#ap-load-charts")
    cdp.wait("document.querySelectorAll('[data-chart-engine=d3]').length === 4")
    assert len(cdp.requests()) == 7, cdp.requests()
    cdp.evaluate("""document.querySelector('[data-widget=vendor] [role=button]')
      .dispatchEvent(new MouseEvent('click', { bubbles: true }))""")
    cdp.wait("document.querySelector('select[name=vendor]').value === '1' && "
             "document.querySelector('#ap-result-count').textContent === '2 invoices'")
    print("Chromium: failed loads kept the active charts, and retry succeeded.")


def main():
    with ExitStack() as stack:
        temporary = Path(stack.enter_context(tempfile.TemporaryDirectory(prefix="intelliflow-ap-")))
        for name in ("app", "public", "vendor"):
            shutil.copytree(ROOT / name, temporary / name)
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
            cwd=temporary, env={**os.environ, "APP_BASE_PATH": ""}, stdout=log, stderr=log)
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
        check_browser(start_browser(stack, temporary / "chrome"), base, cookie)


if __name__ == "__main__":
    main()
