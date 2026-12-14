<!--
Purpose: Defines Team 2's extraction JSON contract (v1) and the ingestion HTTP API shared with Team 2's browser code and other teams.
@author    Team 2 (Ingestion)
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Ingestion contract v1

Status: **draft for team agreement**. Change the version number when a field is renamed, removed or changes meaning.

## Pipeline

```text
Browser                                   Server (PHP)
-------                                   ------------
choose file ──── POST /api/uploads ─────▶ validate type/size, store file, INVOICE_UPLOADS row (UPLOADED)
PDF with text layer: pdf.js reads text
image / scanned PDF: Tesseract.js OCR in the browser
raw text ─────── POST /api/uploads/{id}/text ─▶ extractor turns text into contract JSON,
                                                validator lists issues, row becomes EXTRACTED
unclear reading ─ POST /api/uploads/{id}/server-read ─▶ Python reader (RapidOCR) re-reads the stored original,
                                                same extractor, keeps whichever reading is better
review screen ◀─ contract JSON + issues
confirmed values ─ POST /api/uploads/{id}/confirm (week 3) ─▶ INVOICES + INVOICE_ITEMS, PENDING_REVIEW
```

Clear documents are read in the browser only. A reading is **unclear** when the extraction failed, OCR confidence is under 60%, fewer than 20 characters were found, two or more of vendor / invoice number / invoice date / total are missing, or the totals do not add up (`ReadingQuality::unclearReasons`). The page then asks the server for a second reading automatically; the server also reads the stored original when the browser could not read it at all. The server never replaces a reading blindly: the one with more values found, then fewer errors, then clearly (over 5 points) higher confidence is used (`ReadingQuality::serverIsBetter`); both are kept.

The browser only ever sends **raw text**. Field values are always produced and validated on the server, so a modified browser cannot submit "trusted" fields.

## Extraction JSON (stored in `INVOICE_UPLOADS.EXTRACTION_JSON`)

```json
{
  "contract_version": "1",
  "extractor": "mock",
  "vendor": { "name": "Acme Supplies Ltd", "tax_id": "GSTIN-29ABCDE1234F1Z5" },
  "invoice_number": "INV-1042",
  "invoice_date": "2026-12-01",
  "due_date": "2026-12-31",
  "currency": "USD",
  "subtotal": "100.00",
  "tax": "8.00",
  "total": "108.00",
  "lines": [
    { "line_number": 1, "description": "Paper, A4", "quantity": "2", "unit_price": "50.00", "amount": "100.00" }
  ],
  "confidence": 87.5,
  "issues": [
    { "field": "due_date", "severity": "error", "message": "Due date is before the invoice date." }
  ]
}
```

| Field | Type | Rule |
| --- | --- | --- |
| `contract_version` | string | Always `"1"` for this version. |
| `extractor` | string | Which extractor produced it: `rules` (rule-based parser, default) or `mock` (fixed sample values), set by `INTELLIFLOW_EXTRACTOR`. |
| `vendor.name`, `vendor.tax_id` | string or null | Free text; matched to `VENDORS` later (week 3). |
| `invoice_number` | string or null | Required before confirmation; max 100 characters. |
| `invoice_date`, `due_date` | `YYYY-MM-DD` or null | Invoice date required; due date must not be earlier. |
| `currency` | 3 upper-case letters or null | Required before confirmation. |
| `subtotal`, `tax`, `total` | decimal **string**, 2 places, or null | Never floats. Non-negative. `total` must equal `subtotal + tax` exactly (database rule). |
| `lines[]` | array | Each line: description (required, max 1000 chars), quantity > 0, unit price ≥ 0, amount ≥ 0. Quantity and unit price allow 4 decimal places. |
| `confidence` | number 0–100 or null | OCR/extractor confidence; becomes `INVOICES.EXTRACTION_CONFIDENCE`. |
| `issues[]` | array | Added by the server validator. `error` blocks confirmation; `warning` is shown to the reviewer. |

Extraction never fails because a value is missing or wrong: the value becomes `null` (or stays as read) and an issue explains it, so the reviewer can fix it. Only a malformed extractor result (wrong shape) is a hard failure.

## HTTP API

Base URL: `{APP_BASE_PATH}/ingestion/index.php/api`. Session cookie required (same login as the rest of the app). Every `POST` needs the `X-CSRF-Token` header with the session's CSRF token. Errors are `{"error": "message"}`.

