"""
Purpose: Browser checks for the Ingestion page's newer features: several files at once (PDF, Word, TXT), the choice of
server reading for large batches, splitting a PDF that holds several bills, the Raw JSON of both readings, and the
review form (problems per field, save draft, confirm). Uses the server harness of tests/test_ingestion_http.py with a
SQLite stand-in for Oracle and Playwright for the browser.

@author    Team 2 (Ingestion)
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
"""
import json
import os
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))
import test_ingestion_http as harness  # noqa: E402  (reuses its PHP server and fake server reader)
import test_review_http as review_http  # noqa: E402  (Word file builder)

SCREENSHOTS = os.environ.get('INGESTION_SCREENSHOT_DIR')


def text_pdf(pages):
    """A PDF with a real text layer: one list of lines per page."""
    font = 3 + 2 * len(pages)
    objects = ['<< /Type /Catalog /Pages 2 0 R >>',
               '<< /Type /Pages /Kids [' + ' '.join(f'{3 + 2 * i} 0 R' for i in range(len(pages))) + f'] /Count {len(pages)} >>']
    for index, lines in enumerate(pages):
        stream = 'BT /F1 11 Tf 50 780 Td 15 TL ' + ' '.join(f"({line}) '" for line in lines) + ' ET'
        objects.append(f'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 {font} 0 R >> >> /Contents {4 + 2 * index} 0 R >>')
        objects.append(f'<< /Length {len(stream)} >>\nstream\n{stream}\nendstream')
    objects.append('<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>')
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


def bill(number, amount, due='Due Date: 31/12/2026'):
    return ['Acme Office Supplies Ltd', '123 Main Street, Suite 5', 'Springfield, IL 62704',
            f'Invoice No: {number}', 'Invoice Date: 01/12/2026', due,
            f'Subtotal {amount}', 'Tax 0.00', f'Total {amount} USD']


