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
                                          .txt / .docx file: text read exactly and extracted at once (EXTRACTED)
                                          same file read on the server before: that reading is copied
PDF with text layer: pdf.js reads text
image / scanned PDF: Tesseract.js OCR in the browser
raw text ─────── POST /api/uploads/{id}/text ─▶ extractor turns text into contract JSON,
                                                validator lists issues, row becomes EXTRACTED
unclear reading ─ POST /api/uploads/{id}/server-read ─▶ Python reader (RapidOCR) re-reads the stored original,
                                                same extractor, keeps whichever reading is better
review screen ◀─ contract JSON + issues
several bills in one PDF ─ POST /api/uploads/{id}/split ─▶ one upload per bill (by pages), original SPLIT
review form ◀── GET /api/uploads/{id}/review ── draft from the extraction (vendor matched), or the saved draft
save draft ───── POST /api/uploads/{id}/review ─▶ REVIEW_JSON on the upload (any completeness)
confirm ──────── POST /api/uploads/{id}/confirm ─▶ INVOICES (EXTRACTED) + INVOICE_ITEMS, upload CONFIRMED
submit ───────── POST /api/invoices/{invoice_id}/submit ─▶ INVOICES: EXTRACTED → PENDING_APPROVAL
                                           upload remains CONFIRMED; one SUBMITTED APPROVAL_LOGS row via ApprovalSubmitService
