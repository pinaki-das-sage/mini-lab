"""
Purpose: Browser checks for the Ingestion page's newer features: several files at once (PDF, Word, TXT), the choice of
server reading for large batches, splitting a PDF that holds several bills, the Raw JSON of both readings, and the
review form (problems per field, save draft, confirm). Uses the server harness of tests/test_ingestion_http.py with a
SQLite stand-in for Oracle and Playwright for the browser.

@author    Team 2 (Ingestion)
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
"""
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
        assert page.get_by_text('Submit Selected').count() == 0
        assert page.query_selector('#file-input').get_attribute('multiple') is not None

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
        page.click('#back-to-invoices')
        page.fill('#workspace-search', 'word.docx')
        page.wait_for_function("document.getElementById('invoice-rows').textContent.includes('word.docx')")
        assert page.locator('#invoice-rows tr').first.text_content().find('Reviewed') >= 0
        assert page.locator('#invoice-rows tr').first.locator('td').nth(1).text_content() != '—'
        page.wait_for_function("document.getElementById('summary-total').textContent === '3' && document.getElementById('summary-needs-review').textContent === '2'")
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
