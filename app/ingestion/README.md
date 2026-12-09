<!--
Purpose: Defines Team 2's initial module boundary for secure uploads and AI-assisted invoice extraction.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 2 — Ingestion and AI Engine

**Current state (week 1):** Upload, storage and PDF text reading work. `/ingestion/index.php` accepts a PDF, PNG or JPEG (checked by content, stored under a random name in `storage/uploads/`), reads a PDF's text layer in the browser with the bundled pdf.js (`public/assets/vendor/pdfjs/`), and sends only the raw text to the server, where a **mock extractor** returns contract-shaped draft values. Photos and scanned PDFs are stored but wait for OCR (Tesseract.js, week 2). The contract and API are in [CONTRACT.md](CONTRACT.md); uploads live in `INVOICE_UPLOADS` (`database/007-ingestion`). Confirming an upload into `INVOICES` is week 3.

Code map: `contract.php` (normalize and check extraction JSON), `extractor.php` (extractor interface and mock), `service.php` (storage, access rules, text submission), `api.php` (JSON API at `/ingestion/index.php/api/...`), `../views/ingestion.tpl` and `public/assets/js/ingestion.js` (page). Tests: `php tests/test_ingestion.php` and `python3 tests/test_ingestion_http.py` (browser part needs Playwright).

The team owns upload validation, server-side PDF/image handling, LLM cURL calls, and the side-by-side verification experience. Store original files below ignored `storage/uploads/`; store the normalized extraction result in `INVOICES.AI_EXTRACTION_JSON`. Use the shared Smarty layout and enforce applicable `invoices` CRUD permissions in server-side actions.

The browser may upload to your PHP endpoint, but it must never call the LLM directly or receive an API key. Treat model output as untrusted input and validate it before writing invoice fields.
