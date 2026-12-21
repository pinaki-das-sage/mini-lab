<!--
Purpose: Explains the made-up sample invoices offered on the Ingestion page.
@author    Team 2 (Ingestion)
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Sample invoices (made-up data)

Every company, tax number and amount here is invented. Use these to try the Ingestion page and to show how reading behaves:

| File | Shows |
| --- | --- |
| clear-invoice.pdf | PDF with a text layer: read by pdf.js, exact values |
| scanned-invoice.pdf | PDF without text (a scan): OCR in the browser |
| phone-photo.jpg | slightly tilted, soft phone photo |
| low-quality-photo.jpg | small, dim and blurred: low OCR confidence, so the server re-reads it |
| sideways-photo.png | rotated 90 degrees: turned upright before reading |
| three-bills.pdf | a covering letter and three bills in one PDF: offered as a split into 3 bills |
| word-invoice.docx | Word file with a table: read exactly on the server |
| text-invoice.txt | plain text with US dates (12/26/2026): set `INTELLIFLOW_DATE_ORDER=MDY` to read them correctly |
| french-invoice.pdf | French labels and decimal commas: shows what the English rules miss |

Handwritten invoices are not included: neither OCR engine reads handwriting reliably, so expect the reviewer to type the values.
