<!--
Purpose: Introduces the IntelliFlow Hub Day 1 starter kit, its local setup, and ownership boundaries.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# IntelliFlow Hub

IntelliFlow Hub is a learning project for turning vendor invoices into reviewed, approved, and Sage Intacct-ready records. It is intentionally built with PHP 8, Oracle OCI8, HTML, CSS, and vanilla JavaScript—no framework or ORM hides the fundamentals.

## What Day 1 provides

- An Oracle baseline with vendors, GL accounts, invoices, invoice lines, approval audit logs, constraints, indexes, and sequences.
- A small `OracleDatabase` wrapper that centralizes OCI8 connection handling, named parameter binding, exceptions, and transactions.
- Idempotent development seed data: 50 vendors, 50 GL accounts, 50 invoices, 100 invoice lines, and approval history for approved seed invoices.
- A public landing page and one visible placeholder page for each team, backed by shared layout helpers.

## Directory map

```text
app/
  config/                  # Tracked configuration examples only; real secrets stay ignored.
  common/
    db/class.db.php        # Shared OCI8 wrapper used by every team.
    layout/                # Shared PHP page header and footer helpers.
  master_data/             # Team 1 domain code.
  ingestion/               # Team 2 domain code and server-side AI integration.
  approvals/               # Team 3 domain code and transactional approval workflow.
  export/                  # Team 4 dashboard queries and Intacct payload transformation.
database/
  schema.sql               # Run once in an empty local Oracle schema.
  seed_data.sql            # Safe to rerun; creates or refreshes reserved SEED-* records.
public/                    # Web-server document root; contains only thin page entry points and assets.
storage/                   # Ignored runtime uploads and generated export files.
agent-output/architecture/ # Current architecture decision record and diagram.
```

## Local setup

1. Confirm PHP has OCI8 enabled: `php -m | grep oci8`.
2. In a disposable Oracle development schema, run `database/schema.sql`, then `database/seed_data.sql`.
3. Copy `app/config/database.php.example` to `app/config/database.php` and enter local connection details. Do not commit that file.
4. Start PHP's local development server from the project root:

   ```bash
   php -S localhost:8080 -t public
   ```

5. Open `http://localhost:8080`.

The supplied DDL targets Oracle 19c-compatible syntax. It is a local learning-schema baseline, not a production migration tool.

## Team ownership rules

- Team 1 owns vendor and GL-account lifecycle code. It does not directly edit approval state.
- Team 2 accepts uploads and calls an LLM only from PHP. Browser code must never receive an LLM API key.
- Team 3 is the only owner of approval-state transitions. An invoice status update and its `APPROVAL_LOGS` row belong in the same database transaction.
- Team 4 reads approved records and produces payload previews for `/v1/purchasing/bills` and `/v1/accounts-payable/vendors`. Day 1 does not call Sage Intacct; validate the live API contract before implementing an HTTP client.

Every application query that includes values must use named OCI bind variables through `OracleDatabase`; never concatenate user input into SQL.

## Verification included

Run PHP syntax checks after changing PHP files:

```bash
find app public -name '*.php' -print0 | xargs -0 -n1 php -l
```

This starter kit has no Oracle instance or Sage Intacct tenant bundled with it. PHP linting verifies source syntax only; run the SQL scripts in a disposable Oracle schema to prove database compatibility and seed counts.
