<!--
Purpose: Defines Team 2's initial module boundary for secure uploads and AI-assisted invoice extraction.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 2 — Ingestion and AI Engine

**Current state (week 2):** Upload, storage, text reading and a first real parser work. `/ingestion/index.php` accepts a PDF, PNG or JPEG (checked by content, kept permanently in `storage/uploads/<year>/<month>/week-<n>/` under a random name). The browser reads the text: pdf.js for PDFs with a text layer, Tesseract.js OCR for photos and scanned PDFs (setup: [OCR_SETUP.md](OCR_SETUP.md)), and the reading time and OCR confidence are recorded. When the browser's reading is unclear (low confidence, key values missing, totals not adding up) or fails, the page asks the server for a **second reading**: a small Python app (`tools/reader/reader.py`, RapidOCR + pypdfium2, run by `server_reader.php` with a portable Python in `tools/python`, one reading at a time) re-reads the stored original, and the better of the two readings is used. Only the raw text goes to the server, where the **rule-based parser** (`rules_extractor.php`) finds vendor, tax ID, invoice number, dates, currency, totals and line items, adding a warning for every guess. The contract and API are in [CONTRACT.md](CONTRACT.md). Confirming an upload into `INVOICES` is week 3.

Code map: `contract.php` (normalize and check extraction JSON), `extractor.php` (extractor interface and mock), `rules_extractor.php` (rule-based parser), `service.php` (storage, access rules, text submission, server re-read), `server_reader.php` (runs the Python reader; decides when a reading is unclear and which is better), `api.php` (JSON API at `/ingestion/index.php/api/...`), `../views/ingestion.tpl` and `public/assets/js/ingestion.js` (page). Tests: `php tests/test_ingestion.php` and `python3 tests/test_ingestion_http.py` (browser part needs Playwright). Reader: `tools/python/bin/python3 tools/reader/test_reader.py` and `--self-check`. Parser accuracy: `php tests/ingestion_accuracy.php` with samples in `tests/fixtures/ingestion/`.

The team owns upload validation, server-side PDF/image handling, LLM cURL calls, and the side-by-side verification experience. Store original files below ignored `storage/uploads/`; store the normalized extraction result in `INVOICES.AI_EXTRACTION_JSON`. Use the shared Smarty layout and enforce applicable `invoices` CRUD permissions in server-side actions.

The browser may upload to your PHP endpoint, but it must never call the LLM directly or receive an API key. Treat model output as untrusted input and validate it before writing invoice fields.
