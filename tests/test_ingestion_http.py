#!/usr/bin/env python3
# Purpose: Exercises Team 2's upload API over HTTP and, when Playwright is installed, the upload page in a real browser
#          with pdf.js reading a generated invoice PDF. Uses the SQLite stand-in; Oracle is not exercised.
# @author    Team 2 (Ingestion)
# @copyright 2026 Sage Intacct Corporation, All Rights Reserved

import http.cookiejar
import json
import os
from pathlib import Path
import shutil
import socket
import struct
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request
import uuid
import zlib

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('PHP_BIN', 'php')
INVOICE_LINES = [
    'ACME OFFICE SUPPLIES LTD',
    'Tax ID: TAX-0042',
    'Invoice Number: INV-2026-001',
    'Invoice Date: 2026-12-01      Due Date: 2026-12-31',
    'Description            Qty    Unit price    Amount',
    'A4 paper, box          2      25.00         50.00',
    'Toner cartridge        1      50.00         50.00',
    'Subtotal: 100.00   Tax: 8.00   Total: 108.00 USD',
]


def make_pdf(lines):
    """Builds a one-page PDF; with lines it has a real text layer, without lines it imitates a scan."""
    stream = 'BT /F1 11 Tf 50 780 Td 15 TL ' + ' '.join(
        '(' + line.replace('\\', '\\\\').replace('(', '\\(').replace(')', '\\)') + ") '" for line in lines
    ) + ' ET' if lines else ''
    objects = [
        '<< /Type /Catalog /Pages 2 0 R >>',
        '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
        f'<< /Length {len(stream)} >>\nstream\n{stream}\nendstream',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
    ]
    out = bytearray(b'%PDF-1.4\n')
    offsets = []
    for number, body in enumerate(objects, 1):
        offsets.append(len(out))
        out += f'{number} 0 obj\n{body}\nendobj\n'.encode('latin-1')
    xref = len(out)
    out += f'xref\n0 {len(objects) + 1}\n0000000000 65535 f \n'.encode()
    out += b''.join(f'{offset:010d} 00000 n \n'.encode() for offset in offsets)
    out += f'trailer\n<< /Size {len(objects) + 1} /Root 1 0 R >>\nstartxref\n{xref}\n%%EOF\n'.encode()
    return bytes(out)


def make_png(width=8, height=6):
    raw = b''.join(b'\x00' + b'\xff\xff\xff' * width for _ in range(height))
    chunk = lambda kind, data: struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data))
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', width, height, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(raw)) + chunk(b'IEND', b'')


def request(opener, url, method='GET', body=None, csrf=None, files=None):
    headers = {'Accept': 'application/json'}
    data = None
    if files is not None:
        boundary = uuid.uuid4().hex
        parts = []
        for field, (name, content, mime) in files.items():
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"; filename="{name}"\r\nContent-Type: {mime}\r\n\r\n'.encode() + content + b'\r\n')
        data = b''.join(parts) + f'--{boundary}--\r\n'.encode()
        headers['Content-Type'] = f'multipart/form-data; boundary={boundary}'
    elif body is not None:
        data = json.dumps(body).encode()
        headers['Content-Type'] = 'application/json'
    if csrf:
        headers['X-CSRF-Token'] = csrf
    req = urllib.request.Request(url, data=data, headers=headers, method=method)
    try:
        response = opener.open(req, timeout=10)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        raw = response.read()
        kind = response.headers.get('Content-Type', '')
        return response.status, (json.loads(raw) if 'application/json' in kind else raw), response.headers


def new_session():
    return urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def sign_in(base, username, password):
    session = new_session()
    status, data, _ = request(session, base + '/api/index.php/session', 'POST', {'username': username, 'password': password})
    assert status == 200, (status, data)
    return session, data['csrf_token']


