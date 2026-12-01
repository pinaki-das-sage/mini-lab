<!--
Purpose: Gives Team 2 a practical onboarding brief, starter tasks, and completion criteria for the Ingestion and AI Engine module.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 2 brief — Ingestion and AI Engine

The team page is currently a placeholder. Login, Smarty views, the Oracle schema, and user permissions are shared foundations; upload, extraction, and review remain to be implemented. Enforce the applicable registered `invoices` permissions in server-side actions.

## Your mission

Turn an uploaded invoice PDF or image into a reviewer-friendly draft. AI speeds up data entry; it never replaces human verification or database validation.

## You own

- Browser upload experience using vanilla JavaScript and Fetch API.
- PHP upload endpoint, file-size/type checks, safe generated storage names, and server-side file storage.
- PHP cURL communication with the chosen LLM provider.
- A strict extraction JSON shape and conversion of validated results into invoice draft fields.
- Side-by-side source-document and extracted-value verification UI.

## You do not own

- Vendor and GL master-data maintenance (Team 1).
- Approval decision rules or audit events (Team 3).
- Finance dashboards and final Sage Intacct payload transformation (Team 4).

## Day 1 starting points

1. Read the AI settings in `../../.env.example`; add a safe development key to your ignored `.env` only when one is available. The AI integration is not implemented yet.
2. Read the `INVOICES` and `INVOICE_ITEMS` fields in the [ingestion migrations](../../database/002-ingestion).
3. Start with an upload page that accepts a file and shows its filename and size—without any AI call.
4. Define a small extraction contract before writing cURL code: vendor name, invoice number, invoice date, due date, currency, subtotal, tax, total, and line items.
5. Build a mock extractor that returns the same JSON shape. Replace only this mock with the LLM call after the review screen works.

## Suggested task order

| Order | Task | Learning focus | Deliverable |
| --- | --- | --- | --- |
| 1 | Agree extraction JSON contract | Clear boundaries before API work | Versioned example request/response |
| 2 | Build upload form and AJAX progress/state | `FormData`, Fetch, DOM updates | Upload succeeds or shows a safe error |
| 3 | Validate and store files in PHP | MIME checks, size limits, generated names | No browser-controlled path is used |
| 4 | Create a mock extraction response | UI-first development | Review screen populated from JSON |
| 5 | Add server-side cURL call | Timeouts, provider errors, secret handling | Validated LLM response stored as draft data |
| 6 | Add reviewer correction and submit | Human-in-the-loop quality | Verified invoice reaches Team 3's starting status |

## Minimum extraction contract

Your PHP code must reject or flag—not silently trust—responses that lack required fields or contain impossible values. At minimum validate:

- Invoice number and invoice date are present.
- Currency is a three-letter code accepted by the local project.
- Subtotal, tax, and total are non-negative decimals, and total equals subtotal plus tax after the agreed rounding rule.
- Each line has a non-empty description, positive quantity, and non-negative amount.
- AI confidence is a number from 0 through 100.

Save the original normalized provider response in `INVOICES.AI_EXTRACTION_JSON` for review, but only save confirmed values to the primary invoice fields.

## Security and reliability rules

- Browser JavaScript must never receive an AI API key or call the LLM endpoint directly.
- Allow only agreed PDF/image MIME types, enforce a conservative size limit, and generate server-side filenames.
- Do not trust a client-provided MIME type, filename extension, invoice total, or JSON payload.
- Set cURL connect and total timeouts. Show a generic user message while logging a safe error category and correlation ID server-side.
- Keep debug extraction logs opt-in and avoid original document contents, tax IDs, or secrets.

## Definition of done

- A valid development invoice file becomes an `EXTRACTED` or `PENDING_REVIEW` draft with reviewable line items.
- The reviewer can correct extracted values before the invoice proceeds.
- Invalid files and malformed AI output cannot create a trusted invoice.
- A provider timeout or malformed response leaves a clear recoverable state and no partially committed record.
- A demonstration uses a mock response and, only if an approved development key exists, one non-sensitive sample document.

## Questions to resolve together

- What exact upload size limit and supported file types apply to the mini-project?
- What is the agreed rounding rule for line totals and tax?
- How should a low-confidence result be routed: mandatory review, warning, or automatic rejection? The recommended Day 1 answer is mandatory review.