```

Clear documents are read in the browser only. A reading is **unclear** when the extraction failed, OCR confidence is under 60%, fewer than 20 characters were found, two or more of vendor / invoice number / invoice date / total are missing, or the totals do not add up (`ReadingQuality::unclearReasons`). The page then asks the server for a second reading automatically; the server also reads the stored original when the browser could not read it at all. The server never replaces a reading blindly: the one with more values found, then fewer errors, then clearly (over 5 points) higher confidence is used (`ReadingQuality::serverIsBetter`); both are kept.

**Word files (`.docx`)** are read exactly on the server when they are uploaded, like text files: paragraphs become lines, table cells are separated by tabs and each table row is one line. The upload comes back `EXTRACTED` with `text_source` `docx`; the original `.docx` is stored. Only files named `.docx` that really contain a Word document are accepted; password-protected, damaged and over-30,000-bytes-of-text files are refused (`422`). The page cannot preview a Word file (show the text instead); `GET …/document` sends the `.docx`.

**Text files (`.txt`)** are read exactly on the server when they are uploaded: no browser reading and no OCR. The upload comes back `EXTRACTED` with `text_source` `text_file`. The browser must not send text for them (`422`), and they cannot be re-read on the server (`422`). They must be UTF-8 (a byte-order mark is removed) and at most 30,000 bytes; only files named `.txt` are accepted as text.

**Duplicate files** (same SHA-256 as an earlier upload) never go through server OCR twice. On upload, the latest successful server reading of an identical file is copied to the new upload, with `server_reading.reused` `true`; the text is parsed again, so parser fixes still apply. `POST /uploads/{id}/server-read` copies too, unless called with `?fresh=1`. The browser can still read a duplicate as usual; the better reading is then chosen as always.

**Page breaks.** In every reading's text, pages are separated by a form feed (`\f`, U+000C), both the browser's (pdf.js and OCR: join the pages with `"\f"`, not blank lines) and the server's. Page breaks are kept when stored; the parser treats them as line breaks.

**Several bills in one PDF.** When a PDF's reading has pages with different invoice numbers, detailed responses carry a proposal in `bill_split`: `{"pages": 5, "bills": [{"page_from": 1, "page_to": 3, "invoice_number": "BRH-1", "vendor": "…", "total": "118.00"}, …]}` (`null` otherwise). A page with a new invoice number starts a bill; pages without one (continuations, terms) stay with the bill before; leading pages without one (a cover letter) join the first bill. `POST /uploads/{id}/split` divides the PDF: each bill becomes its own upload (`parent_upload_id`, `page_from`, `page_to`, its pages' text and values, status `EXTRACTED`), reviewed and confirmed on its own; the original becomes `SPLIT` (`split_into` lists the bills) and can no longer be read, reviewed or confirmed. A bill has no file of its own: `GET …/document` sends the original PDF, and the page shows only pages `page_from` to `page_to`. A server reading of a bill reads only its pages.

**Several files at once** (page side): pick or drop up to **20 files, 25 MB in total**, PDFs, images, Word and text files mixed. The page sends them **one at a time** to `POST /uploads` (each file still at most `INTELLIFLOW_UPLOAD_MAX_BYTES`), shows one progress row per file, and reads each in turn. With more than 5 files, or more than 10 MB, warn that browser OCR will be slow and offer to read them on the server instead (`POST …/server-read` for each, one at a time; the server answers `503` with `retry` while busy).

The browser only ever sends **raw text**. Field values are always produced and validated on the server, so a modified browser cannot submit "trusted" fields.

## Extraction JSON (stored in `INVOICE_UPLOADS.EXTRACTION_JSON`)

```json
{
  "contract_version": "1",
  "extractor": "mock",
  "vendor": { "name": "Acme Supplies Ltd", "tax_id": "GSTIN-29ABCDE1234F1Z5", "location": "12 Main Street, Springfield, IL 62704" },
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
| `vendor.name`, `vendor.tax_id`, `vendor.location` | string or null | Free text, as read; location is the invoice-specific address near or on the vendor-name line, kept as one value (max 1,000 characters). The parser treats a six-digit Indian PIN as a strong location signal and ignores trailing tax/contact labels such as GSTIN. The reviewer should verify OCR guesses. The review step matches the name/tax ID to an active vendor in `VENDORS`. |
| `invoice_number` | string or null | Required before confirmation; max 100 characters. |
| `invoice_date`, `due_date` | `YYYY-MM-DD` or null | Invoice date required; due date must not be earlier. |
| `currency` | 3 upper-case letters or null | Required before confirmation. |
| `subtotal`, `tax`, `total` | decimal **string**, 2 places, or null | Never floats. Non-negative. `total` must equal `subtotal + tax` exactly (database rule). |
| `lines[]` | array | Each line: description (required, max 1000 chars), quantity > 0, unit price ≥ 0, amount ≥ 0. Quantity and unit price allow 4 decimal places. |
| `confidence` | number 0–100 or null | OCR/extractor confidence; becomes `INVOICES.EXTRACTION_CONFIDENCE`. |
| `issues[]` | array | Added by the server validator. `error` blocks confirmation; `warning` is shown to the reviewer. |

Extraction never fails because a value is missing or wrong: the value becomes `null` (or stays as read) and an issue explains it, so the reviewer can fix it. Only a malformed extractor result (wrong shape) is a hard failure.

## HTTP API

Base URL: `{APP_BASE_PATH}/ingestion/index.php/api`. Session cookie required (same login as the rest of the app). Every `POST` needs the `X-CSRF-Token` header with the session's CSRF token. Review saving and invoice revision also accept `PUT` for compatibility, with the same CSRF requirement. Errors are `{"error": "message"}`.

| Method and path | Permission | Request | Response |
| --- | --- | --- | --- |
| `GET /uploads` | `invoices` read | — | `{"uploads": [Upload…]}` — latest 50 in the shared workspace. |
| `GET /summary` | `invoices` read | — | `{"summary": {"total_invoices": 12, "needs_review": 3, "submitted": 2}}`; counts cover all uploads in the shared workspace. Total counts distinct `UPLOAD_ID` values from `INVOICE_UPLOADS`, excluding `DISCARDED`; Needs Review counts uploads with status `EXTRACTED`; Submitted counts uploads linked to invoices whose status is `PENDING_APPROVAL`. Linked invoice rows are not counted separately. |
| `GET /workspace` | `invoices` read | Optional `search` (upload ID, file name, vendor, or invoice number), display `status` (`UPLOADED`, `EXTRACTED`, `CONFIRMED`, `SUBMITTED`, `APPROVED`, `REJECTED`, or `EXPORTED`), `uploaded_date` (`YYYY-MM-DD`), `page` (default 1), and `page_size` (10, 25, or 50) | `{"uploads": [WorkspaceRow…], "pagination": {"page", "page_size", "total", "total_pages"}}`. Lists upload records in the shared workspace only. The backend derives the display label from `INVOICE_UPLOADS.STATUS` and, for confirmed uploads, the linked `INVOICES.STATUS`. Each row includes `can_submit` when the user has invoices:create and the invoice is eligible, and `can_edit` when the user has invoices:update and the upload or linked invoice is in an editable status. Confirmed uploads remain listed, while discarded uploads and split parents are excluded. |
| `GET /workspace/invoices/{id}` | `invoices` read, owned invoice or admin | Invoice ID | `{"invoice": Invoice}` with the invoice header fields and `LINES`; this read-only endpoint is separate from the upload-only workspace list. |
| `POST /invoices/{id}/submit` | `invoices` read and create; linked upload visible in the shared workspace; upload `CONFIRMED`, invoice `EXTRACTED` | Invoice ID in path; CSRF header required | `200 {"invoice_id": id, "upload_id": id, "status": "PENDING_APPROVAL", "status_label": "Submitted"}`. Hands the linked invoice to Approvals' `ApprovalSubmitService`, which sets `REQUIRED_APPROVAL_LEVELS` and `UPDATED_AT` and writes one `SUBMITTED` row to `APPROVAL_LOGS` (level 1, session user) in its own transaction; upload remains `CONFIRMED`. `404` for missing or unauthorized invoice/link; `409` if the upload or invoice is no longer eligible. |
| `POST /invoices/{id}/resubmit` | `invoices` read and create; linked upload visible in the shared workspace; upload `CONFIRMED`, invoice `REJECTED` | Invoice ID in path; CSRF header required | `200` with the same body as submit. Same hand-off as submit (invoice to `PENDING_APPROVAL`, a further `SUBMITTED` row). `404`, `403`, and `409` as for submit. Other methods return `405`. |
| `POST /uploads` | `invoices` create | multipart form, field `file`: one PDF, PNG, JPEG, Word (`.docx`) or TXT file, max `INTELLIFLOW_UPLOAD_MAX_BYTES` (default 10 MB); TXT max 30,000 bytes | `201 {"upload": Upload, "duplicate_of": id or null}`. For a TXT or Word file the upload is already `EXTRACTED` and includes the detailed fields. A duplicate may already carry a copied `server_reading`. Several files: one request each. |

The workspace bulk action selects at most five eligible invoices on the current page and sequentially calls the individual submission endpoint above. It refreshes the workspace and summary; successful submissions appear with their updated status, and a workspace notice is shown only when submissions fail. It does not add a batch endpoint.
| `POST /uploads/{id}/split` | `invoices` read and update; visible original PDF, status `UPLOADED` or `EXTRACTED`, text with 2+ pages | optional JSON `{"bills": [{"page_from": 1, "page_to": 2}, …]}` (2 to 50 bills, in order, not overlapping; pages may be left out, e.g. a cover letter); no body or `{}` = the proposed `bill_split` | `201 {"upload": Upload (status SPLIT), "bills": [Upload, …]}`. `422` when the ranges are invalid or no split is proposed. |
| `GET /uploads/{id}` | `invoices` read | — | `{"upload": Upload}` including the detailed text fields, for any upload in the shared workspace. |
| `POST /uploads/{id}/text` | `invoices` create; the caller's own upload or admin; status `UPLOADED` or `EXTRACTED` | JSON `{"text": "...", "source": "pdf_text" or "ocr", "confidence": 0–100 or null, "read_ms": whole ms 0–600000 or null}`; text max 30,000 bytes | `{"upload": Upload}` with `status` `EXTRACTED`, `extraction`, and detailed text fields. Initial extraction is part of the create-authorized upload workflow and does not require update. |
| `POST /uploads/{id}/server-read` | `invoices` create; the caller's own upload or admin; status `UPLOADED` or `EXTRACTED`; not for TXT or Word | no body; optional `?fresh=1` to read again even if an identical file was read before | `{"upload": Upload}` with `server_reading` and detailed text fields. A failed reading is `200` with `server_reading.error` set. `503 {"error", "retry": true}` with `Retry-After: 5` when the server is busy with another document (one at a time); `503 {"error", "retry": false}` when the reader is not set up. Takes 1–10 s. |
| `GET /uploads/{id}/document` | `invoices` read | — | The original file for any upload in the shared workspace, shown inline. Team 3 can link to this for approvers. |
| `GET /lookups` | `invoices` read | — | `{"vendors": [{"id", "code", "name", "tax_id", "currency"}], "gl_accounts": [{"id", "number", "name", "type"}]}`: active ones only, from Team 1's `VENDORS` and `GL_ACCOUNTS`, at most 1,000 each. |
| `GET /uploads/{id}/review` | `invoices` read | — | `Review` (below) for any upload in the shared workspace. |
| `POST /uploads/{id}/review` | `invoices` read and update; visible upload, status `UPLOADED` or `EXTRACTED` | JSON `Draft` (below); any completeness | `Review` with `source` `saved`. `422 {"error", "problems": [{"field", "message"}]}` for malformed values. |
| `POST /uploads/{id}/confirm` | `invoices` read and update; visible upload, status `UPLOADED` or `EXTRACTED` | JSON `Draft`, complete | `201 {"invoice_id": id, "upload": Upload}`: the draft is saved, `INVOICES` (status `EXTRACTED`) and `INVOICE_ITEMS` are created in one transaction, and the upload becomes `CONFIRMED`. `422 {"error", "problems"}` when anything is missing or inconsistent (nothing is saved). Submit for approval with `POST /invoices/{invoice_id}/submit` (read and create). |

`WorkspaceRow` fields are `invoice_id` (kept internally for linking), `upload_id` (the ID displayed in the table), `file_name`, `vendor`, `uploaded_by` (audit display), `status` (raw `INVOICE_UPLOADS.STATUS`), `status_label` (backend-derived display label), `can_submit` (Create permission plus eligible invoice state), `can_resubmit` (Create permission plus eligible invoice state), `can_edit` (Update permission plus eligible upload or invoice state), `reviewed` (`true` when a review draft has been saved, otherwise `false`), `uploaded_at`, `invoice_number`, and `upload_status` (same value as raw `status`). For `CONFIRMED` uploads, `EXTRACTED`, `PENDING_APPROVAL`, `APPROVED`, `REJECTED`, and `EXPORTED` invoice states display as Confirmed, Submitted, Approved, Rejected, and Exported respectively. Missing links fall back to Confirmed; unrecognized linked invoice states display Status unavailable. The Reviewed column is independent of status.

`Upload` object:

```json
{
  "id": 12, "original_filename": "acme-1042.pdf", "mime_type": "application/pdf",
  "size_bytes": 48211, "sha256": "…", "status": "EXTRACTED",
  "text_source": "pdf_text", "ocr_confidence": null, "read_ms": 86,
  "extraction": { …contract… }, "error": null, "invoice_id": null,
  "uploaded_by": 3, "created_at": "…",
  "browser_text": "…only on detailed responses…", "server_text": null,
  "browser_extraction": { …contract… }, "server_extraction": null,
  "raw_text": "…text for the selected reading…",
  "reading_choice": "browser",
  "parent_upload_id": null, "page_from": null, "page_to": null,
  "bill_split": null, "split_into": [],
  "server_reading": { "source": "ocr", "confidence": 93.2, "read_ms": 1840, "error": null, "read_at": "…", "used": false,
                      "reused": false, "reused_from": null },
  "unclear_reasons": ["OCR confidence is low (41%)."], "needs_server_read": false
}
```

Detailed responses (`GET /uploads/{id}`, `POST /uploads/{id}/text`, and `POST /uploads/{id}/server-read`) include `browser_text` and `server_text`, and `browser_extraction` and `server_extraction` (each reading's full contract JSON, whichever is used), separately when available. The upload list (`GET /uploads`) leaves them out to stay small. They are `null` until that reading has produced text. `raw_text` and `extraction` remain those of the selected reading (`reading_choice` `browser` or `server`) for compatibility. The browser's `text_source`, `ocr_confidence` and `read_ms` stay on record either way. `server_reading` is `null` until the server has attempted a reading. `server_reading.reused` is `true` when the reading was copied from an earlier upload of the identical file; `reused_from` is that upload's ID, shown to admins and users with invoices:read (the shared workspace) and `null` for other users. `text_source` is `pdf_text` or `ocr` (browser), `text_file` (a .txt read on the server) or `docx` (a Word file read on the server). `parent_upload_id`, `page_from` and `page_to` are set for one bill of a split PDF. `bill_split` (a proposed split, or `null`) and `split_into` (the bills of a `SPLIT` original) come with detailed responses. `unclear_reasons` and `needs_server_read` come with detailed responses.

`read_ms` is how long the browser took to read the text (pdf.js parsing, or OCR in week 2), excluding the one-time download of the library. It is measured by the browser, so it is shown for information only.

## Review and confirm

`Draft` (what the review form edits; stored as `INVOICE_UPLOADS.REVIEW_JSON` until confirmed):

```json
{
  "vendor_id": 1001, "vendor_name": "Blue River Hardware Pvt Ltd",
  "location": "12 River Road, Springfield, IL 62704",
  "invoice_number": "BRH-1", "invoice_date": "2026-11-14", "due_date": "2026-12-14", "currency": "INR",
  "base_currency": "INR",
  "conversion": { "from_currency": "INR", "to_currency": "INR", "exchange_rate": "1", "converted_total": "118.00", "status": "available" },
  "subtotal": "100.00", "tax": "18.00", "total": "118.00",
  "lines": [
    { "description": "Hammer", "quantity": "2.0000", "unit_price": "50.0000", "amount": "100.00", "gl_account_id": 2001, "project_code": "PRJ-104" }
  ]
}
```

Format rules (a value that breaks one is a `422` on save and confirm): IDs are positive whole numbers (text accepted); dates `YYYY-MM-DD`; transaction currency 3 letters (stored upper case); optional `base_currency` is one of `USD`, `EUR`, `GBP`, `INR`, or `CAD`; amounts are non-negative **text** with at most 2 decimals (quantity and unit price 4), returned padded (`"45"` becomes `"45.00"`); text is trimmed and inner spaces collapsed, empty text means `null`; `invoice_number` at most 100 characters, `vendor_name` 200, `location` 1,000, line `description` 1,000, `project_code` 50; at most 200 lines. `conversion` is server-generated draft metadata: same-currency drafts use rate `1` and retain the transaction total; different currencies show `rate_unavailable` until an approved rate source exists. Base currency and conversion metadata are saved only in `REVIEW_JSON`; they do not change invoice columns or export mapping. `vendor_name` is the name as read, for display only; `vendor_id` is what is stored. The original `vendor.location` remains in the extraction JSON; the reviewer-edited `location` is stored in `INVOICES.VENDOR_LOCATION`.

`Review` (response of `GET` and `POST`):

```json
{
  "upload": { …Upload, detailed… },
  "review": { …Draft… },
  "source": "extraction",
  "saved_at": null,
  "vendor_suggestion": { "id": 1001, "name": "Blue River Hardware", "matched_by": "tax_id" },
  "problems": [ { "field": "lines[1].gl_account_id", "message": "Line 1 needs a GL account." } ],
  "can_confirm": false,
  "invoice_id": null,
  "invoice_status": null,
  "invoice_status_label": null,
  "can_submit": false,
  "can_resubmit": false
}
```

- `source` is `extraction` (a new draft built from the reading in use) or `saved` (the reviewer's saved draft). A new draft takes the extracted values, preselects the matched vendor, proposes one line for the subtotal when no lines were recognised (tax `0.00` when none was read), and leaves GL accounts empty.
- The vendor is matched among **active** vendors by tax ID, then by vendor or legal name, ignoring case, spaces and punctuation. No match: `vendor_suggestion` and `vendor_id` are `null`, and the reviewer picks one (creating vendors is Team 1's).
- `problems` lists everything that blocks confirmation; the form shows each next to its `field` (`lines[2].amount` is line 2). Checked: vendor, bill number, bill date, due date, currency, subtotal, tax and total are required; the vendor must exist and be active; the due date not before the bill date; total = subtotal + tax; at least one line; every line needs a description, a quantity above 0, a unit price, an amount and an active GL account; line amounts add up to the subtotal; and the same bill number from the same vendor must not already be an invoice. Project is optional.
- After confirmation `invoice_id` is set, `can_confirm` is `false`, `problems` is empty and the review is read-only. `can_submit` is true only for users with `invoices.create` permission when the upload is `CONFIRMED` and its linked invoice is `EXTRACTED`. `can_resubmit` is true only for users with `invoices.create` permission when the upload is `CONFIRMED` and its linked invoice is `REJECTED`. Submission and resubmission both go through Approvals' `ApprovalSubmitService`: the invoice becomes `PENDING_APPROVAL` with `REQUIRED_APPROVAL_LEVELS` set from the threshold, the upload stays `CONFIRMED`, and one `SUBMITTED` row is written to `APPROVAL_LOGS`. Subsequent review responses label that invoice `Submitted` and set `can_submit` and `can_resubmit` false.

Field mapping to the Sage Intacct AP bill (shown on the review form, used by Team 4 for export):

| Draft field | Stored in | Intacct AP bill |
| --- | --- | --- |
| `vendor_id` | `INVOICES.VENDOR_ID` | `vendor.id` (from `VENDORS.INTACCT_VENDOR_ID`) |
| `location` | `INVOICES.VENDOR_LOCATION` | Not mapped in the current AP bill contract |
| `invoice_number` | `INVOICES.INVOICE_NUMBER` | `billNumber` |
| `invoice_date` | `INVOICES.INVOICE_DATE` | `createdDate` |
| `due_date` | `INVOICES.DUE_DATE` | `dueDate` |
| `currency` | `INVOICES.CURRENCY_CODE` | `currency.txnCurrency` |
| `base_currency`, `conversion` | `INVOICE_UPLOADS.REVIEW_JSON` only | Not mapped |
| `total` | `INVOICES.TOTAL_AMOUNT` | bill total (sum of lines plus tax) |
| `lines[].description` | `INVOICE_ITEMS.DESCRIPTION` | `lines[].memo` |
| `lines[].amount` | `INVOICE_ITEMS.LINE_AMOUNT` | `lines[].txnAmount` |
| `lines[].gl_account_id` | `INVOICE_ITEMS.GL_ACCOUNT_ID` | `lines[].glAccount.id` (from `GL_ACCOUNTS.INTACCT_GL_ACCOUNT_ID`) |
| `lines[].project_code` | `INVOICE_ITEMS.PROJECT_CODE` | `lines[].dimensions.project.id` |

The mockup's "Billable" flag has no column yet; it needs agreement with Teams 3 and 4 first.

## Stored originals

Every uploaded file is kept on the server permanently, unchanged, so it can be compared against in case of a dispute. Its SHA-256 hash is recorded at upload, which proves later that the file has not changed. Files are stored as `storage/uploads/<year>/<month>/week-<n>/<random 32 hex>.<pdf|png|jpg>`, where week-1 is days 1–7 of the month, week-2 days 8–14, up to week-5 (days 29–31). `INVOICE_UPLOADS.STORED_FILENAME` holds the path below `storage/uploads/`. Uploads stored before dated folders were introduced keep their flat names and still open. Discarding an upload (later) changes only its status; it never deletes the file.

Upload statuses: `UPLOADED` → `EXTRACTED` (text received and parsed) → `CONFIRMED` (an invoice was created from it; `INVOICE_ID` is set) or `DISCARDED`; a PDF holding several bills can instead become `SPLIT` (final: its bills carry on as their own uploads). `CONFIRMED` says nothing about approval: that is `INVOICES.STATUS`, owned by Team 3. Text can be re-submitted while the upload is `UPLOADED` or `EXTRACTED`.

## Open questions for other teams

- **Team 1:** vendor lookup function, and what happens when the vendor is unknown.
- **Cohort:** the Company object. `INVOICE_UPLOADS.COMPANY_ID` exists but is not filled until that is agreed.
- **Team 3:** confirm handoff status `PENDING_REVIEW`, and who corrects values after a Return. Ingestion's submit already writes the `SUBMITTED` row.
- **Pinaki:** may OCR text be sent to an external LLM to structure it, or must field extraction be rule-based?
