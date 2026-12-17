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


def make_png(width=40, height=30, ink=True, sideways=False):
    """White RGB image with a black band of 'text': rows 10-19, or columns 10-19 when the page is sideways."""
    black, white = b'\x00\x00\x00', b'\xff\xff\xff'
    def pixel(row, column):
        return black if ink and 10 <= (column if sideways else row) < 20 else white
    raw = b''.join(b'\x00' + b''.join(pixel(row, column) for column in range(width)) for row in range(height))
    chunk = lambda kind, data: struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data))
    return b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', width, height, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(raw)) + chunk(b'IEND', b'')


def make_scan_pdf(width=200, height=280):
    """One-page PDF whose only content is a greyscale image (like a scanner makes), with a black band as 'ink'."""
    pixels = zlib.compress(b''.join((b'\x00' if 100 <= row < 140 else b'\xff') * width for row in range(height)))
    content = b'q 595 0 0 842 0 0 cm /Im1 Do Q'
    objects = [
        b'<< /Type /Catalog /Pages 2 0 R >>',
        b'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        b'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /XObject << /Im1 5 0 R >> >> /Contents 4 0 R >>',
        b'<< /Length %d >>\nstream\n' % len(content) + content + b'\nendstream',
        b'<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceGray /BitsPerComponent 8 /Filter /FlateDecode /Length %d >>\nstream\n'
        % (width, height, len(pixels)) + pixels + b'\nendstream',
    ]
    out = bytearray(b'%PDF-1.4\n')
    offsets = []
    for number, body in enumerate(objects, 1):
        offsets.append(len(out))
        out += b'%d 0 obj\n' % number + body + b'\nendobj\n'
    xref = len(out)
    out += b'xref\n0 %d\n0000000000 65535 f \n' % (len(objects) + 1) + b''.join(b'%010d 00000 n \n' % offset for offset in offsets)
    out += b'trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n' % (len(objects) + 1, xref)
    return bytes(out)


# Stand-in for Tesseract.js (not available offline). It mimics the v7 API the page uses, checks that the
# bundled language file is reachable at langPath, and only "reads" text when the canvas really contains ink.
FAKE_TESSERACT = r'''
window.Tesseract = {
  createWorker: async (lang, oem, options) => {
    window.__ocr = { lang, oem, options, calls: 0, sizes: [] };
    const model = await fetch(options.langPath + '/eng.traineddata', { method: 'HEAD' });
    if (!model.ok) throw new Error('language file missing: HTTP ' + model.status);
    return {
      recognize: async (canvas, recognizeOptions, output) => {
        window.__ocr.calls += 1;
        window.__ocr.sizes.push([canvas.width, canvas.height]);
        window.__ocr.output = output;
        options.logger({ status: 'recognizing text', progress: 0.5 });
        const pixels = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data;
        let ink = 0;
        let horizontalLine = false;  // Like real Tesseract, only text running left to right is readable.
        for (let y = 0; y < canvas.height; y += 1) {
          let row = 0;
          for (let x = 0; x < canvas.width; x += 1) if (pixels[(y * canvas.width + x) * 4] < 100) row += 1;
          ink += row;
          if (row >= canvas.width * 0.5) horizontalLine = true;
        }
        if (!ink) return { data: { text: '', blocks: [] } };
        if (window.__ocrForceLow) return { data: { text: 'Acme 0ffice\nlnv0ice 0CR-77\nT0tal l08.0O', blocks: [
          { paragraphs: [{ lines: [{ words: [{ text: 'Acme', confidence: 30 }, { text: '0ffice', confidence: 25 }] }] }] }] } };
        if (!horizontalLine) return { data: { text: 'Il1 |:', blocks: [{ paragraphs: [{ lines: [{ words: [{ text: 'Il1', confidence: 20 }] }] }] }] } };
        return { data: { text: 'ACME OFFICE SUPPLIES LTD\nInvoice Number: OCR-77\nInvoice Date: 01/12/2026\nSubtotal: 100.00\nTax: 8.00\nTotal: 108.00', blocks: [
          { paragraphs: [{ lines: [{ words: [{ text: 'ACME', confidence: 90 }, { text: 'INVOICE', confidence: 92 }] }] }] }] } };
      },
      terminate: async () => {},
    };
  },
};
'''