def api_checks(base, temp):
    api = base + '/ingestion/index.php/api'
    admin, admin_csrf = sign_in(base, 'admin', 'admin')
    for username, permissions in [('uploader', {'invoices': {'create': True, 'read': True}}), ('viewer', {})]:
        status, data, _ = request(admin, base + '/api/index.php/users', 'POST', {
            'username': username, 'display_name': username.title(), 'password': 'testpass',
            'role': 'non-admin', 'active': True, 'permissions': permissions}, admin_csrf)
        assert status == 201, (status, data)
    uploader, csrf = sign_in(base, 'uploader', 'testpass')
    viewer, viewer_csrf = sign_in(base, 'viewer', 'testpass')
    pdf = make_pdf(INVOICE_LINES)

    status, _, _ = request(new_session(), api + '/uploads')
    assert status == 401, status
    status, data, _ = request(uploader, api + '/uploads', 'POST', files={'file': ('a.pdf', pdf, 'application/pdf')})
    assert status == 403 and 'CSRF' in data['error'], (status, data)
    status, data, _ = request(uploader, api + '/uploads', 'POST', csrf=csrf, files={'file': ('Acme INV-2026-001.pdf', pdf, 'application/pdf')})
    assert status == 201 and data['upload']['status'] == 'UPLOADED' and data['duplicate_of'] is None, (status, data)
    upload_id = data['upload']['id']
    status, data, _ = request(uploader, api + '/uploads', 'POST', csrf=csrf, files={'file': ('copy.pdf', pdf, 'application/pdf')})
    assert status == 201 and data['duplicate_of'] == upload_id, data
    status, data, _ = request(uploader, api + '/uploads', 'POST', csrf=csrf, files={'file': ('notes.pdf', b'just some text, not a PDF', 'application/pdf')})
    assert status == 422 and 'Only PDF' in data['error'], (status, data)
    status, data, _ = request(uploader, api + '/uploads', 'POST', csrf=csrf, files={'file': ('huge.pdf', b'%PDF-1.4\n' + b'0' * 2_600_000, 'application/pdf')})
    assert status == 413 and 'larger than' in data['error'], (status, data)
    status, data, _ = request(uploader, api + '/uploads', 'POST', csrf=csrf)
    assert status == 422, (status, data)

    status, data, _ = request(uploader, f'{api}/uploads/{upload_id}/text', 'POST', {'text': '\n'.join(INVOICE_LINES), 'source': 'pdf_text', 'confidence': None, 'read_ms': 250}, csrf)
    assert status == 200 and data['upload']['read_ms'] == 250 and data['upload']['status'] == 'EXTRACTED' and data['upload']['extraction']['contract_version'] == '1', (status, data)
    status, data, _ = request(uploader, f'{api}/uploads/{upload_id}/text', 'POST', {'text': '', 'source': 'pdf_text'}, csrf)
    assert status == 422, (status, data)
    status, data, _ = request(uploader, f'{api}/uploads/{upload_id}/text', 'POST', ['not', 'an', 'object'], csrf)
    assert status == 422, (status, data)
    status, data, _ = request(uploader, f'{api}/uploads/{upload_id}')
    assert status == 200 and 'INV-2026-001' in data['upload']['raw_text'], data
    status, body, headers = request(uploader, f'{api}/uploads/{upload_id}/document')
    assert status == 200 and body == pdf and headers['Content-Type'] == 'application/pdf' and headers['X-Content-Type-Options'] == 'nosniff', headers
    status, data, _ = request(uploader, api + '/uploads')
    assert status == 200 and [u['id'] for u in data['uploads']] == [upload_id + 1, upload_id], data

    status, _, _ = request(viewer, api + '/uploads')
    assert status == 403, status
    status, _, _ = request(viewer, api + '/uploads', 'POST', csrf=viewer_csrf, files={'file': ('a.pdf', pdf, 'application/pdf')})
    assert status == 403, status
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}')
    assert status == 200, status
    status, _, _ = request(uploader, f'{api}/uploads/999999')
    assert status == 404, status
    status, _, _ = request(uploader, f'{api}/uploads/{upload_id}/document', 'DELETE', csrf=csrf)
    assert status == 405, status
    status, _, _ = request(uploader, base + '/ingestion/index.php/nothing-here')
    assert status == 404, status
    status, page, _ = request(viewer, base + '/ingestion/index.php')
    assert status == 403, status
    stored = [path.relative_to(temp / 'storage/uploads').as_posix() for path in (temp / 'storage/uploads').rglob('*') if path.is_file()]
    assert len(stored) == 2 and all(__import__('re').fullmatch(r'\d{4}/\d{2}/week-[1-5]/[0-9a-f]{32}\.pdf', path) for path in stored), stored

    mounted, mounted_csrf = sign_in(base + '/mini/public', 'uploader', 'testpass')
    status, data, _ = request(mounted, base + '/mini/public/ingestion/index.php/api/uploads')
    assert status == 200 and len(data['uploads']) == 2, (status, data)
    print('  API checks passed.')


