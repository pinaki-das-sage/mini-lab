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
        data = json.dumps(body).encode()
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
        (temp / 'vendor').symlink_to(ROOT / 'vendor', target_is_directory=True)
        (temp / 'storage').mkdir()
        (temp / 'public/mini').mkdir()
        (temp / 'public/mini/public').symlink_to(temp / 'public', target_is_directory=True)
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
            status, mounted_page = request(mounted, base, '/mini/public/login/index.php')
            assert status == 200 and '/mini/public/assets/css/app.css' in mounted_page
            status, mounted_login = request(mounted, base, '/mini/public/api/index.php/session', 'POST', {'username': 'admin', 'password': 'admin'})
            assert status == 200 and mounted_login['user']['role'] == 'admin'
            status, _ = request(mounted, base, '/mini/public/api/index.php/users')
            assert status == 200
            status, mounted_dashboard = request(mounted, base, '/mini/public/dashboard/index.php')
            assert status == 200 and '/mini/public/assets/export/ap/dashboard.js' in mounted_dashboard
            assert 'data-api="/mini/public/api/index.php/export"' in mounted_dashboard
            assert 'API documentation' not in mounted_dashboard and '/swagger.html' not in mounted_dashboard
            mounted_export_path = '/mini/public/export/index.php'
            status, mounted_export = request(mounted, base, mounted_export_path)
            assert status == 200 and '/mini/public/assets/export/ap/workflow.js' in mounted_export
            assert 'href="/mini/public/dashboard/index.php"' in mounted_export
            for filename in ('ap/dashboard.js', 'ap/dashboard.css', 'ap/charts/manager.js', 'chart-loader.js'):
                status, asset = request(mounted, base, '/mini/public/assets/export/' + filename)
                assert status == 200 and asset, filename
            swagger = '/swagger.html'
            catalog = '/docs/index.php/catalog'
            specs = '/docs/index.php/spec/'
            status, mounted_docs = request(mounted, base, '/mini/public' + swagger)
            assert status == 200 and './assets/js/swagger.js' in mounted_docs
            assert 'Primary navigation' not in mounted_docs and '/assets/css/app.css' not in mounted_docs
            status, mounted_catalog = request(mounted, base, '/mini/public' + catalog)
            assert status == 200 and set(mounted_catalog) == {'complete', 'master-data', 'ingestion', 'approvals', 'export'}
            status, mounted_spec = request(mounted, base, '/mini/public' + specs + 'openapi.yaml')
            assert status == 200 and 'url: /mini/public/api/index.php' in mounted_spec
            assert request(mounted, base, mounted_export_path + '?view=api-docs')[0] == 404
            assert request(mounted, base, mounted_export_path + '/spec/export/openapi.yaml')[0] == 404
            assert request(admin, base, specs + 'openapi.yaml')[0] == 401
            assert request(admin, base, catalog)[0] == 401
            assert request(admin, base, swagger)[0] == 200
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
            assert request(admin, base, '/docs/index.php')[0] == 404
            assert request(admin, base, catalog, 'POST')[0] == 405
            assert request(admin, base, specs + 'openapi.yaml', 'HEAD') == (200, '')
            assert request(admin, base, specs + 'openapi.yaml', 'POST')[0] == 405
            for path in ['unknown.yaml', 'export/%2e%2e/%2e%2e/%2e%2e/.env', 'common/../../index.php']:
                assert request(admin, base, specs + path)[0] == 404
            with closing(sqlite3.connect(temp / 'test.sqlite')) as db, db:
                db.executescript('''
                    CREATE TABLE VENDORS (VENDOR_ID INTEGER PRIMARY KEY, VENDOR_NAME TEXT NOT NULL);
                    CREATE TABLE INVOICES (VENDOR_ID INTEGER NOT NULL, CURRENCY_CODE TEXT NOT NULL, TOTAL_AMOUNT NUMERIC NOT NULL, STATUS TEXT NOT NULL);
                    INSERT INTO VENDORS VALUES (1, 'Same name'), (2, 'Same name'), (3, 'No invoices');
                    INSERT INTO INVOICES VALUES
                      (1, 'USD', 10.25, 'APPROVED'), (1, 'USD', 5.50, 'DRAFT'),
                      (1, 'EUR', 1000, 'APPROVED'), (2, 'USD', 7, 'REJECTED');
                ''')
            status, data = request(admin, base, '/api/index.php/export/vendor-spend')
            assert status == 200 and data == {'currency': 'USD', 'vendors': [
                {'vendorId': '1', 'vendor': 'Same name', 'amount': 15.75},
                {'vendorId': '2', 'vendor': 'Same name', 'amount': 7},
            ]}, (status, data)
            status, data = request(admin, base, '/api/index.php/export/vendor-spend?status=APPROVED')
            assert status == 200 and data['vendors'] == [{'vendorId': '1', 'vendor': 'Same name', 'amount': 10.25}]
            status, data = request(admin, base, '/api/index.php/export/vendor-spend?status=PENDING_APPROVAL')
            assert status == 200 and data['vendors'] == []
            status, _ = request(admin, base, '/api/index.php/export/vendor-spend?status=INVALID')
            assert status == 422
            status, _ = request(admin, base, '/api/index.php/export/vendor-spend?status[]=APPROVED')
            assert status == 422
            status, _ = request(admin, base, '/api/index.php/export/vendor-spend', 'POST')
            assert status == 405
            status, page = request(admin, base, '/dashboard/index.php')
            assert status == 200 and 'Finance overview' in page and 'Primary navigation' in page
            assert '/assets/export/ap/dashboard.js' in page and 'Recent bills' in page
            assert all(removed not in page for removed in (
                'id="ap-engine"', 'id="ap-search"', 'id="ap-status"', 'id="ap-saved-views"', 'Chart.js overview', 'ECharts studio'
            ))
            nav = re.search(r'<nav aria-label="Primary navigation">(.*?)</nav>', page, re.S).group(1)
            assert re.findall(r'>([^<]+)</a>', nav) == ['Home', 'Master Data', 'Ingestion', 'Approvals', 'Dashboard', 'Export', 'Users']
            for view in ['ap', 'overview', 'chartjs', 'studio', 'echarts']:
                status, detail_page = request(admin, base, '/export/index.php?view=' + view)
                assert status == 200 and detail_page == page
            for path in ['/export/index.php', '/export/index.php?view=export']:
                status, workflow = request(admin, base, path)
                assert status == 200 and 'Ready to export' in workflow and '/assets/export/ap/workflow.js' in workflow
                assert 'Recent bills' not in workflow
            for query in ['view=unknown', 'view[]=echarts']:
                status, _ = request(admin, base, '/export/index.php?' + query)
                assert status == 404
            status, page = request(admin, base, '/users/index.php')
            assert status == 200 and 'Object permissions' in page and 'Users' in page
            payload = {'username': 'learner', 'display_name': 'Learner', 'password': 'testpass', 'role': 'non-admin', 'active': True, 'permissions': {'vendors': {'read': True}}}
            status, _ = request(admin, base, '/api/index.php/users', 'POST', payload)
            assert status == 403
            status, data = request(admin, base, '/api/index.php/users', 'POST', payload, csrf)
            assert status == 201 and data['user']['permissions']['vendors']['read'] is True and 'password' not in data['user']
            user_id = data['user']['id']
            status, data = request(graduate, base, '/api/index.php/session', 'POST', {'username': 'learner', 'password': 'testpass'})
            assert status == 200 and data['user']['role'] == 'non-admin'
            status, _ = request(graduate, base, '/api/index.php/users')
            assert status == 403
            status, _ = request(graduate, base, '/api/index.php/export/vendor-spend')
            assert status == 403
            status, _ = request(graduate, base, '/export/index.php')
            assert status == 403
            status, _ = request(graduate, base, '/dashboard/index.php')
            assert status == 403
            status, choices = request(graduate, base, catalog)
            assert status == 200 and set(choices) == {'master-data'}
            assert request(graduate, base, specs + 'master_data/master-data.yaml')[0] == 200
            assert request(graduate, base, specs + 'export/ap.yaml')[0] == 403
            assert request(graduate, base, specs + 'common/starter-api.yaml')[0] == 403
            assert request(graduate, base, specs + 'openapi.yaml')[0] == 403
            payload['permissions'] = {'exports': {'read': True}}
            payload.pop('password')
            status, _ = request(admin, base, f'/api/index.php/users/{user_id}', 'PUT', payload, csrf)
            assert status == 200
            status, data = request(graduate, base, '/api/index.php/export/vendor-spend')
            assert status == 200 and len(data['vendors']) == 2
            status, _ = request(graduate, base, '/export/index.php')
            assert status == 200
            status, _ = request(graduate, base, '/dashboard/index.php')
            assert status == 200
            status, choices = request(graduate, base, catalog)
            assert status == 200 and set(choices) == {'export'}
            assert request(graduate, base, specs + 'export/intacct-preview.yaml')[0] == 200
            assert request(graduate, base, specs + 'openapi.yaml')[0] == 403
            status, _ = request(graduate, base, '/users/index.php')
            assert status == 403
            payload['permissions'] = {'invoices': {'read': True}}
            status, data = request(admin, base, f'/api/index.php/users/{user_id}', 'PUT', payload, csrf)
            assert status == 200 and data['user']['permissions']['invoices']['read'] is True and 'vendors' not in data['user']['permissions']
            status, _ = request(graduate, base, '/api/index.php/export/vendor-spend')
            assert status == 403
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
