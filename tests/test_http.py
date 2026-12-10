#!/usr/bin/env python3
# Purpose: Exercises Smarty pages, sessions, API authorization, and user CRUD against an isolated SQLite stand-in.
# @author    Pinaki Das <pinaki.das@sage.com>
# @copyright 2026 Sage Intacct Corporation, All Rights Reserved

import http.cookiejar
import json
import os
from pathlib import Path
import re
import shutil
import socket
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
        shutil.copytree(ROOT / 'public', temp / 'public')
        shutil.copytree(ROOT / 'openapi', temp / 'openapi')
        shutil.copy2(ROOT / 'tests/support/sqlite_bootstrap.php', temp / 'app/bootstrap.php')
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
})().catch(error => { console.error(error); process.exitCode = 1; });
"""
                subprocess.run([node, '-e', node_test, interceptor_source], check=True, capture_output=True, text=True)
            status, openapi = request(admin, base, '/openapi/index.php/openapi.yaml')
            assert status == 200 and '/api/index.php' in openapi
            assert 'master_data/master-data.yaml' in openapi
            for operation_path in [
                '/master_data/vendors',
                '/master_data/vendors/{vendorId}',
                '/master_data/vendors/{vendorId}/update',
                '/master_data/vendors/{vendorId}/deactivate',
                '/master_data/gl_accounts',
                '/master_data/gl_accounts/{glAccountId}',
                '/master_data/gl_accounts/{glAccountId}/update',
                '/master_data/gl_accounts/{glAccountId}/deactivate',
            ]:
                assert operation_path in openapi
            status, master_data_spec = request(admin, base, '/openapi/index.php/master_data/master-data.yaml')
            assert status == 200 and 'Swagger Test Vendor' in master_data_spec
            assert 'Swagger Test Expense' in master_data_spec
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
                status, document_body = request(admin, base, '/openapi/index.php/' + document)
                assert status == 200 and document_body
            status, _ = request(admin, base, '/openapi/index.php/.env')
            assert status == 404
            status, _ = request(admin, base, '/openapi/index.php/openapi.yaml', 'POST')
            assert status == 405
            status, mounted_spec = request(mounted, base, '/mini/public/openapi/index.php/openapi.yaml')
            assert status == 200 and '/mini/public/api/index.php' in mounted_spec
            status, mounted_page = request(mounted, base, '/mini/public/login/index.php')
            assert status == 200 and '/mini/public/assets/css/app.css' in mounted_page
            status, mounted_login = request(mounted, base, '/mini/public/api/index.php/session', 'POST', {'username': 'admin', 'password': 'admin'})
            assert status == 200 and mounted_login['user']['role'] == 'admin'
            status, _ = request(mounted, base, '/mini/public/api/index.php/users')
            assert status == 200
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
            status, data = request(admin, base, '/api/index.php/session', 'POST', {'username': 'admin', 'password': 'admin'})
            assert status == 200 and data['user']['role'] == 'admin' and data['user']['permissions'] == {}
            csrf = data['csrf_token']
            status, session = request(admin, base, '/api/index.php/session')
            assert status == 200 and session['csrf_token'] == csrf
            status, master_data_page = request(admin, base, '/master_data/index.php')
            assert status == 200
            assert 'Manage vendor and GL-account master data used throughout IntelliFlow Hub.' in master_data_page
            assert 'role="tab"' in master_data_page and 'Vendors' in master_data_page and 'GL Accounts' in master_data_page
            assert 'Vendor Code' in master_data_page and 'Account Number' in master_data_page
            assert 'assets/master_data/master_data.js' in master_data_page
            assert 'data-vendors-create="true"' in master_data_page and 'data-gl-delete="true"' in master_data_page
            assert 'id="vendor-pagination"' in master_data_page and 'aria-label="Vendor pages"' in master_data_page
            assert 'id="gl-pagination"' in master_data_page and 'aria-label="GL account pages"' in master_data_page
            assert 'id="record-dialog" class="record-dialog" aria-labelledby="record-dialog-title"' in master_data_page
            assert '<dialog id="vendor-editor"' in master_data_page and '<dialog id="gl-editor"' in master_data_page
            status, master_data_js = request(admin, base, '/assets/master_data/master_data.js')
            assert status == 200
            assert "const app = document.getElementById('master-data-app')" in master_data_js
            status, data = request(admin, base, '/api/index.php/master_data/vendors')
            assert status == 200 and data['success'] is True
            assert data['data'][0]['code'] == 'VEND-001' and data['data'][0]['source'] == 'MOCK'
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
            for collection in ('vendors', 'gl_accounts'):
                for term, expected in [('a' * 100, 200), ('a' * 101, 422), ('é' * 100, 200), ('é' * 101, 422)]:
                    query = urllib.parse.urlencode({'search': term})
                    status, _ = request(admin, base, f'/api/index.php/master_data/{collection}?{query}')
                    assert status == expected, (collection, term, status)
                for suffix in ('abc', '1/unknown'):
                    status, _ = request(admin, base, f'/api/index.php/master_data/{collection}/{suffix}')
                    assert status == 404
                for method, suffix in (('PUT', '1'), ('DELETE', '1'), ('PATCH', '1/update')):
                    status, _ = request(admin, base, f'/api/index.php/master_data/{collection}/{suffix}', method, csrf=csrf)
                    assert status == 405
            status, _ = request(admin, base, '/api/index.php/master_data/vendors', 'POST',
                                {'vendor_code': 'Z-UNICODE-V', 'vendor_name': 'Café Vendor'}, csrf)
            assert status == 201
            status, _ = request(admin, base, '/api/index.php/master_data/gl_accounts', 'POST',
                                {'account_number': 'UNICODE-GL', 'account_name': 'Café Account', 'account_type': 'ASSET'}, csrf)
            assert status == 201
            query = urllib.parse.urlencode({'search': 'Café'})
            for collection, name in (('vendors', 'Café Vendor'), ('gl_accounts', 'Café Account')):
                status, data = request(admin, base, f'/api/index.php/master_data/{collection}?{query}')
                assert status == 200 and [record['name'] for record in data['data']] == [name]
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
            status, _ = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}/update', 'POST', {}, csrf)
            assert status == 422
            status, data = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}/update', 'POST', {'vendor_name': 'Updated Test Vendor', 'payment_term_code': 'NET45', 'email_address': 'updated@example.test', 'phone_number': '555-0202'}, csrf)
            assert status == 200 and data['data']['name'] == 'Updated Test Vendor'
            assert data['data']['code'] == 'VEND-TEST-1' and data['data']['payment_term_code'] == 'NET45'
            assert data['data']['email_address'] == 'updated@example.test' and data['data']['phone_number'] == '555-0202'
            assert 'tax_id' not in data['data']
            status, data = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}/update', 'POST', {'email_address': None, 'phone_number': None}, csrf)
            assert status == 200 and data['data']['email_address'] is None and data['data']['phone_number'] is None
            assert 'tax_id' not in data['data']
            status, _ = request(admin, base, '/api/index.php/master_data/vendors/999999/update', 'POST', {'vendor_name': 'No record'}, csrf)
            assert status == 404
            status, _ = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}/update', 'POST', {'vendor_code': 'VEND-001'}, csrf)
            assert status == 409
            status, _ = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}/update', 'POST', {'intacct_vendor_id': 'FORGED'}, csrf)
            assert status == 422
            status, _ = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}/update', 'POST', {'email_address': 'not-an-email'}, csrf)
            assert status == 422
            status, data = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}/deactivate', 'POST', csrf=csrf)
            assert status == 200 and data['success'] is True
            status, data = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}')
            assert status == 200 and data['data']['status'] == 'INACTIVE'
            status, _ = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}/deactivate', 'POST', csrf=csrf)
            assert status == 200
            gl_input = {'account_number': '6100-TEST', 'account_name': 'Office Expenses', 'account_type': 'EXPENSE'}
            status, data = request(admin, base, '/api/index.php/master_data/gl_accounts', 'POST', gl_input, csrf)
            assert status == 201 and data['data']['number'] == '6100-TEST' and data['data']['active'] is True
            gl_id = data['data']['id']
            status, _ = request(admin, base, '/api/index.php/master_data/gl_accounts', 'POST', gl_input, csrf)
            assert status == 409
            status, _ = request(admin, base, '/api/index.php/master_data/gl_accounts', 'POST', {'account_number': 'BAD', 'account_name': 'Bad', 'account_type': 'OTHER'}, csrf)
            assert status == 422
            status, _ = request(admin, base, '/api/index.php/master_data/gl_accounts', 'POST', {'account_number': 'MISSING'}, csrf)
            assert status == 422
            status, _ = request(admin, base, '/api/index.php/master_data/gl_accounts', 'POST', {'account_number': 'PROTECTED', 'account_name': 'Bad', 'account_type': 'EXPENSE', 'gl_account_id': 9}, csrf)
            assert status == 422
            status, _ = request(admin, base, f'/api/index.php/master_data/gl_accounts/{gl_id}/update', 'POST', {}, csrf)
            assert status == 422
            status, data = request(admin, base, f'/api/index.php/master_data/gl_accounts/{gl_id}/update', 'POST', {'account_name': 'General Office Expenses', 'is_active': 'Y'}, csrf)
            assert status == 200 and data['data']['name'] == 'General Office Expenses' and data['data']['number'] == '6100-TEST'
            status, _ = request(admin, base, '/api/index.php/master_data/gl_accounts/999999/update', 'POST', {'account_name': 'No record'}, csrf)
            assert status == 404
            status, _ = request(admin, base, f'/api/index.php/master_data/gl_accounts/{gl_id}/update', 'POST', {'account_number': 'GL-0001'}, csrf)
            assert status == 409
            status, _ = request(admin, base, f'/api/index.php/master_data/gl_accounts/{gl_id}/update', 'POST', {'intacct_gl_account_id': 'FORGED'}, csrf)
            assert status == 422
            status, _ = request(admin, base, f'/api/index.php/master_data/gl_accounts/{gl_id}/deactivate', 'POST', csrf=csrf)
            assert status == 200
            status, data = request(admin, base, f'/api/index.php/master_data/gl_accounts/{gl_id}')
            assert status == 200 and data['data']['active'] is False
            status, _ = request(admin, base, f'/api/index.php/master_data/gl_accounts/{gl_id}/deactivate', 'POST', csrf=csrf)
            assert status == 200
            status, _ = request(admin, base, '/api/index.php/master_data/vendors', 'POST', {'vendor_code': 'NO-CSRF', 'vendor_name': 'No CSRF'})
            assert status == 403
            anonymous = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            status, _ = request(anonymous, base, '/api/index.php/master_data/vendors', 'POST', {'vendor_code': 'NO-AUTH', 'vendor_name': 'No Auth'})
            assert status == 401
            status, _ = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}/update', 'PUT', {'vendor_name': 'Must not change'}, csrf)
            assert status == 405
            status, _ = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}/update', 'PATCH', {'vendor_name': 'Must not change'}, csrf)
            assert status == 405
            status, _ = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}/update', 'DELETE', csrf=csrf)
            assert status == 405
            status, _ = request(admin, base, f'/api/index.php/master_data/gl_accounts/{gl_id}/deactivate', 'DELETE', csrf=csrf)
            assert status == 405
            status, data = request(admin, base, f'/api/index.php/master_data/vendors/{vendor_id}')
            assert data['data']['name'] == 'Updated Test Vendor'
            status, page = request(admin, base, '/users/index.php')
            assert status == 200 and 'Object permissions' in page and 'Users' in page
            payload = {'username': 'learner', 'display_name': 'Learner', 'password': 'testpass', 'role': 'non-admin', 'active': True, 'permissions': {'vendors': {'read': True}, 'gl_accounts': {'read': True}}}
            status, _ = request(admin, base, '/api/index.php/users', 'POST', payload)
            assert status == 403
            status, data = request(admin, base, '/api/index.php/users', 'POST', payload, csrf)
            assert status == 201 and data['user']['permissions']['vendors']['read'] is True and 'password' not in data['user']
            user_id = data['user']['id']
            status, data = request(graduate, base, '/api/index.php/session', 'POST', {'username': 'learner', 'password': 'testpass'})
            assert status == 200 and data['user']['role'] == 'non-admin'
            graduate_csrf = data['csrf_token']
            status, data = request(graduate, base, '/api/index.php/master_data/vendors')
            assert status == 200 and data['data'][0]['code'] == 'VEND-001'
            status, data = request(graduate, base, '/api/index.php/master_data/gl_accounts')
            assert status == 200 and any(account['number'] == 'GL-0001' for account in data['data'])
            status, data = request(graduate, base, '/api/index.php/master_data/vendors?status=INVALID')
            assert status == 422
            status, _ = request(graduate, base, '/api/index.php/master_data/vendors', 'POST', {'vendor_code': 'FORBIDDEN', 'vendor_name': 'Forbidden'}, graduate_csrf)
            assert status == 403
            status, _ = request(graduate, base, f'/api/index.php/master_data/vendors/{vendor_id}/update', 'POST', {'vendor_name': 'Forbidden'}, graduate_csrf)
            assert status == 403
            status, _ = request(graduate, base, f'/api/index.php/master_data/vendors/{vendor_id}/deactivate', 'POST', csrf=graduate_csrf)
            assert status == 403
            status, _ = request(graduate, base, '/api/index.php/master_data/gl_accounts', 'POST', {'account_number': 'FORBIDDEN', 'account_name': 'Forbidden', 'account_type': 'EXPENSE'}, graduate_csrf)
            assert status == 403
            status, _ = request(graduate, base, f'/api/index.php/master_data/gl_accounts/{gl_id}/update', 'POST', {'account_name': 'Forbidden'}, graduate_csrf)
            assert status == 403
            status, _ = request(graduate, base, f'/api/index.php/master_data/gl_accounts/{gl_id}/deactivate', 'POST', csrf=graduate_csrf)
            assert status == 403
            status, _ = request(graduate, base, '/api/index.php/users')
            assert status == 403
            status, _ = request(graduate, base, '/users/index.php')
            assert status == 403
            payload.pop('password')
            payload['permissions'] = {'vendors': {'create': True}, 'gl_accounts': {'create': True}}
            status, _ = request(admin, base, f'/api/index.php/users/{user_id}', 'PUT', payload, csrf)
            assert status == 200
            status, create_page = request(graduate, base, '/master_data/index.php')
            assert status == 200 and 'id="vendor-create"' in create_page and 'id="gl-create"' in create_page
            assert 'id="vendor-rows"' not in create_page and 'id="gl-rows"' not in create_page
            status, data = request(graduate, base, '/api/index.php/master_data/vendors', 'POST',
                                   {'vendor_code': 'CREATE-ONLY', 'vendor_name': 'Create Only', 'status': 'INACTIVE'}, graduate_csrf)
            assert status == 201 and data == {'success': True, 'message': 'Vendor created.'}
            status, data = request(graduate, base, '/api/index.php/master_data/gl_accounts', 'POST',
                                   {'account_number': 'CREATE-ONLY', 'account_name': 'Create Only', 'account_type': 'ASSET'}, graduate_csrf)
            assert status == 201 and data == {'success': True, 'message': 'GL account created.'}
            for collection in ('vendors', 'gl_accounts'):
                for suffix in ('', '/1'):
                    status, _ = request(graduate, base, f'/api/index.php/master_data/{collection}{suffix}')
                    assert status == 403
            payload['permissions'] = {'vendors': {'update': True}, 'gl_accounts': {'update': True}}
            status, _ = request(admin, base, f'/api/index.php/users/{user_id}', 'PUT', payload, csrf)
            assert status == 200
            for collection, body, message in (
                ('vendors', {'vendor_name': 'Update only'}, 'Vendor updated.'),
                ('gl_accounts', {'account_name': 'Update only'}, 'GL account updated.'),
            ):
                status, data = request(graduate, base, f'/api/index.php/master_data/{collection}/1/update', 'POST', body, graduate_csrf)
                assert status == 200 and data == {'success': True, 'message': message}
            for collection, body in (('vendors', {'status': ' inactive '}), ('gl_accounts', {'is_active': ' n '})):
                status, _ = request(graduate, base, f'/api/index.php/master_data/{collection}/1/update', 'POST', body, graduate_csrf)
                assert status == 403
            status, data = request(admin, base, '/api/index.php/master_data/vendors/1')
            assert status == 200 and data['data']['status'] == 'ACTIVE'
            status, data = request(admin, base, '/api/index.php/master_data/gl_accounts/1')
            assert status == 200 and data['data']['active'] is True
            payload['permissions'] = {'vendors': {'update': True, 'delete': True, 'read': True},
                                      'gl_accounts': {'update': True, 'delete': True, 'read': True}}
            status, _ = request(admin, base, f'/api/index.php/users/{user_id}', 'PUT', payload, csrf)
            assert status == 200
            for collection, body in (('vendors', {'status': ' inactive '}), ('gl_accounts', {'is_active': ' n '})):
                status, data = request(graduate, base, f'/api/index.php/master_data/{collection}/1/update', 'POST', body, graduate_csrf)
                assert status == 200 and data['success'] is True and 'data' in data
            payload['permissions'] = {'invoices': {'read': True}}
            status, data = request(admin, base, f'/api/index.php/users/{user_id}', 'PUT', payload, csrf)
            assert status == 200 and data['user']['permissions']['invoices']['read'] is True and 'vendors' not in data['user']['permissions']
            status, data = request(graduate, base, '/api/index.php/session')
            assert status == 200 and data['user']['permissions']['invoices']['read'] is True
            status, _ = request(admin, base, '/api/index.php/users/1', 'DELETE', csrf=csrf)
            assert status == 422
            status, _ = request(admin, base, f'/api/index.php/users/{user_id}', 'DELETE', csrf=csrf)
            assert status == 200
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
