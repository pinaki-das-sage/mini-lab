# IntelliFlow Hub system architecture

## Purpose

IntelliFlow Hub is a graduate learning application intended to process invoices in its own Oracle schema and eventually produce Sage Intacct payload previews. It is not a Sage Intacct customization. Invoice processing, payload previews, and live Intacct calls are not implemented in the current starter.

## High-level architecture

See [the architecture diagram](intelliflow-hub-diagram.md). The PHP application is intentionally modular: each team owns a domain folder and shares an OCI8 gateway, Smarty layout, login session, permissions registry, and versioned migration runner.

## Components and boundaries

| Component | Owner | Responsibility | Boundary rule |
| --- | --- | --- | --- |
| `app/common/db/class.db.php` | Shared | OCI8 connection, bind enforcement, exceptions, transactions | No domain behavior or request handling |
| `app/common/view/` and `app/views/` | Shared | Smarty rendering, sessions and reusable templates | Only `public/` is exposed by the web server |
| `app/users/` and `app/common/auth/` | Shared | User CRUD, login and object permission checks | User administration is admin-only; new business actions must enforce their own permissions |
| `database/` and `migration.sh` | Shared | Ordered PHP migrations, checksums and optional sample data | Applied migrations are immutable; failed migrations require inspection |
| `app/master_data/` | Team 1 | Planned: vendors, GL accounts, terms, mapping IDs | Does not change invoice approval state |
| `app/ingestion/` | Team 2 | Planned: upload validation, AI extraction, reviewer verification | API keys remain server-side; model output is untrusted |
| `app/approvals/` | Team 3 | Planned: GL coding, workflow decisions, audit logging | Status change and audit insert should share one transaction |
| `app/export/` | Team 4 | Planned: metrics and Intacct-ready payload previews | Payload generation is not delivery confirmation |
| Oracle schema | Shared | Tables for users, permissions and the planned invoice workflow | DDL and migrations require verification on a real Oracle schema |

## Current runtime flow

The migration runner is designed to create the schema and initial local admin. A user signs in through PHP, receives a session, and sees Smarty-rendered pages. Admins manage users and per-object CRUD permissions through the UI or session-based JSON API. The four team pages are placeholders; their planned business actions must enforce the shared permission checks when implemented.

## Planned invoice flow

1. A browser uploads an invoice to a Team 2 PHP endpoint.
2. Team 2 validates the file, calls an LLM from PHP cURL, validates structured output, and stores a draft/extracted invoice.
3. A user corrects values and Team 3 codes lines and moves the invoice through approval states. Each decision appends an approval log in the same Oracle transaction.
4. Team 4 reads approved records, computes dashboard measures, and creates payload previews for the current Sage Intacct AP Bills and Vendors REST contracts.

## Data boundaries

- The Oracle schema is intended to hold local review and approval state. Upload handling and export-attempt tracking are not yet implemented.
- Sage Intacct IDs are mapping fields only until a separately approved live integration exists.
- Uploaded documents and generated exports are runtime files outside version control.
- Credentials and LLM API keys exist only in ignored configuration or environment variables.

## Quality attributes

- **Security:** OCI named binding is centralized; raw request values never become SQL text. LLM API keys are server-only.
- **Integrity:** The migration definitions include primary/foreign/unique/check constraints. Team 3's future status-and-audit updates must use one transaction.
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
- User roles and basic per-object permissions are implemented; document antivirus scanning, retention, and background workers are not.

## Roadmap readiness

The starter is ready for teams to develop their first vertical slices after reviewing the schema and module boundaries. Oracle migrations and runtime have not been verified in this workspace, and no live LLM or Sage Intacct connectivity has been verified.
