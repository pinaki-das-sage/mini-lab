---
ID: 000
Origin: 000
UUID: 1f6a0d4c
Status: Active
---

# IntelliFlow Hub system architecture

## Changelog

| Date | Change | Rationale | Plan |
| --- | --- | --- | --- |
| 2026-11-06 | Established Day 1 starter architecture | Give four graduate teams stable boundaries before feature implementation | Direct user request |

## Purpose

IntelliFlow Hub is an external invoice-processing satellite application. It stores workflow data in its own Oracle schema and produces Sage Intacct-compatible payload previews after local approval. It is not a Sage Intacct customization and does not make live Intacct calls in the Day 1 scope.

## High-level architecture

See [the architecture diagram](intelliflow-hub-diagram.md). The PHP application is intentionally modular but not over-abstracted: each team owns a domain folder and shares a small OCI8 gateway and layout layer.

## Components and boundaries

| Component | Owner | Responsibility | Boundary rule |
| --- | --- | --- | --- |
| `app/common/db/class.db.php` | Shared | OCI8 connection, bind enforcement, exceptions, transactions | No domain behavior or request handling |
| `app/master_data/` | Team 1 | Vendors, GL accounts, terms, mapping IDs | Does not change invoice approval state |
| `app/ingestion/` | Team 2 | Upload validation, AI extraction, reviewer verification | API keys remain server-side; model output is untrusted |
| `app/approvals/` | Team 3 | GL coding, workflow decisions, audit logging | Status change and audit insert share one transaction |
| `app/export/` | Team 4 | Metrics and Intacct-ready payload previews | Payload generation is not delivery confirmation |
| Oracle schema | Shared | Durable local workflow state | Foreign keys protect workflow integrity |

## Runtime flows

1. A browser uploads an invoice to a Team 2 PHP endpoint.
2. Team 2 validates the file, calls an LLM from PHP cURL, validates structured output, and stores a draft/extracted invoice.
3. A user corrects values and Team 3 codes lines and moves the invoice through approval states. Each decision appends an approval log in the same Oracle transaction.
4. Team 4 reads approved records, computes dashboard measures, and creates payload previews for the current Sage Intacct AP Bills and Vendors REST contracts.

## Data boundaries

- The local Oracle schema is the source of truth for this learning app's uploads, review state, approvals, and export attempts.
- Sage Intacct IDs are mapping fields only until a separately approved live integration exists.
- Uploaded documents and generated exports are runtime files outside version control.
- Credentials and LLM API keys exist only in ignored configuration or environment variables.

## Quality attributes

- **Security:** OCI named binding is centralized; raw request values never become SQL text. LLM API keys are server-only.
- **Integrity:** Primary/foreign/unique/check constraints preserve relationships and valid states. Team 3 uses transactions for state-and-audit atomicity.
- **Maintainability:** Each team has a single business boundary and shares a deliberately small common layer.
- **Observability:** Feature implementation must add correlation IDs, state-transition events, dependency duration/outcome, and categorized errors without secrets or invoice PII. Debug logs must be opt-in and short-lived.

## Decisions

| Context | Choice | Alternatives considered | Consequences |
| --- | --- | --- | --- |
| Four teams need a shared persistence mechanism | Use a narrow OCI8 wrapper rather than an ORM or framework | Laravel, Symfony, Doctrine | Freshers learn transaction and bind-variable mechanics; query ownership remains visible |
| Invoices require an auditable workflow | Model headers, detail lines, and approval events separately | Single invoice table with notes | Enables line coding, dashboard joins, and immutable decision history |
| Integration target is declared but no tenant is in scope | Build payload previews only | Simulated or live HTTP posting | Prevents false export success and avoids inventing a live contract |

## Problem areas and future decisions

- The Day 1 seed format is intentionally basic. Before a real export, agree the current API schema, authentication, idempotency key, retry policy, and external delivery audit model.
- `APPROVAL_LOGS` is append-only by convention. Team 3 should enforce that behavior in service code and restrict update/delete privileges in a production-grade deployment.
- The first baseline has no users, roles, document antivirus scan, retention policy, or background worker. Add these only with agreed requirements rather than speculative scaffolding.

## Roadmap readiness

Ready for each team to add its first vertical slice after a shared review of the schema and module boundaries. No live LLM or Sage Intacct connectivity has been verified.
