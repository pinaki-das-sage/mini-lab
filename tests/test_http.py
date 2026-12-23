#!/usr/bin/env python3
# Purpose: Exercises Smarty pages, sessions, API authorization, and user CRUD against an isolated SQLite stand-in.
# @author    Pinaki Das <pinaki.das@sage.com>
# @copyright 2026 Sage Intacct Corporation, All Rights Reserved

from contextlib import closing
import http.cookiejar
import json
import os
from pathlib import Path
import re
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('PHP_BIN', 'php')


def request(opener, base, path, method='GET', body=None, csrf=None):
    headers = {}
    data = None
    if body is not None:
        data = body if isinstance(body, bytes) else json.dumps(body).encode()
        headers['Content-Type'] = 'application/json'
    if csrf is not None:
        headers['X-CSRF-Token'] = csrf
    req = urllib.request.Request(base + path, data=data, headers=headers, method=method)
    try:
        response = opener.open(req, timeout=5)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        raw = response.read().decode()
        content_type = response.headers.get('Content-Type', '')
        return response.status, json.loads(raw) if 'application/json' in content_type else raw


def main():
    if not (ROOT / 'vendor/autoload.php').exists():
        raise SystemExit('Run composer install before the HTTP tests.')
    with tempfile.TemporaryDirectory(prefix='intelliflow-http-') as directory:
        temp = Path(directory)
        shutil.copytree(ROOT / 'app', temp / 'app')
        shutil.copytree(ROOT / 'openapi', temp / 'openapi')
        shutil.copytree(ROOT / 'public', temp / 'public')
        shutil.copy2(ROOT / 'tests/support/sqlite_bootstrap.php', temp / 'app/bootstrap.php')
        shutil.copy2(ROOT / 'tests/support/intacct_http_stub.php', temp / 'app/master_data/api/IntacctClient.php')
        shutil.copytree(ROOT / 'vendor', temp / 'vendor')
        (temp / 'storage').mkdir()
        (temp / 'public/mini').mkdir()
        shutil.copytree(temp / 'app', temp / 'public/mini/app')
        shutil.copytree(temp / 'openapi', temp / 'public/mini/openapi')
        shutil.copytree(temp / 'vendor', temp / 'public/mini/vendor')
        shutil.copytree(
            temp / 'public',
            temp / 'public/mini/public',
            ignore=shutil.ignore_patterns('mini'),
        )
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            port = sock.getsockname()[1]
        base = f'http://127.0.0.1:{port}'
        env = os.environ.copy()
        env['INTELLIFLOW_TEST_SQLITE'] = str(temp / 'test.sqlite')
        env['APP_BASE_PATH'] = ''
        server = subprocess.Popen([PHP, '-S', f'127.0.0.1:{port}', '-t', str(temp / 'public')], env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        admin = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        graduate = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        browser = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        mounted = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        try:
            for attempt in range(50):
                try:
                    status, page = request(admin, base, '/login/index.php')
                    break
                except urllib.error.URLError:
                    if server.poll() is not None:
                        raise RuntimeError('PHP server exited before starting.')
                    time.sleep(.1)
            else:
                raise RuntimeError('PHP server did not start.')
            assert status == 200 and '<h1>Sign in</h1>' in page and '/assets/css/app.css' in page
            status, swagger_page = request(admin, base, '/swagger.html')
            assert status == 200 and 'IntelliFlow Hub API Documentation' in swagger_page
            assert 'swagger-ui-bundle.js' in swagger_page and 'requestInterceptor' in swagger_page
            assert 'swagger-ui-dist@5.17.14/swagger-ui.css' in swagger_page
            assert 'swagger-ui-dist@5.17.14/swagger-ui-bundle.js' in swagger_page
            assert 'sha384-wxLW6kwyHktdDGr6Pv1zgm/VGJh99lfUbzSn6HNHBENZlCN7W602k9VkGdxuFvPn' in swagger_page
            assert 'sha384-wmyclcVGX/WhUkdkATwhaK1X1JtiNrr2EoYJ+diV3vj4v6OC5yCeSu+yW13SYJep' in swagger_page
            assert swagger_page.count('crossorigin="anonymous"') == 2
            assert 'responseInterceptor' in swagger_page and 'OpenAPI specification' in swagger_page
            assert 'credentials: \'same-origin\'' in swagger_page and 'X-CSRF-Token' in swagger_page
            assert 'withCredentials: true' in swagger_page
            assert 'localhost' not in swagger_page and 'bearer' not in swagger_page.lower()
            interceptor_match = re.search(r'async function requestInterceptor\(request\) \{[\s\S]*?\n      \}', swagger_page)
            assert interceptor_match is not None
            interceptor_source = interceptor_match.group(0)
            assert "const method = (request.method || 'GET').toUpperCase();" in interceptor_source
            assert "if (method === 'POST' && isMasterDataPost)" in interceptor_source
            assert 'request.headers = request.headers || {};' in interceptor_source
            assert 'return request;' in interceptor_source
            node = shutil.which('node')
            if node:
                node_test = r"""
const assert = require('node:assert/strict');
const vm = require('node:vm');
const interceptorSource = process.argv[1];
let csrfCalls = 0;
const context = {
  URL,
  window: { location: { href: 'https://example.test/users/vaa/mini-lab/public/swagger.html' } },
  csrfToken: async () => { csrfCalls += 1; return 'test-csrf-token'; }
};
vm.runInNewContext(`${interceptorSource}\nglobalThis.interceptor = requestInterceptor;`, context);
(async () => {
  const specificationRequest = { url: 'https://example.test/users/vaa/mini-lab/public/openapi/index.php/openapi.yaml' };
  assert.equal(await context.interceptor(specificationRequest), specificationRequest);
  assert.equal(specificationRequest.credentials, 'same-origin');
  assert.equal(csrfCalls, 0);

  const getRequest = { method: 'GET', url: 'https://example.test/users/vaa/mini-lab/public/api/index.php/master_data/vendors' };
  await context.interceptor(getRequest);
  assert.equal(csrfCalls, 0);
  assert.equal(getRequest.headers, undefined);

  const specificationPost = { method: 'POST', url: 'https://example.test/users/vaa/mini-lab/public/openapi/index.php/openapi.yaml' };
  await context.interceptor(specificationPost);
  assert.equal(csrfCalls, 0);

  const masterDataPost = { method: 'POST', url: 'https://example.test/users/vaa/mini-lab/public/api/index.php/master_data/vendors', headers: { Accept: 'application/json' } };
  await context.interceptor(masterDataPost);
  assert.equal(csrfCalls, 1);
  assert.equal(masterDataPost.headers.Accept, 'application/json');
  assert.equal(masterDataPost.headers['X-CSRF-Token'], 'test-csrf-token');

  for (const path of ['vendors/1/update', 'vendors/1/deactivate', 'gl_accounts', 'gl_accounts/1/update', 'gl_accounts/1/deactivate']) {
    const removedPost = { method: 'POST', url: 'https://example.test/users/vaa/mini-lab/public/api/index.php/master_data/' + path };
    await context.interceptor(removedPost);
    assert.equal(removedPost.headers, undefined);
    assert.equal(csrfCalls, 1);
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
"""
                subprocess.run([node, '-e', node_test, interceptor_source], check=True, capture_output=True, text=True)
            assert request(admin, base, '/openapi/index.php/export/ap.yaml')[0] == 401
            spec_admin = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            assert request(spec_admin, base, '/api/index.php/session', 'POST',
                           {'username': 'admin', 'password': 'admin'})[0] == 200
            status, openapi = request(spec_admin, base, '/openapi/index.php/openapi.yaml')
            assert status == 200 and '/api/index.php' in openapi
            assert 'master_data/master-data.yaml' in openapi
            assert re.findall(r'^  (/master_data/[^:\r\n]+):\r?$', openapi, re.MULTILINE) == [
                '/master_data/vendors',
                '/master_data/vendors/payment_terms',
                '/master_data/vendors/{vendorId}',
                '/master_data/vendors/{vendorId}/sync',
                '/master_data/gl_accounts',
                '/master_data/gl_accounts/{glAccountId}',
            ]
            status, master_data_spec = request(spec_admin, base, '/openapi/index.php/master_data/master-data.yaml')
            assert status == 200 and 'Swagger Test Vendor' in master_data_spec
            assert re.findall(r'^    operationId: (\w+)\r?$', master_data_spec, re.MULTILINE) == [
                'listVendors', 'createVendor', 'listVendorPaymentTerms', 'getVendor', 'syncVendor',
                'listGLAccounts', 'getGLAccount',
            ]
            assert len(re.findall(r'^  post:\r?$', master_data_spec, re.MULTILINE)) == 2
            for document in [
                'common/errors.yaml',
                'common/security.yaml',
                'common/starter-api.yaml',
                'ingestion/upload.yaml',
                'ingestion/extraction.yaml',
                'approvals/approvals.yaml',
                'export/dashboards.yaml',
                'export/intacct-preview.yaml',
            ]:
                status, document_body = request(spec_admin, base, '/openapi/index.php/' + document)
                assert status == 200 and document_body
            status, _ = request(spec_admin, base, '/openapi/index.php/.env')
            assert status == 404
            status, _ = request(spec_admin, base, '/openapi/index.php/openapi.yaml', 'POST')
            assert status == 405
            status, mounted_page = request(mounted, base, '/mini/public/login/index.php')
            assert status == 200 and '/mini/public/assets/css/app.css' in mounted_page
            status, mounted_login = request(mounted, base, '/mini/public/api/index.php/session', 'POST', {'username': 'admin', 'password': 'admin'})
            assert status == 200 and mounted_login['user']['role'] == 'admin'
            status, _ = request(mounted, base, '/mini/public/api/index.php/users')
            assert status == 200
            mounted_export_path = '/mini/public/export/index.php'
            status, mounted_export = request(mounted, base, mounted_export_path)
            assert status == 200 and '/mini/public/assets/export/ap/dashboard.js' in mounted_export
            assert 'data-api="/mini/public/api/index.php/export"' in mounted_export
            assert 'API documentation' not in mounted_export and '/docs/index.php' not in mounted_export
            for filename in ('ap/dashboard.js', 'ap/dashboard.css', 'ap/charts/manager.js', 'chart-loader.js'):
                status, asset = request(mounted, base, '/mini/public/assets/export/' + filename)
                assert status == 200 and asset, filename
            docs = '/docs/index.php'
            specs = docs + '/spec/'
            status, mounted_docs = request(mounted, base, '/mini/public' + docs)
            assert status == 200 and '/mini/public/assets/js/swagger.js' in mounted_docs
            status, mounted_spec = request(mounted, base, '/mini/public' + specs + 'openapi.yaml')
            assert status == 200 and 'url: /mini/public/api/index.php' in mounted_spec
            assert request(mounted, base, mounted_export_path + '?view=api-docs')[0] == 404
            assert request(mounted, base, mounted_export_path + '/spec/export/openapi.yaml')[0] == 404
            assert request(admin, base, specs + 'openapi.yaml')[0] == 401
            assert '<h1>Sign in</h1>' in request(admin, base, docs)[1]
            status, login_page = request(browser, base, '/login/index.php')
            login_token = re.search(r'name="csrf" value="([a-f0-9]+)"', login_page).group(1)
            body = urllib.parse.urlencode({'username': 'admin', 'password': 'admin', 'csrf': login_token}).encode()
            with browser.open(urllib.request.Request(base + '/login/index.php', data=body, method='POST')) as response:
                dashboard = response.read().decode()
                assert response.status == 200 and 'Invoice processing' in dashboard and 'Administrator' in dashboard
            logout_token = re.search(r'name="csrf" value="([a-f0-9]+)"', dashboard).group(1)
            body = urllib.parse.urlencode({'csrf': logout_token}).encode()
            with browser.open(urllib.request.Request(base + '/logout/index.php', data=body, method='POST')) as response:
                assert '<h1>Sign in</h1>' in response.read().decode()
            status, data = request(admin, base, '/api/index.php/users')
            assert status == 401, (status, data)
            status, data = request(admin, base, '/api/index.php/export/vendor-spend')
            assert status == 401 and 'error' in data
            status, data = request(admin, base, '/api/index.php/session', 'POST', {'username': 'admin', 'password': 'admin'})
            assert status == 200 and data['user']['role'] == 'admin' and data['user']['permissions'] == {}
            csrf = data['csrf_token']
            assert request(admin, base, specs + 'openapi.yaml', 'HEAD') == (200, '')
            assert request(admin, base, specs + 'openapi.yaml', 'POST')[0] == 405
            for path in ['unknown.yaml', 'export/%2e%2e/%2e%2e/%2e%2e/.env', 'common/../../index.php']:
                assert request(admin, base, specs + path)[0] == 404
            with closing(sqlite3.connect(temp / 'test.sqlite')) as db, db:
                db.executescript('''
                    CREATE TABLE INVOICES (VENDOR_ID INTEGER NOT NULL, CURRENCY_CODE TEXT NOT NULL, TOTAL_AMOUNT NUMERIC NOT NULL, STATUS TEXT NOT NULL);
                    INSERT INTO VENDORS (VENDOR_ID, VENDOR_CODE, VENDOR_NAME)
                    VALUES (2, 'ZZZ-SPEND-002', 'Same name'), (3, 'ZZZ-SPEND-003', 'Same name'), (4, 'ZZZ-SPEND-004', 'No invoices');
                    UPDATE VENDORS SET INTACCT_VENDOR_ID = 'V-1' WHERE VENDOR_ID = 2;
                    INSERT INTO INVOICES VALUES
                      (2, 'USD', 10.25, 'APPROVED'), (2, 'USD', 5.50, 'DRAFT'),
                      (2, 'EUR', 1000, 'APPROVED'), (3, 'USD', 7, 'REJECTED');
                ''')
            status, data = request(admin, base, '/api/index.php/export/vendor-spend')
            assert status == 200 and data == {'currency': 'USD', 'vendors': [
                {'vendorId': '2', 'vendor': 'Same name', 'amount': 15.75},
                {'vendorId': '3', 'vendor': 'Same name', 'amount': 7},
            ]}, (status, data)
            status, data = request(admin, base, '/api/index.php/export/vendor-spend?status=APPROVED')
            assert status == 200 and data['vendors'] == [{'vendorId': '2', 'vendor': 'Same name', 'amount': 10.25}]
            status, data = request(admin, base, '/api/index.php/export/vendor-spend?status=PENDING_APPROVAL')
            assert status == 200 and data['vendors'] == []
            status, _ = request(admin, base, '/api/index.php/export/vendor-spend?status=INVALID')
            assert status == 422
            status, _ = request(admin, base, '/api/index.php/export/vendor-spend?status[]=APPROVED')
            assert status == 422
            status, _ = request(admin, base, '/api/index.php/export/vendor-spend', 'POST')
            assert status == 405
            status, page = request(admin, base, '/export/index.php')
            assert status == 200 and 'Finance overview' in page and 'Primary navigation' in page
            assert '/assets/export/ap/dashboard.js' in page and 'Recent bills' in page
            assert 'id="ap-engine"' in page and 'PENDING_APPROVAL' in page
            assert 'id="ap-vendor-source"' in page
            vendor_source_api = '/api/index.php/export/dashboard/vendors'
            status, catalog = request(admin, base, vendor_source_api)
            assert status == 200 and catalog['vendors'] == [
                {'vendorId': '2', 'code': 'APEX-REMOTE', 'name': 'Apex Office Intacct'},
                {'vendorId': None, 'code': 'REMOTE-ONLY', 'name': 'Remote Only Vendor'},
                {'vendorId': '1', 'code': 'vend-001', 'name': 'Seed Vendor Match'},
            ]
            status, home = request(admin, base, '/index.php')
            assert status == 200
            assert 'href="/export/index.php">Open Dashboard</a>' in home
            assert 'href="/export/index.php?view=export">Open Export</a>' in home
            status, export = request(admin, base, '/export/index.php?view=export')
            assert status == 200 and '<h1 id="export-title">Export</h1>' in export
            assert '/assets/export/ap/workflow.js' in export
            status, mounted_export = request(mounted, base, '/mini/public/export/index.php?view=export')
            assert status == 200 and 'data-api="/mini/public/api/index.php/export"' in mounted_export
            for view in ['ap', 'overview', 'chartjs']:
                status, detail_page = request(admin, base, '/export/index.php?view=' + view)
                assert status == 200 and detail_page == page
            for view in ['studio', 'echarts']:
                status, detail_page = request(admin, base, '/export/index.php?view=' + view)
                assert status == 200 and detail_page == page
            for query in ['view=unknown', 'view[]=echarts']:
                status, _ = request(admin, base, '/export/index.php?' + query)
                assert status == 404
            status, session = request(admin, base, '/api/index.php/session')
            assert status == 200 and session['csrf_token'] == csrf
            status, master_data_page = request(admin, base, '/master_data/index.php')
            assert status == 200
            assert 'Manage vendor and GL-account master data used throughout IntelliFlow Hub.' in master_data_page
            assert 'role="tab"' in master_data_page and 'Vendors' in master_data_page and 'GL Accounts' in master_data_page
            assert 'Vendor Code' in master_data_page and 'Account ID' in master_data_page
            script_path = re.search(r'src="([^"]+/master_data/master_data\.js\?v=[^"]+)"', master_data_page).group(1)
            assert 'id="vendor-create"' in master_data_page
            assert 'id="vendor-pagination"' in master_data_page and 'aria-label="Vendor pages"' in master_data_page
            assert 'id="gl-pagination"' in master_data_page and 'aria-label="GL account pages"' in master_data_page
            assert 'id="record-dialog" class="record-dialog" aria-labelledby="record-dialog-title"' in master_data_page
            assert '<dialog id="vendor-editor"' in master_data_page
            assert all(marker not in master_data_page for marker in ('gl-create', 'gl-editor', 'gl-form', 'tax_id'))
            status, master_data_js = request(admin, base, script_path)
            assert status == 200
            assert "const app = document.getElementById('master-data-app')" in master_data_js
            assert not re.search(r"'(vendor-edit|vendor-deactivate|gl-edit|gl-deactivate|gl-create)'", master_data_js)
            status, data = request(admin, base, '/api/index.php/master_data/vendors')
            assert status == 200 and data['success'] is True
            assert data['data'][0]['code'] == 'VEND-001' and data['data'][0]['source'] == 'oracle'
            assert data['data'][0]['email_address'] is None and data['data'][0]['phone_number'] is None
            assert all('tax_id' not in vendor for vendor in data['data'])
            status, data = request(admin, base, '/api/index.php/master_data/vendors/1')
            assert status == 200 and data['data']['name'] == 'Seed Vendor 01'
            assert data['data']['email_address'] is None and data['data']['phone_number'] is None
            assert 'tax_id' not in data['data']
            status, data = request(admin, base, '/api/index.php/master_data/vendors/999')
            assert status == 404
            status, data = request(admin, base, '/api/index.php/master_data/gl_accounts')
            assert status == 200 and data['data'][0]['number'] == 'GL-0001'
            status, data = request(admin, base, '/api/index.php/master_data/gl_accounts/1')
            assert status == 200 and data['data']['active'] is True
            existing_gl = data
            status, data = request(admin, base, '/api/index.php/master_data/gl_accounts?search=expense&active=Y')
            assert status == 200 and [account['number'] for account in data['data']] == ['GL-0001']
            status, data = request(admin, base, '/api/index.php/master_data/gl_accounts?search=expense&active=N')
            assert status == 200 and data['data'] == []
            status, _ = request(admin, base, '/api/index.php/master_data/gl_accounts?active=INVALID')
            assert status == 422
            status, _ = request(admin, base, '/api/index.php/master_data/gl_accounts/999')
            assert status == 404
            for collection in ('vendors', 'gl_accounts'):
                for term, expected in [('a' * 100, 200), ('a' * 101, 422), ('é' * 100, 200), ('é' * 101, 422)]:
                    query = urllib.parse.urlencode({'search': term})
                    status, _ = request(admin, base, f'/api/index.php/master_data/{collection}?{query}')
                    assert status == expected, (collection, term, status)
                for suffix in ('abc', '1/unknown'):
                    status, _ = request(admin, base, f'/api/index.php/master_data/{collection}/{suffix}')
                    assert status == (422 if collection == 'vendors' and suffix == 'abc' else 404)
                for method, suffix in (('PUT', '1'), ('DELETE', '1'), ('PATCH', '1')):
                    status, _ = request(admin, base, f'/api/index.php/master_data/{collection}/{suffix}', method, csrf=csrf)
                    assert status == 405
            status, _ = request(admin, base, '/api/index.php/master_data/vendors', 'POST',
                                {'vendor_code': 'Z-UNICODE-V', 'vendor_name': 'Café Vendor'}, csrf)
            assert status == 201
            query = urllib.parse.urlencode({'search': 'Café', 'status': 'ACTIVE'})
            status, data = request(admin, base, f'/api/index.php/master_data/vendors?{query}')
            assert status == 200 and [record['name'] for record in data['data']] == ['Café Vendor']
            vendor_input = {
                'vendor_code': 'VEND-TEST-1',
                'vendor_name': 'Test Vendor',
                'legal_name': 'Test Vendor LLC',
                'email_address': 'ap@example.test',
                'phone_number': '555-0101',
                'tax_id': 'SECRET-TAX-ID',
                'payment_term_code': 'NET30',
                'currency_code': 'usd',
            }
            status, data = request(admin, base, '/api/index.php/master_data/vendors', 'POST', vendor_input, csrf)
            assert status == 201 and data['data']['code'] == 'VEND-TEST-1'
            assert data['data']['email_address'] == 'ap@example.test'
            assert data['data']['phone_number'] == '555-0101' and 'tax_id' not in data['data']
            vendor_id = data['data']['id']
            status, data = request(admin, base, '/api/index.php/master_data/vendors')
            created_vendor = next(vendor for vendor in data['data'] if vendor['id'] == vendor_id)
            assert created_vendor['email_address'] == 'ap@example.test' and 'tax_id' not in created_vendor
            status, data = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}')
            assert data['data']['email_address'] == 'ap@example.test'
            assert data['data']['phone_number'] == '555-0101' and 'tax_id' not in data['data']
            status, _ = request(admin, base, '/api/index.php/master_data/vendors', 'POST', vendor_input, csrf)
            assert status == 409
            status, _ = request(admin, base, '/api/index.php/master_data/vendors', 'POST', {'vendor_code': 'BAD', 'vendor_name': 'Bad', 'currency_code': 'US'}, csrf)
            assert status == 422
            status, _ = request(admin, base, '/api/index.php/master_data/vendors', 'POST', {'vendor_code': 'MISSING-NAME'}, csrf)
            assert status == 422
            status, _ = request(admin, base, '/api/index.php/master_data/vendors', 'POST', {'vendor_code': 'UNKNOWN', 'vendor_name': 'Unknown', 'extra': 'no'}, csrf)
            assert status == 422
            status, _ = request(admin, base, '/api/index.php/master_data/vendors', 'POST', b'{"vendor_code":', csrf)
            assert status == 400
            status, _ = request(admin, base, '/api/index.php/master_data/vendors', 'POST', {'vendor_code': 'PROTECTED', 'vendor_name': 'Bad', 'vendor_id': 3}, csrf)
            assert status == 422
            removed_routes = {
                f'/vendors/{vendor_id}/update': {'vendor_name': 'Must not change'},
                f'/vendors/{vendor_id}/deactivate': {},
                '/gl_accounts/1/update': {'account_name': 'Must not change'},
                '/gl_accounts/1/deactivate': {},
            }
            for route, body in removed_routes.items():
                status, data = request(admin, base, '/api/index.php/master_data' + route, 'POST', body, csrf)
                assert (status, data) == (404, {'error': 'Endpoint not found.'}), route
            gl_input = {'account_number': 'GL-0100', 'account_name': 'Must not be created',
                        'account_type': 'EXPENSE', 'is_active': 'Y'}
            status, data = request(admin, base, '/api/index.php/master_data/gl_accounts', 'POST', gl_input, csrf)
            assert (status, data) == (405, {'error': 'Method not allowed.'})
            status, data = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}')
            assert status == 200 and data['data']['code'] == created_vendor['code']
            assert data['data']['name'] == created_vendor['name']
            assert data['data']['email_address'] == created_vendor['email_address']
            status, data = request(admin, base, '/api/index.php/master_data/gl_accounts/1')
            assert (status, data) == (200, existing_gl)
            status, data = request(admin, base, '/api/index.php/master_data/gl_accounts?search=GL-0100')
            assert status == 200 and data['data'] == []
            status, _ = request(admin, base, '/api/index.php/master_data/vendors', 'POST', {'vendor_code': 'NO-CSRF', 'vendor_name': 'No CSRF'})
            assert status == 403
            anonymous = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            status, _ = request(anonymous, base, '/api/index.php/master_data/vendors', 'POST', {'vendor_code': 'NO-AUTH', 'vendor_name': 'No Auth'})
            assert status == 401
            for collection in ('vendors', 'gl_accounts'):
                for suffix in ('', '/1'):
                    status, data = request(anonymous, base, f'/api/index.php/master_data/{collection}{suffix}')
                    assert (status, data) == (401, {'error': 'Sign in first.'})
            status, page = request(admin, base, '/users/index.php')
            assert status == 200 and 'Object permissions' in page and 'Users' in page
            disabled = set(re.findall(r'data-object="([^"]+)" data-action="([^"]+)" disabled', page))
            assert disabled == {
                ('vendors', 'update'), ('vendors', 'delete'), ('gl_accounts', 'create'),
                ('gl_accounts', 'update'), ('gl_accounts', 'delete'),
            }
            payload = {
                'username': 'learner', 'display_name': 'Learner', 'password': 'testpass',
                'role': 'non-admin', 'active': True,
                'permissions': {
                    'vendors': {'read': True, 'update': True, 'delete': True},
                    'gl_accounts': {'read': True, 'create': True, 'update': True, 'delete': True},
                },
            }
            status, _ = request(admin, base, '/api/index.php/users', 'POST', payload)
            assert status == 403
            status, data = request(admin, base, '/api/index.php/users', 'POST', payload, csrf)
            assert status == 201 and data['user']['permissions']['vendors']['read'] is True and 'password' not in data['user']
            created_user = data['user']
            for object_key, action in disabled:
                assert created_user['permissions'][object_key][action] is False
            user_path = f"/api/index.php/users/{created_user['id']}"
            status, data = request(admin, base, '/api/index.php/users')
            assert status == 200 and created_user in data['users']
            assert request(admin, base, user_path) == (200, {'user': created_user})
            for path in ('/api/index.php/users', user_path, user_path + '/update', user_path + '/delete'):
                for method in ('PUT', 'DELETE'):
                    assert request(admin, base, path, method) == (405, {'error': 'Method not allowed.'})
            assert request(admin, base, user_path, 'POST', payload, csrf) == (405, {'error': 'Method not allowed.'})
            for action in ('update', 'delete'):
                assert request(admin, base, user_path + '/' + action) == (405, {'error': 'Method not allowed.'})
            status, data = request(graduate, base, '/api/index.php/session', 'POST', {'username': 'learner', 'password': 'testpass'})
            assert status == 200 and data['user']['role'] == 'non-admin'
            graduate_csrf = data['csrf_token']
            status, data = request(graduate, base, '/api/index.php/master_data/vendors')
            assert status == 200 and data['data'][0]['code'] == 'VEND-001'
            status, data = request(graduate, base, '/api/index.php/master_data/vendors/1')
            assert status == 200 and data['data']['code'] == 'VEND-001'
            status, data = request(graduate, base, '/api/index.php/master_data/gl_accounts')
            assert status == 200 and any(account['number'] == 'GL-0001' for account in data['data'])
            status, data = request(graduate, base, '/api/index.php/master_data/gl_accounts/1')
            assert status == 200 and data['data']['number'] == 'GL-0001'
            status, data = request(graduate, base, '/api/index.php/master_data/vendors?status=INVALID')
            assert status == 422
            status, data = request(graduate, base, '/api/index.php/master_data/vendors', 'POST', {'vendor_code': 'FORBIDDEN', 'vendor_name': 'Forbidden'}, graduate_csrf)
            assert (status, data) == (403, {'error': 'You do not have permission to create vendors.'})
            for method_path, expected in (
                ('gl_accounts', 405), ('vendors/1/update', 404), ('vendors/1/delete', 404),
                ('gl_accounts/1/update', 404), ('gl_accounts/1/delete', 404),
            ):
                status, _ = request(graduate, base, '/api/index.php/master_data/' + method_path, 'POST', {}, graduate_csrf)
                assert status == expected, method_path
            status, read_page = request(graduate, base, '/master_data/index.php')
            assert status == 200 and 'id="vendor-create"' not in read_page and 'id="vendor-editor"' not in read_page
            assert 'id="vendor-rows"' in read_page and 'id="gl-rows"' in read_page
            assert 'href="/master_data/index.php">Master Data</a>' in read_page
            status, _ = request(graduate, base, '/api/index.php/users')
            assert status == 403
            status, _ = request(graduate, base, '/api/index.php/export/vendor-spend')
            assert status == 403
            for path in ('/export/index.php', '/export/index.php?view=export'):
                assert request(graduate, base, path)[0] == 403
            status, page = request(graduate, base, docs)
            assert status == 200 and 'Master Data</option>' in page and 'Complete API</option>' not in page
            assert request(graduate, base, specs + 'master_data/master-data.yaml')[0] == 200
            assert request(graduate, base, specs + 'export/ap.yaml')[0] == 403
            assert request(graduate, base, '/openapi/index.php/export/ap.yaml')[0] == 403
            assert request(graduate, base, specs + 'common/starter-api.yaml')[0] == 403
            assert request(graduate, base, docs + '?spec=complete')[0] == 403
            payload.pop('password')
            payload['permissions']['vendors']['create'] = True
            status, data = request(admin, base, user_path + '/update', 'POST', payload, csrf)
            assert status == 200 and data['user']['permissions']['vendors']['create'] is True
            for object_key, action in disabled:
                assert data['user']['permissions'][object_key][action] is False
            status, full_access_page = request(graduate, base, '/master_data/index.php')
            assert status == 200 and 'id="vendor-create"' in full_access_page
            assert 'id="vendor-rows"' in full_access_page and 'id="gl-rows"' in full_access_page
            status, data = request(graduate, base, '/api/index.php/master_data/vendors', 'POST',
                                   {'vendor_code': 'CREATE-AND-READ', 'vendor_name': 'Create and Read'}, graduate_csrf)
            assert status == 201 and data['data']['code'] == 'CREATE-AND-READ'

            payload['permissions'] = {'vendors': {'create': True}, 'gl_accounts': {'create': True}}
            assert request(admin, base, user_path + '/update', 'POST', payload) == (403, {'error': 'Invalid CSRF token.'})
            status, _ = request(graduate, base, user_path + '/update', 'POST', payload, graduate_csrf)
            assert status == 403
            status, _ = request(admin, base, user_path + '/update', 'POST', payload, csrf)
            assert status == 200
            status, create_page = request(graduate, base, '/master_data/index.php')
            assert status == 200 and 'id="vendor-create"' in create_page and 'id="gl-create"' not in create_page
            assert 'id="vendor-editor"' in create_page and 'tax_id' not in create_page
            assert 'id="vendor-rows"' not in create_page and 'id="gl-rows"' not in create_page
            assert 'id="vendors-tab"' in create_page and 'id="gl-tab"' not in create_page
            status, data = request(graduate, base, '/api/index.php/master_data/vendors/payment_terms')
            assert status == 200 and data['data'] == [{'id': 'NET30', 'name': 'NET30'}]
            status, data = request(graduate, base, '/api/index.php/master_data/vendors', 'POST',
                                   {'vendor_code': 'CREATE-ONLY', 'vendor_name': 'Create Only', 'status': 'INACTIVE'}, graduate_csrf)
            assert status == 201 and data == {'success': True, 'message': 'Vendor created.'}
            for collection, label in (('vendors', 'vendors'), ('gl_accounts', 'GL accounts')):
                for suffix in ('', '/1'):
                    status, data = request(graduate, base, f'/api/index.php/master_data/{collection}{suffix}')
                    assert (status, data) == (403, {'error': f'You do not have permission to read {label}.'})
            status, _ = request(graduate, base, '/master_data/index.php?view=vendor&key=1')
            assert status == 403

            payload['permissions'] = {'gl_accounts': {'read': True}}
            status, _ = request(admin, base, user_path + '/update', 'POST', payload, csrf)
            assert status == 200
            status, gl_page = request(graduate, base, '/master_data/index.php')
            assert status == 200 and 'id="vendors-tab"' not in gl_page and 'id="vendor-create"' not in gl_page
            assert re.search(r'id="gl-tab"[^>]+aria-selected="true"', gl_page)
            status, _ = request(graduate, base, '/api/index.php/master_data/gl_accounts/1')
            assert status == 200
            status, _ = request(graduate, base, '/api/index.php/master_data/vendors/1')
            assert status == 403

            payload['permissions'] = {'exports': {'read': True}}
            status, _ = request(admin, base, user_path + '/update', 'POST', payload, csrf)
            assert status == 200
            status, data = request(graduate, base, '/api/index.php/export/vendor-spend')
            assert status == 200 and len(data['vendors']) == 2
            assert request(graduate, base, vendor_source_api)[0] == 403
            status, _ = request(graduate, base, '/export/index.php')
            assert status == 200
            assert request(graduate, base, docs + '?spec=export')[0] == 200
            assert request(graduate, base, specs + 'export/intacct-preview.yaml')[0] == 200
            assert request(graduate, base, specs + 'openapi.yaml')[0] == 403
            status, _ = request(graduate, base, '/users/index.php')
            assert status == 403

            payload['permissions'] = {'invoices': {'read': True}}
            status, data = request(admin, base, user_path + '/update', 'POST', payload, csrf)
            assert status == 200 and data['user']['permissions']['invoices']['read'] is True and 'vendors' not in data['user']['permissions']
            assert request(admin, base, user_path) == (200, data)
            status, _ = request(graduate, base, '/api/index.php/export/vendor-spend')
            assert status == 403
            status, data = request(graduate, base, '/api/index.php/session')
            assert status == 200 and data['user']['permissions']['invoices']['read'] is True
            status, home = request(graduate, base, '/index.php')
            assert status == 200 and 'href="/master_data/index.php"' not in home
            status, _ = request(graduate, base, '/master_data/index.php')
            assert status == 403
            status, _ = request(admin, base, '/api/index.php/users/1/delete', 'POST', csrf=csrf)
            assert status == 422
            assert request(admin, base, user_path + '/delete', 'POST') == (403, {'error': 'Invalid CSRF token.'})
            assert request(admin, base, user_path + '/delete', 'POST', csrf=csrf) == (200, {'message': 'User deleted.'})
            status, _ = request(admin, base, user_path)
            assert status == 404
            status, _ = request(graduate, base, '/api/index.php/session')
            assert status == 401
            status, _ = request(admin, base, '/api/index.php/session', 'DELETE', csrf=csrf)
            assert status == 200
            print('Smarty and HTTP session, authorization, and CRUD checks passed (SQLite stand-in; Oracle not exercised).')
        finally:
            server.terminate()
            try:
                server.wait(timeout=5)
            except subprocess.TimeoutExpired:
                server.kill()
                server.wait()


if __name__ == '__main__':
    main()
