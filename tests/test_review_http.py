"""
Purpose: HTTP checks for Team 2's review endpoints (lookups, review draft, confirm), using the server harness of
tests/test_ingestion_http.py with a SQLite stand-in for Oracle. Runs without a browser.

@author    Team 2 (Ingestion)
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
"""
import io
import sqlite3
import sys
import zipfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import test_ingestion_http as harness  # noqa: E402  (reuses its PHP server, sessions and request helper)

request = harness.request


def review_checks(base, temp):
    api = base + '/ingestion/index.php/api'
    admin, admin_csrf = harness.sign_in(base, 'admin', 'admin')
    anonymous = harness.new_session()

    # Lookups: active vendors and GL accounts only.
    status, data, _ = request(admin, api + '/lookups')
    assert status == 200, (status, data)
    assert [v['name'] for v in data['vendors']] == ['Acme Office Supplies Ltd', 'Server Read Supplies Ltd'], data
    assert [a['number'] for a in data['gl_accounts']] == ['6100', '6200'], data
    status, _, _ = request(anonymous, api + '/lookups')
    assert status == 401, status
    status, _, _ = request(admin, api + '/lookups', 'POST', {}, csrf=admin_csrf)
    assert status == 405, status

    # A text invoice is extracted at upload; its review draft starts from the extraction, vendor matched by name.
    text = (b'Acme Office Supplies Ltd\n123 Main Street, Suite 5\nSpringfield, IL 62704\n'
            b'Invoice No: REV-1\nInvoice Date: 01/12/2026\nDue Date: 31/12/2026\n'
            b'Subtotal 100.00\nTax 8.00\nTotal 108.00 USD\n')
    status, data, _ = request(admin, api + '/uploads', 'POST', csrf=admin_csrf, files={'file': ('rev-1.txt', text, 'text/plain')})
    assert status == 201 and data['upload']['status'] == 'EXTRACTED', (status, data)
    upload_id = data['upload']['id']
    status, data, _ = request(admin, api + '/summary')
    assert status == 200 and data['summary'] == {'total_invoices': 1, 'needs_review': 1, 'submitted': 0}, (status, data)
    status, data, _ = request(admin, api + '/workspace?page=1&page_size=10')
    assert status == 200 and data['pagination']['total'] == 1, (status, data)
    assert data['uploads'][0]['invoice_id'] is None and data['uploads'][0]['upload_id'] == upload_id, data
    assert data['uploads'][0]['status'] == 'EXTRACTED' and data['uploads'][0]['status_label'] == 'Extracted'
    assert data['uploads'][0]['reviewed'] is False and data['uploads'][0]['can_submit'] is False, data
    status, data, _ = request(admin, api + '/workspace?search=REV-1&status=EXTRACTED')
    assert status == 200 and len(data['uploads']) == 1, (status, data)
    status, data, _ = request(admin, api + '/workspace?status=PENDING_APPROVAL')
    assert status == 422, (status, data)
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}/review')
    assert status == 200 and data['source'] == 'extraction', (status, data)
    draft = data['review']
    assert draft['vendor_id'] == 1001 and data['vendor_suggestion']['matched_by'] == 'name', data
    assert draft['location'] == '123 Main Street, Suite 5, Springfield, IL 62704', draft
    assert draft['invoice_number'] == 'REV-1' and draft['total'] == '108.00' and len(draft['lines']) == 1, draft
    assert not data['can_confirm'] and any(p['field'] == 'lines[1].gl_account_id' for p in data['problems']), data

    # Saving needs PUT with the CSRF token; malformed values come back as 422 with a problem per field.
    draft['lines'][0]['gl_account_id'] = 2001
    draft['location'] = 'Corrected location, Suite 6, Portland, OR 97201'
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}/review', 'PUT', draft)
    assert status == 403 and 'CSRF' in data['error'], (status, data)
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}/review', 'PUT', {**draft, 'invoice_date': '01/12/2026'}, csrf=admin_csrf)
    assert status == 422 and data['problems'][0]['field'] == 'invoice_date', (status, data)
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}/review', 'PUT', draft, csrf=admin_csrf)
    assert status == 200 and data['source'] == 'saved' and data['can_confirm'] and data['problems'] == [], (status, data)
    status, data, _ = request(admin, api + '/workspace?search=REV-1')
    assert status == 200 and data['uploads'][0]['reviewed'] is True, (status, data)

    # Confirming: incomplete is 422 with problems; complete is 201 with the new invoice.
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}/confirm', 'POST', {**draft, 'due_date': None}, csrf=admin_csrf)
    assert status == 422 and data['problems'][0]['field'] == 'due_date', (status, data)
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}/confirm', 'POST', draft, csrf=admin_csrf)
    assert status == 201 and data['invoice_id'] == 3000 and data['upload']['status'] == 'CONFIRMED', (status, data)
    status, data, _ = request(admin, api + '/summary')
    assert status == 200 and data['summary'] == {'total_invoices': 1, 'needs_review': 0, 'submitted': 0}, (status, data)
    status, data, _ = request(admin, api + f'/workspace?search={upload_id}')
    assert status == 200 and len(data['uploads']) == 1 and data['uploads'][0]['invoice_id'] == 3000, (status, data)
    assert data['uploads'][0]['status'] == 'CONFIRMED' and data['uploads'][0]['status_label'] == 'Confirmed', data
    assert data['uploads'][0]['reviewed'] is True and data['uploads'][0]['can_submit'] is True, data
    status, _, _ = request(anonymous, api + '/invoices/3000/submit', 'POST', {}, csrf=admin_csrf)
    assert status == 401, status
    status, data, _ = request(admin, api + '/invoices/3000/submit', 'POST', {})
    assert status == 403 and 'CSRF' in data['error'], (status, data)
    status, data, _ = request(admin, api + '/invoices/3000/submit', 'POST', {}, csrf=admin_csrf)
    assert status == 200 and data == {
        'invoice_id': 3000,
        'upload_id': upload_id,
        'status': 'PENDING_APPROVAL',
        'status_label': 'Submitted',
    }, (status, data)
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}')
    assert status == 200 and data['upload']['status'] == 'CONFIRMED', (status, data)
    status, data, _ = request(admin, api + '/summary')
    assert status == 200 and data['summary']['submitted'] == 1, (status, data)
    status, data, _ = request(admin, api + f'/workspace?search={upload_id}')
    assert status == 200 and data['uploads'][0]['status_label'] == 'Submitted', (status, data)
    assert data['uploads'][0]['can_submit'] is False, data
    status, data, _ = request(admin, api + '/invoices/3000/submit', 'POST', {}, csrf=admin_csrf)
    assert status == 409, (status, data)
    with sqlite3.connect(temp / 'test.sqlite') as database:
        logs = database.execute('SELECT ACTION_TYPE, APPROVAL_LEVEL, MODIFIED_BY FROM APPROVAL_LOGS WHERE INVOICE_ID = 3000').fetchall()
    assert logs == [('SUBMITTED', 1, 'admin')], logs
    with sqlite3.connect(temp / 'test.sqlite') as database:
        database.execute("UPDATE INVOICES SET STATUS = 'REJECTED' WHERE INVOICE_ID = 3000")
    status, data, _ = request(admin, api + f'/workspace?search={upload_id}')
    assert status == 200 and data['uploads'][0]['can_resubmit'] is True and data['uploads'][0]['can_submit'] is False, (status, data)
    status, data, _ = request(admin, api + '/invoices/3000/resubmit', 'POST', {})
    assert status == 403 and 'CSRF' in data['error'], (status, data)
    status, data, _ = request(admin, api + '/invoices/3000/resubmit', 'POST', {}, csrf=admin_csrf)
    assert status == 200 and data == {
        'invoice_id': 3000,
        'upload_id': upload_id,
        'status': 'PENDING_APPROVAL',
        'status_label': 'Submitted',
    }, (status, data)
    with sqlite3.connect(temp / 'test.sqlite') as database:
        logs = database.execute('SELECT ACTION_TYPE, APPROVAL_LEVEL, MODIFIED_BY FROM APPROVAL_LOGS WHERE INVOICE_ID = 3000 ORDER BY APPROVAL_LOG_ID').fetchall()
    assert logs == [('SUBMITTED', 1, 'admin'), ('SUBMITTED', 1, 'admin')], logs
    status, data, _ = request(admin, api + '/invoices/3000/resubmit')
    assert status == 405, (status, data)
    status, data, _ = request(admin, api + '/invoices/999999/submit', 'POST', {}, csrf=admin_csrf)
    assert status == 404, (status, data)
    for invoice_status, expected_label, filter_value in [
        ('PENDING_APPROVAL', 'Submitted', 'SUBMITTED'),
        ('APPROVED', 'Approved', 'APPROVED'),
        ('REJECTED', 'Rejected', 'REJECTED'),
        ('EXPORTED', 'Exported', 'EXPORTED'),
    ]:
        with sqlite3.connect(temp / 'test.sqlite') as database:
            database.execute('UPDATE INVOICES SET STATUS = ? WHERE INVOICE_ID = 3000', (invoice_status,))
        status, data, _ = request(admin, api + f'/workspace?search={upload_id}&status={filter_value}')
        assert status == 200 and len(data['uploads']) == 1, (status, data)
        assert data['uploads'][0]['status_label'] == expected_label, (invoice_status, data)
        status, data, _ = request(admin, api + '/summary')
        expected_submitted = 1 if invoice_status == 'PENDING_APPROVAL' else 0
        assert status == 200 and data['summary']['submitted'] == expected_submitted, (invoice_status, data)
    status, data, _ = request(admin, api + '/workspace/invoices/3000')
    assert status == 200 and data['invoice']['INVOICE_NUMBER'] == 'REV-1', (status, data)
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}/confirm', 'POST', draft, csrf=admin_csrf)
    assert status == 422 and 'already confirmed as invoice #3000' in data['error'], (status, data)
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}/review')
    assert status == 200 and data['invoice_id'] == 3000 and not data['can_confirm'], (status, data)
    status, data, _ = request(admin, f'{api}/uploads/999999/review')
    assert status == 404, (status, data)
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}/review', 'DELETE', csrf=admin_csrf)
    assert status == 405, (status, data)

    with sqlite3.connect(temp / 'test.sqlite') as database:
        database.execute(
            "INSERT INTO INVOICES (INVOICE_ID, VENDOR_ID, INVOICE_NUMBER, INVOICE_DATE, CURRENCY_CODE, "
            "SUBTOTAL_AMOUNT, TAX_AMOUNT, TOTAL_AMOUNT, STATUS, SOURCE_FILENAME) "
            "VALUES (3900, 1001, 'ORPHAN-1', '2026-12-01', 'USD', 20, 0, 20, 'PENDING_APPROVAL', 'legacy.pdf')"
        )
    status, data, _ = request(admin, api + '/workspace?search=ORPHAN-1')
    assert status == 200 and data['uploads'] == [], (status, data)
    status, data, _ = request(admin, api + '/summary')
    assert status == 200 and data['summary'] == {'total_invoices': 1, 'needs_review': 0, 'submitted': 0}, (status, data)
    status, data, _ = request(admin, api + '/workspace/invoices/3900')
    assert status == 200 and data['invoice']['STATUS'] == 'PENDING_APPROVAL', (status, data)
    with sqlite3.connect(temp / 'test.sqlite') as database:
        database.execute('UPDATE INVOICE_UPLOADS SET INVOICE_ID = NULL WHERE UPLOAD_ID = ?', (upload_id,))
    status, data, _ = request(admin, api + f'/workspace?search=REV-1&status=CONFIRMED')
    assert status == 200 and data['uploads'][0]['status_label'] == 'Confirmed', (status, data)
    with sqlite3.connect(temp / 'test.sqlite') as database:
        database.execute('UPDATE INVOICE_UPLOADS SET STATUS = ? WHERE UPLOAD_ID = ?', ('DISCARDED', upload_id))
    status, data, _ = request(admin, api + '/summary')
    assert status == 200 and data['summary'] == {'total_invoices': 0, 'needs_review': 0, 'submitted': 0}, (status, data)
    status, data, _ = request(admin, api + '/workspace?search=REV-1')
    assert status == 200 and data['uploads'] == [], (status, data)


