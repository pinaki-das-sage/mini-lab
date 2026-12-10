<!--
Purpose: Explains how QA adds sample documents and expected values for the invoice parser accuracy scorecard.
@author    Team 2 (Ingestion)
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Parser sample set

Each sample is two files with the same name:

- `<name>.txt`: the document's text exactly as the Ingestion page shows it under **Text read from the document** (copy and paste it).
- `<name>.expected.json`: the correct values, written by a person looking at the original document.

**Use fake documents only.** Never add real customer, vendor or personal data (names, account numbers, phone numbers).

## Expected values file

```json
{
  "vendor.name": "Blue River Hardware Pvt Ltd",
  "vendor.tax_id": "27ABCDE1234F1Z5",
  "invoice_number": "BRH/2026/0912",
  "invoice_date": "2026-11-14",
  "due_date": "2026-12-14",
  "currency": "INR",
  "subtotal": "4600.00",
  "tax": "828.00",
  "total": "5428.00",
  "line_count": 3
}
```

- All ten keys are required. Use `null` when the document does not show the value (for example no due date).
- Dates are `YYYY-MM-DD`. Amounts are strings with two decimals and no separators: `"4600.00"`, not `"4,600.00"`.
- `tax` is the total tax: add CGST + SGST (or IGST) yourself.
- `vendor.name` is compared ignoring capital letters, spaces and punctuation.
- Write what the **document** says, not what the parser found. When OCR garbles a value, keep the true value: the miss is real and shows what the reviewer must fix.

## Running the scorecard

```bash
php tests/ingestion_accuracy.php            # per-document and per-field accuracy
php tests/ingestion_accuracy.php --verbose  # plus expected and found values for every miss
php tests/ingestion_accuracy.php --min=90   # exits with an error below 90% (use before demos)
```

`tests/test_ingestion.php` runs the scorecard with `--min=95`, so a parser change that breaks the samples fails the tests.

## What to collect

Aim for a spread rather than many of one kind: digital PDFs from different tools, scanned PDFs, phone photos (straight, tilted, dim), Indian GST invoices (CGST + SGST and IGST), invoices in USD and EUR, receipts with only a total, values printed under their labels, and day/month vs month/day dates. Name files by kind, for example `photo-tilted-gst-01`.

The current samples: six were written while building the parser, and four (`stacked-labels-*`, `month-names-rs`, `customer-first-layout`, `ocr-degraded-coastal`) were added afterwards as unseen layouts. Scores on new, independent samples are the honest measure.

`rapidocr-gst-photo` is the server reader's (RapidOCR) real output for the GST phone photo from the server trial. It keeps the OCR slips the parser has to tolerate: words without spaces (`PVTLTD`) and `Blll To` for "Bill To".