| Method and path | Permission | Request | Response |
| --- | --- | --- | --- |
| `GET /uploads` | `invoices` read | — | `{"uploads": [Upload…]}` — latest 50; non-admins see only their own. |
| `POST /uploads` | `invoices` create | multipart form, field `file` (PDF, PNG or JPEG, max `INTELLIFLOW_UPLOAD_MAX_BYTES`, default 10 MB) | `201 {"upload": Upload, "duplicate_of": id or null}` |
| `GET /uploads/{id}` | `invoices` read, own upload or admin | — | `{"upload": Upload}` including the detailed text fields |
| `POST /uploads/{id}/text` | `invoices` create, own upload or admin | JSON `{"text": "...", "source": "pdf_text" or "ocr", "confidence": 0–100 or null, "read_ms": whole ms 0–600000 or null}`; text max 30,000 bytes | `{"upload": Upload}` with `status` `EXTRACTED`, `extraction`, and detailed text fields |
| `POST /uploads/{id}/server-read` | `invoices` create, own upload or admin; status `UPLOADED` or `EXTRACTED` | no body | `{"upload": Upload}` with `server_reading` and detailed text fields. A failed reading is `200` with `server_reading.error` set. `503 {"error", "retry": true}` with `Retry-After: 5` when the server is busy with another document (one at a time); `503 {"error", "retry": false}` when the reader is not set up. Takes 1–10 s. |
| `GET /uploads/{id}/document` | `invoices` read, own upload or admin | — | The original file, shown inline. Team 3 can link to this for approvers. |
| `POST /uploads/{id}/confirm` | — | **Week 3**, not built yet | — |

`Upload` object:

```json
{
  "id": 12, "original_filename": "acme-1042.pdf", "mime_type": "application/pdf",
  "size_bytes": 48211, "sha256": "…", "status": "EXTRACTED",
  "text_source": "pdf_text", "ocr_confidence": null, "read_ms": 86,
  "extraction": { …contract… }, "error": null, "invoice_id": null,
  "uploaded_by": 3, "created_at": "…",
  "browser_text": "…only on detailed responses…", "server_text": null,
  "raw_text": "…text for the selected reading…",
  "reading_choice": "browser",
  "server_reading": { "source": "ocr", "confidence": 93.2, "read_ms": 1840, "error": null, "read_at": "…", "used": false },
  "unclear_reasons": ["OCR confidence is low (41%)."], "needs_server_read": false
}
```

Detailed responses (`GET /uploads/{id}`, `POST /uploads/{id}/text`, and `POST /uploads/{id}/server-read`) include `browser_text` and `server_text` separately when available. They are `null` until that reading has produced text. `raw_text` and `extraction` remain those of the selected reading (`reading_choice` `browser` or `server`) for compatibility. The browser's `text_source`, `ocr_confidence` and `read_ms` stay on record either way. `server_reading` is `null` until the server has attempted a reading. `unclear_reasons` and `needs_server_read` come with detailed responses.

`read_ms` is how long the browser took to read the text (pdf.js parsing, or OCR in week 2), excluding the one-time download of the library. It is measured by the browser, so it is shown for information only.

## Stored originals

Every uploaded file is kept on the server permanently, unchanged, so it can be compared against in case of a dispute. Its SHA-256 hash is recorded at upload, which proves later that the file has not changed. Files are stored as `storage/uploads/<year>/<month>/week-<n>/<random 32 hex>.<pdf|png|jpg>`, where week-1 is days 1–7 of the month, week-2 days 8–14, up to week-5 (days 29–31). `INVOICE_UPLOADS.STORED_FILENAME` holds the path below `storage/uploads/`. Uploads stored before dated folders were introduced keep their flat names and still open. Discarding an upload (later) changes only its status; it never deletes the file.

Upload statuses: `UPLOADED` → `EXTRACTED` (text received and parsed) → `CONFIRMED` (week 3, invoice created) or `DISCARDED`. Text can be re-submitted while the upload is `UPLOADED` or `EXTRACTED`.

## Open questions for other teams

- **Team 1:** vendor lookup function, and what happens when the vendor is unknown.
- **Cohort:** the Company object. `INVOICE_UPLOADS.COMPANY_ID` exists but is not filled until that is agreed.
- **Team 3:** confirm handoff status `PENDING_REVIEW`, who writes the first `APPROVAL_LOGS` row, and who corrects values after a Return.
- **Pinaki:** may OCR text be sent to an external LLM to structure it, or must field extraction be rule-based?