def word_file(paragraphs):
    """A minimal .docx: one paragraph per line."""
    body = ''.join(f'<w:p><w:r><w:t xml:space="preserve">{line}</w:t></w:r></w:p>' for line in paragraphs)
    buffer = io.BytesIO()
    with zipfile.ZipFile(buffer, 'w', zipfile.ZIP_DEFLATED) as archive:
        archive.writestr('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>')
        archive.writestr('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document '
                         'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>' + body + '</w:body></w:document>')
    return buffer.getvalue()


def docx_and_split_checks(base):
    api = base + '/ingestion/index.php/api'
    admin, csrf = harness.sign_in(base, 'admin', 'admin')
    docx_mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'

    # A Word invoice is read on the server at upload.
    word = word_file(['Acme Office Supplies Ltd', 'Invoice No: WORD-1', 'Invoice Date: 01/12/2026', 'Total 45.00 USD'])
    status, data, _ = request(admin, api + '/uploads', 'POST', csrf=csrf, files={'file': ('bill.docx', word, docx_mime)})
    assert status == 201 and data['upload']['text_source'] == 'docx' and data['upload']['extraction']['invoice_number'] == 'WORD-1', (status, data)
    status, data, _ = request(admin, api + '/uploads', 'POST', csrf=csrf, files={'file': ('bill.pdf', word, 'application/pdf')})
    assert status == 422 and 'Word (.docx)' in data['error'], (status, data)

    # A PDF holding two bills: the reading keeps page breaks, a split is proposed, and splitting makes two uploads.
    pdf = harness.make_pdf(['Two bills in one file'])
    status, data, _ = request(admin, api + '/uploads', 'POST', csrf=csrf, files={'file': ('two-bills.pdf', pdf, 'application/pdf')})
    assert status == 201, (status, data)
    upload_id = data['upload']['id']
    pages = 'Acme Office Supplies Ltd\nInvoice No: P-1\nTotal 10.00 USD\fAcme Office Supplies Ltd\nInvoice No: P-2\nTotal 20.00 USD'
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}/text', 'POST', {'text': pages, 'source': 'pdf_text'}, csrf=csrf)
    assert status == 200 and [b['invoice_number'] for b in data['upload']['bill_split']['bills']] == ['P-1', 'P-2'], (status, data)
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}/split', 'POST', {'bills': [{'page_from': 2, 'page_to': 1}]}, csrf=csrf)
    assert status == 422, (status, data)
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}/split', 'POST', csrf=csrf)
    assert status == 201 and data['upload']['status'] == 'SPLIT' and len(data['bills']) == 2, (status, data)
    second = data['bills'][1]
    assert second['page_from'] == 2 and second['extraction']['invoice_number'] == 'P-2', second
    status, body, headers = request(admin, f"{api}/uploads/{second['id']}/document")
    assert status == 200 and body == pdf and 'application/pdf' in headers.get('Content-Type', ''), (status, headers)
    status, data, _ = request(admin, f'{api}/uploads/{upload_id}/split', 'POST', {}, csrf=csrf)
    assert status == 422, (status, data)


def main():
    harness.api_checks = lambda base, temp: (review_checks(base, temp), docx_and_split_checks(base))
    harness.browser_checks = lambda base, temp: None
    harness.main()
    print('Review, Word and split HTTP checks passed (SQLite stand-in; Oracle not exercised).')


if __name__ == '__main__':
    main()
