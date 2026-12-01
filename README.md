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
.env.example               # Configuration template; copy to ignored .env.
app/
  common/
    config/environment.php # Reads .env and process environment settings.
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

1. Install PHP 8 with OCI8 and a compatible Oracle client. Confirm the PHP environment you will use has OCI8 enabled: `php -m | grep -i oci8`. For Apache or PHP-FPM, check that OCI8 is enabled in the web server's PHP environment as well.
2. In a disposable Oracle development schema, run `database/schema.sql`, then `database/seed_data.sql` using an Oracle SQL client.
3. From the project root, create your private configuration file:

   ```bash
   cp .env.example .env
   ```

   Edit `.env` and fill in `INTELLIFLOW_DB_USERNAME`, `INTELLIFLOW_DB_PASSWORD`, and `INTELLIFLOW_DB_DSN`. The DSN uses Oracle's `//host:port/service-name` format; for example, `//db.example.test:1521/FREEPDB1`. Ask your database administrator for the host, port, service name, and development schema credentials. The default character set is `AL32UTF8`.

   `.env` is ignored by Git and belongs in the project root, outside the `public/` document root. Restrict its file permissions and never commit or share credentials. Existing `app/config/database.php` and `app/config/ai.php` files are no longer read; move any needed settings into `.env` or the process environment.

   Settings are `KEY=value`, one per line. Blank lines and lines starting with `#` are ignored. Values are literal: `#`, `=`, `$`, and backslashes have no special meaning, and interpolation and escape sequences are not supported. Optional matching single or double quotes preserve leading or trailing spaces. Do not put comments after a value. A process environment variable takes precedence over the corresponding `.env` value, even when it is empty. The AI settings are placeholders for future implementation and are not required for the current pages.

4. Check the connection from the project root:

   ```bash
   php -r 'require "app/bootstrap.php"; try { intelliFlowDatabase()->select("SELECT 1 FROM DUAL"); echo "Oracle connection OK\n"; } catch (Throwable $e) { fwrite(STDERR, "Oracle connection failed; check configuration, OCI8, and database access.\n"); exit(1); }'
   ```

5. Start PHP's local development server from the project root:

   ```bash
   php -S localhost:8080 -t public
   ```

6. Open `http://localhost:8080`. The starter pages do not query Oracle; the separate connection check above verifies connectivity from the command line. For a remote host, use SSH port forwarding or a properly configured web server with `public/` as its document root.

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