def ui_checks(base, temp):
    from playwright.sync_api import sync_playwright
    files = temp / 'ui-files'
    files.mkdir()
    (files / 'one.pdf').write_bytes(text_pdf([bill('UI-1', '100.00')]))
    (files / 'word.docx').write_bytes(review_http.word_file(bill('UI-2', '50.00')))
    (files / 'plain.txt').write_text('\n'.join(bill('UI-3', '25.00')))
    (files / 'bills.pdf').write_bytes(text_pdf([['Covering letter for two bills', 'Please pay promptly'], bill('SP-1', '10.00'), bill('SP-2', '20.00')]))
    (files / 'notes.csv').write_text('a,b\n1,2\n')
    for index in range(6):
        (files / f'big-{index}.pdf').write_bytes(text_pdf([bill(f'BIG-{index}', '5.00') + ['x' * index]]))
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        page = browser.new_page(viewport={'width': 1280, 'height': 1100})
        errors = []
        page.on('console', lambda message: errors.append(message.text) if message.type == 'error' else None)
        page.on('pageerror', lambda error: errors.append(str(error)))
        page.goto(base + '/login/index.php')
        page.fill('input[name=username]', 'admin')
        page.fill('input[name=password]', 'admin')
        page.click('button[type=submit]')
        page.goto(base + '/ingestion/index.php')
        assert page.is_visible('#workspace-screen') and 'Ingestion' in page.text_content('#workspace-screen')
        assert page.locator('.summary-card').count() == 3
        assert page.locator('.summary-card a, .summary-card button').count() == 0
        assert 'Not implemented yet' not in page.text_content('#summary-submitted')
        assert 'summary-card__value' in page.get_attribute('#summary-submitted', 'class')
        headers = page.locator('thead th').all_text_contents()
        assert headers[1] == 'Upload ID' and 'Invoice ID' not in headers, headers
        assert page.locator('#workspace-page-size option').evaluate_all('(options) => options.map((option) => option.value)') == ['10', '25', '50']
        assert page.locator('#workspace-page-size').evaluate("(element) => element.closest('.workspace-filters') !== null")
        assert page.locator('#workspace-status option').evaluate_all('(options) => options.map((option) => option.value)') == ['', 'UPLOADED', 'EXTRACTED', 'CONFIRMED', 'SUBMITTED', 'APPROVED', 'REJECTED', 'EXPORTED']
        assert page.locator('#workspace-submit-selected').inner_text() == 'Submit Selected (0)'
        assert page.is_disabled('#workspace-submit-selected')
        assert page.locator('#workspace-bulk-results').count() == 0
        assert page.query_selector('#file-input').get_attribute('multiple') is not None

        # Bulk selection is limited to five; success updates rows while failures use the workspace notice.
        bulk_page = page.context.new_page()
        bulk_page.set_viewport_size({'width': 1280, 'height': 1000})
        submitted = set()
        changed = set()
        submission_requests = []
        workspace_requests = []
        summary_requests = []

        def fulfill_json(route, payload, status=200):
            route.fulfill(status=status, content_type='application/json', body=json.dumps(payload))

        def mock_workspace(route):
            workspace_requests.append(route.request.url)
            page_number = 2 if 'page=2' in route.request.url else 1
            uploads = []
            for index in range(6):
                invoice_id = 31001 + index
                status = 'APPROVED' if invoice_id in changed else ('PENDING_APPROVAL' if invoice_id in submitted else 'EXTRACTED')
                label = 'Approved' if status == 'APPROVED' else ('Submitted' if status == 'PENDING_APPROVAL' else 'Confirmed')
                uploads.append({
                    'upload_id': 41001 + index,
                    'invoice_id': invoice_id,
                    'file_name': f'bulk-{index}.pdf',
                    'vendor': 'Bulk Vendor',
                    'uploaded_by': 'Admin',
                    'status': 'CONFIRMED',
                    'status_label': label,
                    'can_submit': status == 'EXTRACTED',
                    'reviewed': True,
                    'uploaded_at': '2026-01-01 10:00:00',
                    'invoice_number': f'BULK-{index}',
                    'upload_status': 'CONFIRMED',
                })
            uploads.extend([
                {**uploads[0], 'upload_id': 41007},
                {**uploads[0], 'upload_id': 41008, 'invoice_id': 31999, 'file_name': 'ineligible.pdf', 'can_submit': False},
            ])
            fulfill_json(route, {
                'uploads': uploads,
                'pagination': {'page': page_number, 'page_size': 10, 'total': 12, 'total_pages': 2},
            })

        def mock_submission(route):
            invoice_id = int(route.request.url.rstrip('/').split('/')[-2])
            submission_requests.append(invoice_id)
            if invoice_id == 31003:
                changed.add(invoice_id)
                fulfill_json(route, {'error': 'Invoice status changed.'}, status=409)
            else:
                submitted.add(invoice_id)
                fulfill_json(route, {
                    'invoice_id': invoice_id,
                    'upload_id': 41000 + invoice_id - 31000,
                    'status': 'PENDING_APPROVAL',
                    'status_label': 'Submitted',
                })

        def mock_summary(route):
            summary_requests.append(route.request.url)
            fulfill_json(route, {'summary': {
                'total_invoices': 8,
                'needs_review': 0,
                'submitted': len(submitted),
            }})

        bulk_page.route('**/ingestion/index.php/api/workspace*', mock_workspace)
        bulk_page.route('**/ingestion/index.php/api/invoices/*/submit', mock_submission)
        bulk_page.route('**/ingestion/index.php/api/summary', mock_summary)
        bulk_page.goto(base + '/ingestion/index.php')
        bulk_page.wait_for_function("document.querySelectorAll('#invoice-rows .workspace-row-select:not(:disabled)').length === 6")
        bulk_page.locator('#select-page').check()
        assert bulk_page.locator('#invoice-rows .workspace-row-select:checked').count() == 5
        assert bulk_page.text_content('#workspace-selection-limit').find('maximum of 5') >= 0
        bulk_page.locator('#invoice-rows .workspace-row-select').nth(5).check()
        assert bulk_page.locator('#invoice-rows .workspace-row-select:checked').count() == 5
        assert bulk_page.locator('#workspace-submit-selected').inner_text() == 'Submit Selected (5)'
        assert bulk_page.locator('#invoice-rows .workspace-row-select').nth(6).is_disabled()
        assert bulk_page.locator('#invoice-rows .workspace-row-select').nth(7).is_disabled()
        bulk_page.once('dialog', lambda dialog: dialog.accept())
        bulk_page.click('#workspace-submit-selected')
        bulk_page.wait_for_function("document.getElementById('ingestion-message').textContent.includes('1 of 5 selected invoices could not be submitted.')")
        assert len(submission_requests) == 5 and len(set(submission_requests)) == 5, submission_requests
        assert 31006 not in submission_requests
        assert bulk_page.locator('#workspace-bulk-results').count() == 0
        assert 'Upload #41003' in bulk_page.text_content('#ingestion-message')
        assert bulk_page.locator('#workspace-submit-selected').inner_text() == 'Submit Selected (0)'
        assert bulk_page.is_disabled('#workspace-submit-selected')
        assert bulk_page.locator('#invoice-rows .workspace-row-select:checked').count() == 0
        assert len(workspace_requests) >= 2 and len(summary_requests) >= 2
        bulk_page.locator('#invoice-rows .workspace-row-select').nth(5).check()
        assert bulk_page.locator('#workspace-selection-count').inner_text() == '1 invoice selected'
        with bulk_page.expect_response(lambda response: '/api/workspace' in response.url):
            bulk_page.fill('#workspace-search', 'clear selection')
        assert bulk_page.locator('#workspace-selection-count').inner_text() == '0 invoices selected'
        bulk_page.locator('#invoice-rows .workspace-row-select').nth(5).check()
        with bulk_page.expect_response(lambda response: '/api/workspace' in response.url):
            bulk_page.select_option('#workspace-status', 'CONFIRMED')
        assert bulk_page.locator('#workspace-selection-count').inner_text() == '0 invoices selected'
        bulk_page.locator('#invoice-rows .workspace-row-select').nth(5).check()
        with bulk_page.expect_response(lambda response: '/api/workspace' in response.url):
            bulk_page.select_option('#workspace-page-size', '25')
        assert bulk_page.locator('#workspace-selection-count').inner_text() == '0 invoices selected'
        bulk_page.locator('#invoice-rows .workspace-row-select').nth(5).check()
        with bulk_page.expect_response(lambda response: '/api/workspace' in response.url):
            bulk_page.click('#workspace-next')
        assert bulk_page.locator('#workspace-selection-count').inner_text() == '0 invoices selected'
        bulk_page.locator('#invoice-rows .workspace-row-select').nth(5).check()
        bulk_page.once('dialog', lambda dialog: dialog.accept())
        bulk_page.click('#workspace-submit-selected')
        bulk_page.wait_for_function("document.getElementById('summary-submitted').textContent === '5'")
        assert bulk_page.is_hidden('#ingestion-message')
        assert 'Submitted' in bulk_page.locator('#invoice-rows tr').nth(5).text_content()
        assert bulk_page.locator('#workspace-bulk-results').count() == 0
        bulk_page.close()

        # A file type that is not accepted stops the whole batch before anything is uploaded.
        page.click('#open-upload-modal')
        page.set_input_files('#file-input', [str(files / 'one.pdf'), str(files / 'notes.csv')])
        page.wait_for_function("document.getElementById('ingestion-message').textContent.includes('notes.csv')")
        assert page.is_hidden('#batch'), 'Nothing was uploaded.'

        # Three files of three kinds at once: one progress row each; the last one is shown.
        page.set_input_files('#file-input', [str(files / 'one.pdf'), str(files / 'word.docx'), str(files / 'plain.txt')])
        assert page.locator('#selected-files li').count() == 3
        page.click('#upload-start')
        page.wait_for_function("document.getElementById('ingestion-message').textContent.includes('3 of 3 files uploaded')", timeout=30000)
        states = page.locator('#batch-rows .batch__state').all_text_contents()
        assert len(states) == 3 and all('EXTRACTED' in state for state in states), states
        page.wait_for_function("document.getElementById('summary-total').textContent === '3' && document.getElementById('summary-needs-review').textContent === '3' && document.getElementById('summary-submitted').textContent === '0'")
        assert page.locator('#tab-browser-text, #tab-server-text').count() == 0
        assert page.locator('#tab-original, #tab-json').count() == 2
        page.locator('#batch-rows tr').nth(1).locator('button').click()
        page.wait_for_function("new URLSearchParams(location.search).has('upload_id')")
        assert 'word.docx' in page.text_content('#result-title') and 'Read exactly on the server (Word file)' in page.text_content('#result-read-info')
        page.wait_for_function("document.getElementById('result-title').textContent.includes('word.docx')")
        assert 'Word file cannot be shown here' in page.text_content('#result-preview') and 'UI-2' in page.text_content('#result-preview')
        assert page.is_hidden('#result-server-read') and page.is_hidden('#result-read'), 'Word files are never re-read.'

        # The review form: the draft comes from the extraction, the vendor is matched, problems sit next to fields.
        page.wait_for_selector('#review:not([hidden])')
        page.wait_for_function("document.querySelector('#review-form [name=invoice_number]').value === 'UI-2'")
        assert page.input_value('#review-form [name=vendor_id]') == '1001', 'The vendor is matched by name.'
        assert page.input_value('#review-form [name=location]') == '123 Main Street, Suite 5, Springfield, IL 62704'
        assert page.input_value('#review-form [name=invoice_date]') == '2026-12-01' and page.input_value('#review-form [name=total]') == '50.00'
        assert 'Line 1 needs a GL account.' in page.text_content('#review-problems')
        assert page.get_attribute('#review-lines [data-line-field=gl_account_id]', 'aria-invalid') == 'true'
        assert 'Needs attention' in page.text_content('#review-state')
        page.select_option('#review-lines [data-line-field=gl_account_id]', '2001')
        page.fill('#review-lines [data-line-field=project_code]', 'PRJ-104')
        page.fill('#review-form [name=location]', 'Corrected location, Suite 6, Portland, OR 97201')
        page.fill('#review-form [name=due_date]', '')
        assert 'Unsaved changes' in page.text_content('#review-saved')
        page.click('#review-save')
        page.wait_for_function("document.getElementById('review-saved').textContent.startsWith('Draft saved')")
        assert page.input_value('#review-form [name=location]') == 'Corrected location, Suite 6, Portland, OR 97201'
        assert 'Due date is required.' in page.text_content('#review-problems') and 'GL account' not in page.text_content('#review-problems')
        page.click('#review-confirm')
        page.wait_for_function("document.querySelector('#review-form [name=due_date] + .hint + .field-problem, #review-form [name=due_date] + .field-problem') !== null")
        page.fill('#review-form [name=due_date]', '2026-12-31')
        page.click('#review-confirm')
        page.wait_for_function("document.getElementById('review-title').textContent.startsWith('Confirmed as invoice #')", timeout=15000)
        assert page.is_disabled('#review-form [name=invoice_number]') and page.is_hidden('#review-confirm'), 'A confirmed review is read-only.'
        assert page.is_visible('#review-submit'), 'A confirmed invoice in EXTRACTED can be submitted.'
        page.once('dialog', lambda dialog: dialog.accept())
        page.click('#review-submit')
        page.wait_for_function("document.getElementById('review-state').textContent === 'Submitted'")
        page.wait_for_function("document.getElementById('summary-submitted').textContent === '1'")
        assert page.is_hidden('#review-submit') and 'submitted for approval' in page.text_content('#review-submit-message').lower()
        page.click('#back-to-invoices')
        page.fill('#workspace-search', 'word.docx')
        page.wait_for_function("document.getElementById('invoice-rows').textContent.includes('word.docx')")
        assert page.locator('#invoice-rows tr').first.text_content().find('Reviewed') >= 0
        assert page.locator('#invoice-rows tr').first.locator('td').nth(1).text_content() != '—'
        page.wait_for_function("document.getElementById('summary-total').textContent === '3' && document.getElementById('summary-needs-review').textContent === '2' && document.getElementById('summary-submitted').textContent === '1'")
        if SCREENSHOTS:
            page.locator('#workspace-screen').screenshot(path=os.path.join(SCREENSHOTS, 'ui-workspace.png'))

        # A View opens read-only; the detail screen's explicit Edit action enables the existing review controls.
        page.fill('#workspace-search', 'plain.txt')
        page.wait_for_function("document.getElementById('invoice-rows').textContent.includes('plain.txt')")
        page.locator('#invoice-rows tr button').first.click()
        page.wait_for_selector('#review:not([hidden])')
        assert page.is_disabled('#review-form [name=vendor_id]')
        page.click('#edit-invoice-detail')
        page.wait_for_function("document.querySelector('#review-form [name=vendor_id]').disabled === false")
        page.select_option('#review-form [name=vendor_id]', '1002')
        assert 'Unsaved changes' in page.text_content('#review-saved')
        page.select_option('#review-form [name=vendor_id]', '1001')
        page.click('#review-save')
        page.wait_for_function("document.getElementById('review-saved').textContent.startsWith('Draft saved')")
        page.click('#back-to-invoices')
        page.click('#clear-workspace-filters')

        # A PDF holding two bills (after a covering letter): pages are kept apart, a split is proposed and done.
        page.click('#open-upload-modal')
        page.set_input_files('#file-input', str(files / 'bills.pdf'))
        page.click('#upload-start')
        page.wait_for_function("document.getElementById('ingestion-message').textContent.includes('1 of 1 files uploaded')", timeout=30000)
        parent_state = page.locator('#batch-rows .batch__state').first.text_content()
        parent_id = int(parent_state.split()[0].lstrip('#'))
        page.locator('#batch-rows tr button').click()
        page.wait_for_selector('#split-panel:not([hidden])', timeout=20000)
        assert '2 bills found in this 3-page PDF' in page.text_content('#split-title')
        assert [page.input_value(f'#split-rows tr:nth-child({row}) [data-field={field}]') for row in (1, 2) for field in ('page_from', 'page_to')] == ['1', '2', '3', '3']
        assert 'SP-1' in page.text_content('#result-fields')
        assert 'SP-2' in page.text_content('#split-rows')
        if SCREENSHOTS:
            page.locator('#result').screenshot(path=os.path.join(SCREENSHOTS, 'ui-split-proposal.png'))
        page.click('#split-button')
        page.wait_for_function("document.getElementById('result-title').textContent.includes('bills (pages 1-2).pdf')", timeout=15000)
        assert 'pages 1–2' in page.text_content('#result-parent')
        page.wait_for_selector('#result-preview canvas')
        assert [canvas.get_attribute('data-page') for canvas in page.query_selector_all('#result-preview canvas')] == ['1', '2'], 'Only the bill\'s own pages are shown.'
        initial_width = page.locator('#result-preview canvas').first.evaluate('(canvas) => canvas.getBoundingClientRect().width')
        page.click('#preview-zoom-in')
        page.wait_for_function(
            '(width) => { const canvas = document.querySelector("#result-preview canvas"); return document.getElementById("preview-zoom-level").value === "125" && canvas && canvas.getBoundingClientRect().width > width; }',
            arg=initial_width,
        )
        page.click('#preview-zoom-out')
        page.wait_for_function("document.getElementById('preview-zoom-level').value === '100'")
        page.select_option('#preview-zoom-level', '150')
        page.wait_for_function(
            "document.getElementById('preview-zoom-level').value === '150' && document.querySelector('#result-preview canvas').style.width === '150%'"
        )
        page.wait_for_function("document.querySelector('#review-form [name=invoice_number]').value === 'SP-1'")
        page.goto(f'{base}/ingestion/index.php?upload_id={parent_id}')
        page.wait_for_function("document.getElementById('split-done').hidden === false")
        page.click('#back-to-invoices')

        # Six PDFs at once: the page offers server reading; chosen, the server reads them one by one.
        page.click('#open-upload-modal')
        page.set_input_files('#file-input', [str(files / f'big-{index}.pdf') for index in range(6)])
        page.click('#upload-start')
        page.wait_for_selector('#batch-choice:not([hidden])')
        assert '6 files' in page.text_content('#batch-choice-text')
        page.click('#batch-server')
        page.wait_for_function("document.getElementById('ingestion-message').textContent.includes('6 of 6 files uploaded')", timeout=60000)
        assert page.locator('#batch-rows tr').count() == 6
        page.locator('#batch-rows tr button').first.click()
        page.wait_for_function("document.getElementById('result-read-info').textContent.includes('Server: OCR (RapidOCR)')")
        assert 'Browser:' not in page.text_content('#result-read-info')
        if SCREENSHOTS:
            page.screenshot(path=os.path.join(SCREENSHOTS, 'ui-batch.png'), full_page=True)
        page.click('#back-to-invoices')
        page.click('#open-upload-modal')
        page.set_input_files('#file-input', [str(files / f'big-{index}.pdf') for index in range(6)])
        page.click('#upload-start')
        page.wait_for_selector('#batch-choice:not([hidden])')
        page.click('#batch-cancel')
        page.wait_for_function("document.getElementById('batch-choice').hidden")

        errors = [error for error in errors if 'status of 503' not in error and 'status of 422' not in error]
        assert not errors, errors
        browser.close()
    print('  Ingestion page checks passed (batch, Word/TXT, review, split, server batch).')


def main():
    harness.api_checks = lambda base, temp: None
    harness.browser_checks = ui_checks
    harness.main()


if __name__ == '__main__':
    main()