def browser_checks(base, temp):
    try:
        from playwright.sync_api import sync_playwright
    except ImportError:
        print('  Browser checks skipped: install Playwright (pip install playwright && playwright install chromium).')
        return
    files = temp / 'fixtures'
    files.mkdir()
    (files / 'invoice.pdf').write_bytes(make_pdf(INVOICE_LINES))
    (files / 'scan.pdf').write_bytes(make_pdf([]))
    (files / 'photo.png').write_bytes(make_png())
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        page = browser.new_page(viewport={'width': 1280, 'height': 1000})
        errors = []
        page.on('console', lambda message: errors.append(message.text) if message.type == 'error' else None)
        page.on('pageerror', lambda error: errors.append(str(error)))
        page.goto(base + '/login/index.php')
        page.fill('input[name=username]', 'uploader')
        page.fill('input[name=password]', 'testpass')
        page.click('button[type=submit]')
        page.goto(base + '/ingestion/index.php')

        page.set_input_files('#file-input', str(files / 'invoice.pdf'))
        page.wait_for_selector('#result:not([hidden])', timeout=20000)
        page.wait_for_function("document.querySelector('[data-step=extract]').classList.contains('is-done')", timeout=20000)
        raw = page.text_content('#result-text')
        assert 'Invoice Number: INV-2026-001' in raw and 'Subtotal: 100.00' in raw, raw
        assert raw.index('ACME OFFICE') < raw.index('Subtotal'), 'Text lines are in reading order.'
        assert 'MOCK-' in page.text_content('#result-fields'), 'Mock extraction is shown.'
        info = page.text_content('#result-read-info')
        assert __import__('re').fullmatch(r'Read by pdf\.js in \d+(\.\d\d)? m?s · [\d,]+ characters', info), info
        assert 'Mock extractor' in page.text_content('#result-issues')
        page.wait_for_function("document.querySelectorAll('#upload-rows tr').length >= 3")
        page.screenshot(path=str(Path(os.environ.get('INGESTION_SCREENSHOT_DIR', temp)) / 'ingestion-pdf.png'), full_page=True)

        page.set_input_files('#file-input', str(files / 'scan.pdf'))
        page.wait_for_function("document.getElementById('ingestion-message').textContent.includes('no text layer')", timeout=20000)
        page.set_input_files('#file-input', str(files / 'photo.png'))
        page.wait_for_function("document.getElementById('ingestion-message').textContent.includes('OCR')", timeout=20000)
        page.click('#upload-rows tr:last-child button')
        page.wait_for_function("document.getElementById('result-title').textContent.includes('Acme INV-2026-001.pdf')")
        assert page.is_hidden('#result-read'), 'No retry button for an already extracted upload.'

        # A PDF stored without its text (as when the PDF reader failed to load) can be read again from the stored original.
        session, csrf = sign_in(base, 'uploader', 'testpass')
        status, data, _ = request(session, base + '/ingestion/index.php/api/uploads', 'POST', csrf=csrf,
                                  files={'file': ('stuck.pdf', make_pdf(INVOICE_LINES + ['Retry check']), 'application/pdf')})
        assert status == 201 and data['upload']['status'] == 'UPLOADED', data
        page.click('#refresh-uploads')
        page.wait_for_function("document.querySelector('#upload-rows tr td:nth-child(2)').textContent === 'stuck.pdf'")
        page.click('#upload-rows tr:first-child button')
        page.wait_for_selector('#result-read:not([hidden])')
        page.click('#result-read')
        page.wait_for_function("document.getElementById('result-text').textContent.includes('Retry check')", timeout=20000)
        assert page.is_hidden('#result-read') and 'EXTRACTED' in page.text_content('#upload-rows tr:first-child')
        assert __import__('re').match(r'\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$', page.text_content('#upload-rows tr:first-child td:nth-child(6)')), 'Dates are YYYY-MM-DD HH:MM:SS.'
        page.screenshot(path=str(Path(os.environ.get('INGESTION_SCREENSHOT_DIR', temp)) / 'ingestion-retry.png'), full_page=True)
        assert not errors, errors
        browser.close()
    print('  Browser checks passed (pdf.js read the generated invoice PDF).')


def main():
    if not (ROOT / 'vendor/autoload.php').exists():
        raise SystemExit('Run composer install before the HTTP tests.')
    with tempfile.TemporaryDirectory(prefix='intelliflow-ingestion-') as directory:
        temp = Path(directory)
        shutil.copytree(ROOT / 'app', temp / 'app')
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
        log = open(temp / 'server.log', 'w')
        server = subprocess.Popen([PHP, '-d', 'upload_max_filesize=2M', '-d', 'post_max_size=8M', '-S', f'127.0.0.1:{port}', '-t', str(temp / 'public')],
                                  env=env, stdout=log, stderr=log)
        try:
            for _ in range(50):
                try:
                    urllib.request.urlopen(base + '/login/index.php', timeout=1).close()
                    break
                except (urllib.error.URLError, ConnectionError):
                    if server.poll() is not None:
                        raise RuntimeError('PHP server exited before starting.')
                    time.sleep(.1)
            else:
                raise RuntimeError('PHP server did not start.')
            api_checks(base, temp)
            browser_checks(base, temp)
            print('Ingestion HTTP checks passed (SQLite stand-in; Oracle not exercised).')
        except Exception:
            log.flush()
            print((temp / 'server.log').read_text()[-3000:], file=sys.stderr)
            raise
        finally:
            server.terminate()
            try:
                server.wait(timeout=5)
            except subprocess.TimeoutExpired:
                server.kill()
            log.close()


if __name__ == '__main__':
    main()