# Stands in for tools/reader/reader.py (the real one needs the portable Python and RapidOCR). Run with PHP;
# behaviour is chosen by the file reader-mode next to it: good (default), error, kept.
FAKE_READER = r'''<?php
$mode = trim((string) @file_get_contents(__DIR__ . '/reader-mode')) ?: 'good';
if ($mode === 'error') { echo json_encode(['ok' => false, 'error' => 'Could not open the image.']), "\n"; exit(2); }
$text = "SERVER READ SUPPLIES LTD\nInvoice Number: SRV-9\nInvoice Date: 01/12/2026\nSubtotal: 100.00\nTax: 8.00\nTotal: 108.00 USD";
echo json_encode(['ok' => true, 'text' => $text, 'source' => 'ocr', 'confidence' => 94.5, 'pages' => 1,
                  'engine' => 'fake', 'warnings' => [], 'forced' => in_array('--force-ocr', $argv, true)]), "\n";
'''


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
    assert status == 200 and data['upload']['read_ms'] == 250 and data['upload']['status'] == 'EXTRACTED' and data['upload']['extraction']['invoice_number'] == 'INV-2026-001' and data['upload']['extraction']['contract_version'] == '1', (status, data)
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

    # Second reading on the server: the browser's exact PDF text stays, as the server's OCR is not better.
    status, data, _ = request(uploader, f'{api}/uploads/{upload_id}/server-read', 'POST')
    assert status == 403 and 'CSRF' in data['error'], (status, data)
    status, data, _ = request(uploader, f'{api}/uploads/{upload_id}/server-read', 'POST', csrf=csrf)
    reading = data['upload']['server_reading']
    assert status == 200 and reading['used'] is False and reading['source'] == 'ocr' and reading['confidence'] == 94.5 and reading['error'] is None, (status, data)
    assert data['upload']['reading_choice'] == 'browser' and data['upload']['extraction']['invoice_number'] == 'INV-2026-001', data
    assert reading['read_ms'] >= 0 and reading['read_at'], reading
    status, data, _ = request(uploader, f'{api}/uploads/{upload_id}/server-read', 'GET')
    assert status == 405, (status, data)
    status, data, _ = request(uploader, f'{api}/uploads/999999/server-read', 'POST', csrf=csrf)
    assert status == 404, (status, data)
    status, data, _ = request(viewer, f'{api}/uploads/{upload_id}/server-read', 'POST', csrf=viewer_csrf)
    assert status == 403, (status, data)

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
    (files / 'blank-scan.pdf').write_bytes(make_pdf([]))
    (files / 'scan.pdf').write_bytes(make_scan_pdf())
    (files / 'photo.png').write_bytes(make_png())
    # A different file: photo.png has a server reading by then, which a re-upload would get copied.
    (files / 'other-photo.png').write_bytes(make_png(width=41))
    (files / 'landscape-photo.png').write_bytes(make_png(sideways=True))
    fake_tesseract = temp / 'public/assets/vendor/tesseract/tesseract.min.js'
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
        raw = page.text_content('#result-browser-text')
        assert 'Invoice Number: INV-2026-001' in raw and 'Subtotal: 100.00' in raw, raw
        assert raw.index('ACME OFFICE') < raw.index('Subtotal'), 'Text lines are in reading order.'
        fields = page.text_content('#result-fields')
        assert 'ACME OFFICE SUPPLIES LTD' in fields and 'INV-2026-001' in fields and '108.00' in fields, fields
        info = page.text_content('#result-read-info')
        # invoice.pdf was read on the server in the API checks, so this duplicate gets that reading copied (no new OCR).
        assert __import__('re').fullmatch(r'Browser: pdf\.js in \d+(\.\d\d)? m?s · used\nServer: OCR \(RapidOCR\) in \d+ m?s · [\d]+% confidence · not used \(browser reading was better\) · reused from an earlier upload of this file( \(#\d+\))?\n[\d,]+ characters shown', info), info
        assert page.is_hidden('[data-step=server]') and page.is_hidden('#result-server-read'), 'A clear reading is not re-read, and the copied server reading means there is nothing to ask for.'
        assert 'Extractor: rules' in page.text_content('#result-extractor')
        # The original is shown in the page (PDF viewer), with the text one tab away.
        page.wait_for_function('''(() => {
            const canvas = document.querySelector('#result-preview canvas');
            if (!canvas) return false;
            const pixels = canvas.getContext('2d').getImageData(0, 0, canvas.width, canvas.height).data;
            for (let i = 0; i < pixels.length; i += 4) if (pixels[i] < 100) return true;  // dark text was drawn
            return false;
        })()''', timeout=20000)
        assert page.get_attribute('#result-document', 'href').endswith('/document') and not page.is_visible('.preview__status')
        assert page.is_visible('#panel-original') and page.is_hidden('#panel-text')
        page.click('#tab-browser-text')
        assert page.is_visible('#result-browser-text') and page.is_hidden('#panel-original')
        page.click('#tab-json')
        assert '"contract_version": "1"' in page.text_content('#result-json-browser') and '"contract_version": "1"' in page.text_content('#result-json-server'), 'Raw JSON shows both readings.'
        page.click('#tab-server-text')
        assert 'SRV-9' in page.text_content('#result-server-text'), 'The copied server reading is shown in its own tab.'
        page.click('#tab-browser-text')
        page.click('#tab-original')
        page.wait_for_function("document.querySelectorAll('#upload-rows tr').length >= 3")
        page.screenshot(path=str(Path(os.environ.get('INGESTION_SCREENSHOT_DIR', temp)) / 'ingestion-pdf.png'), full_page=True)

        # Without the Tesseract.js files the photo is still stored, with a pointer to the setup guide, and the server is
        # asked to read it instead (here the server fails too, so the photo stays waiting for a reading).
        fake_tesseract.unlink(missing_ok=True)  # the real Tesseract.js is committed; this test copy runs without it
        (temp / 'reader-mode').write_text('error')
        page.set_input_files('#file-input', str(files / 'photo.png'))
        page.wait_for_function("document.getElementById('ingestion-message').textContent.includes('Server re-read failed')", timeout=20000)
        assert 'OCR_SETUP.md' in page.text_content('#ingestion-message')
        (temp / 'reader-mode').write_text('good')
        errors.clear()  # The browser logs the 404 for the missing engine file; that is the case under test.

        # With the engine in place, the stored photo can be read with "Read text now".
        fake_tesseract.write_text(FAKE_TESSERACT)
        page.reload()
        page.wait_for_function("document.querySelector('#upload-rows tr td:nth-child(2)').textContent === 'photo.png'")
        page.click('#upload-rows tr:first-child button')
        page.wait_for_selector('#result-read:not([hidden])')
        page.click('#result-read')
        page.wait_for_function("document.getElementById('result-browser-text').textContent.includes('OCR-77')", timeout=20000)
        info = page.text_content('#result-read-info')
        # The earlier failed server attempt is still listed under the browser's reading.
        assert __import__('re').fullmatch(r'Browser: OCR \(Tesseract\.js\) in \d+(\.\d\d)? m?s · 91% confidence\nServer: re-read failed \(.*Could not open the image\.\)\n[\d,]+ characters shown', info), info
        page.wait_for_function("(() => { const img = document.querySelector('#result-preview img'); return img && img.complete && img.naturalWidth === 40; })()")
        ocr = page.evaluate('window.__ocr')
        assert ocr['lang'] == 'eng' and ocr['oem'] == 1 and ocr['options']['gzip'] is False and ocr['output'] == {'text': True, 'blocks': True}, ocr
        assert ocr['options']['corePath'].endswith('/assets/vendor/tesseract/core') and ocr['options']['workerPath'].endswith('/worker.min.js'), ocr

        # A scanned PDF (image only) has no text layer: pdf.js renders it at ~300 DPI and OCR reads it.
        page.set_input_files('#file-input', str(files / 'scan.pdf'))
        page.wait_for_function("document.getElementById('ingestion-message').textContent.includes('read with OCR')", timeout=20000)
        page.wait_for_function("document.querySelector('[data-step=extract]').classList.contains('is-done')", timeout=20000)
        width, height = page.evaluate('window.__ocr.sizes[window.__ocr.sizes.length - 1]')
        assert (width, height) == (2479, 3508), (width, height)  # A4 at 300 DPI.
        assert 'EXTRACTED' in page.text_content('#upload-rows tr:first-child')

        # A sideways photo (common with landscape shots) is detected by trying rotations, then read upright.
        page.set_input_files('#file-input', str(files / 'landscape-photo.png'))
        page.wait_for_function("document.getElementById('ingestion-message').textContent.includes('rotated 90')", timeout=20000)
        page.wait_for_function("document.querySelector('[data-step=extract]').classList.contains('is-done')", timeout=20000)
        assert 'OCR-77' in page.text_content('#result-browser-text') and '91% confidence' in page.text_content('#result-read-info')
        assert page.evaluate('window.__ocr.sizes.slice(-2)') == [[30, 40], [30, 40]], page.evaluate('window.__ocr.sizes')

        # A blank scan gives no text in the browser, so the server reads the stored original instead.
        page.set_input_files('#file-input', str(files / 'blank-scan.pdf'))
        page.wait_for_function("document.getElementById('ingestion-message').textContent.includes('Reading it on the server instead')", timeout=20000)
        page.wait_for_function("document.querySelector('[data-step=server]').classList.contains('is-done')", timeout=20000)
        assert 'SRV-9' in page.text_content('#result-server-text') and 'result is used' in page.text_content('#ingestion-message')
        assert 'Server: OCR (RapidOCR)' in page.text_content('#result-read-info') and page.is_hidden('#result-server-read')

        # A low-confidence browser reading is unclear: the server re-reads it automatically and its better result is used.
        page.evaluate('window.__ocrForceLow = true')
        page.set_input_files('#file-input', str(files / 'photo.png'))
        page.wait_for_function("document.querySelector('[data-step=server]').classList.contains('is-done')", timeout=20000)
        message = page.text_content('#ingestion-message')
        assert 'looks unclear' in message and 'confidence is low' in message and 'result is used' in message, message
        info = page.text_content('#result-read-info')
        assert 'Browser: OCR (Tesseract.js)' in info and '27% confidence' in info and 'Server: OCR (RapidOCR)' in info and '95% confidence · used' in info, info
        assert 'SRV-9' in page.text_content('#result-fields'), page.text_content('#result-fields')

        # If the server cannot read it either, the browser result stays and the reviewer can try again later.
        (temp / 'reader-mode').write_text('error')
        page.set_input_files('#file-input', str(files / 'other-photo.png'))
        page.wait_for_function("document.getElementById('ingestion-message').textContent.includes('Server re-read failed')", timeout=20000)
        assert page.is_visible('#result-server-read') and '0CR-77' in page.text_content('#result-browser-text')
        (temp / 'reader-mode').write_text('good')
        page.click('#result-server-read')
        page.wait_for_function("document.getElementById('result-server-text').textContent.includes('SRV-9')", timeout=20000)
        assert page.is_hidden('#result-server-read') and 'EXTRACTED' in page.text_content('#upload-rows tr:first-child')
        page.evaluate('window.__ocrForceLow = false')
        page.screenshot(path=str(Path(os.environ.get('INGESTION_SCREENSHOT_DIR', temp)) / 'ingestion-ocr.png'), full_page=True)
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
        page.wait_for_function("document.getElementById('result-browser-text').textContent.includes('Retry check')", timeout=20000)
        assert page.is_hidden('#result-read') and 'EXTRACTED' in page.text_content('#upload-rows tr:first-child')
        assert __import__('re').match(r'\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$', page.text_content('#upload-rows tr:first-child td:nth-child(6)')), 'Dates are YYYY-MM-DD HH:MM:SS.'
        page.screenshot(path=str(Path(os.environ.get('INGESTION_SCREENSHOT_DIR', temp)) / 'ingestion-retry.png'), full_page=True)
        errors = [error for error in errors if 'status of 503' not in error]
        assert not errors, errors

        # Admins see whether server reading is set up.
        admin_page = browser.new_page()
        admin_page.goto(base + '/login/index.php')
        admin_page.fill('input[name=username]', 'admin')
        admin_page.fill('input[name=password]', 'admin')
        admin_page.click('button[type=submit]')
        admin_page.goto(base + '/ingestion/index.php')
        assert 'Server reading: available' in admin_page.text_content('.server-status')
        assert page.query_selector('.server-status') is None, 'Non-admins do not see the server status line.'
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
        (temp / 'fake_reader.php').write_text(FAKE_READER)
        env['INTELLIFLOW_READER_PYTHON'] = shutil.which(PHP) or PHP
        env['INTELLIFLOW_READER_SCRIPT'] = str(temp / 'fake_reader.php')
        env['INTELLIFLOW_READER_LOCK'] = str(temp / 'reader.lock')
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