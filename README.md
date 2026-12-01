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
- Versioned PHP migrations and optional development sample data: 50 vendors, 50 GL accounts, 50 invoices, 100 invoice lines, and approval history for approved seed invoices.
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
  001-master-data/         # Vendor and GL-account migrations.
  002-ingestion/           # Invoice and invoice-line migrations.
  003-approvals/           # Approval audit migrations.
  004-export/              # Reserved for the export team; no initial migration.
  005-sample-data/         # Optional development data; runs after schema migrations.
migration.sh               # Launches the PHP migration runner.
scripts/migrate.php        # CLI and migration orchestration.
public/                    # Web-server document root; contains only thin page entry points and assets.
storage/                   # Ignored runtime uploads and generated export files.
agent-output/architecture/ # Current architecture decision record and diagram.
```

## Local setup

1. Install PHP 8 with OCI8 and a compatible Oracle client. Confirm the PHP environment you will use has OCI8 enabled: `php -m | grep -i oci8`. For Apache or PHP-FPM, check that OCI8 is enabled in the web server's PHP environment as well.
2. Obtain a disposable, empty Oracle development schema. The schema user needs permission to create tables, sequences and indexes, and `EXECUTE` on Oracle's `DBMS_LOCK` package for the migration lock. Request the package privilege from the database administrator if needed.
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

5. Review and apply migrations:

   ```bash
   ./migration.sh --plan
   ./migration.sh
   ```

   The offline plan lists files without connecting to Oracle or checking what is applied. The second command connects using `.env`, displays the database and schema, and asks whether to include sample data. Press Enter for **yes**, or enter `n` to leave the schema empty of sample records. This is development data; choose no on any schema where it is not appropriate.

   For non-interactive runs, explicitly choose one of `./migration.sh --with-seed` or `./migration.sh --without-seed`. You can later run `--with-seed` to add sample data once. If your default `php` is not PHP 8 with OCI8, select the correct binary, for example `PHP_BIN=/path/to/php ./migration.sh --without-seed`.

6. Start PHP's local development server from the project root:

   ```bash
   php -S localhost:8080 -t public
   ```

7. Open `http://localhost:8080`. The starter pages do not query Oracle; the separate connection check above verifies connectivity from the command line. For a remote host, use SSH port forwarding or a properly configured web server with `public/` as its document root.

The supplied DDL targets Oracle 19c-compatible syntax. It is a local learning-schema baseline, not a production migration tool.

## Adding migrations

The runner discovers numbered folders and PHP files recursively, ignoring `README.md` files. At each directory level, use unique three-digit prefixes such as `001-master-data` and `001-create-vendors.php`; entries execute in numeric, depth-first order. Initial folders follow object dependencies. The export team currently has no database objects. For a later change, use a **new top-level folder number after all existing folders**, named for the responsible team, such as `006-approvals/001-add-review-note.php`. This prevents a new migration from sorting before one already applied.

Each PHP migration returns an array containing `type` (`schema` or `seed`) and an `up` callable accepting the database wrapper. Keep the SQL and all migration behavior in that file so its SHA-256 checksum covers the change. See an existing migration for an example. SQL statements passed to OCI8 omit SQL*Plus commands and the terminating SQL*Plus `/`; PL/SQL blocks retain their final `END;`. Avoid explicit commits in data migrations so the runner can commit the data and success record together.

`IFLOW_MIGRATIONS` records each path, checksum, type, status and timestamps. Applied files are immutable: create a new migration for an alteration, and do not rename or delete an applied file. Before running anything, the runner checks the full history and stops on changed, missing, failed, or out-of-order migrations. Schema and optional sample-data migrations have separate ordering histories; all pending schema changes run before selected sample-data changes. Re-running skips already successful migrations instead of refreshing sample records.

Oracle commits DDL implicitly, so a failed migration can leave changes behind. A `RUNNING` or `FAILED` record blocks subsequent runs; inspect the actual database state and resolve it deliberately before repairing the history. Never simply delete the history row and retry without checking. An existing application schema without migration history is also blocked rather than automatically baselined. The session lock prevents concurrent runs and is released when the connection closes; its `DBMS_LOCK` privilege is required even when no migrations are pending.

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

Run the migration runner's offline checks with `php tests/test_migrations.php`.

This starter kit has no Oracle instance or Sage Intacct tenant bundled with it. PHP linting verifies source syntax only; run the migrations in a disposable Oracle schema to verify database compatibility and seed counts.
