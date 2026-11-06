<!--
Purpose: Defines Team 2's initial module boundary for secure uploads and AI-assisted invoice extraction.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 2 — Ingestion and AI Engine

Own upload validation, server-side PDF/image handling, LLM cURL calls, and the side-by-side verification experience. Store original files below ignored `storage/uploads/`; store the normalized extraction result in `INVOICES.AI_EXTRACTION_JSON`.

The browser may upload to your PHP endpoint, but it must never call the LLM directly or receive an API key. Treat model output as untrusted input and validate it before writing invoice fields.
