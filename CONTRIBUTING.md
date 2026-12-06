# Developing IntelliFlow Hub

Use [README.md](README.md) to set up PHP, Smarty, and the Oracle development schema. Read the `TEAM_BRIEF.md` in your domain before starting a feature. Each developer owns the files for their feature and coordinates contract changes with the people who use them.

## Ownership

`<team>` is one of `master_data`, `ingestion`, `approvals`, and `export`. A team's backend lives in `app/<team>/api/` and `app/<team>/services/`. Its Smarty templates live in `app/views/<team>/`, browser assets in `public/assets/<team>/`, API contracts in `openapi/<team>/`, and tests in `app/<team>/tests/`.

| Developer | Primary ownership |
| --- | --- |
| 1 | All Master Data areas. Own vendor and GL-account APIs, services, UI, tests, and terms or mapping data when needed. |
| 2A | Ingestion API and services. Handle uploads, request validation, storage, and creation of verified invoice headers and lines. |
| 2B | Ingestion templates and browser assets, plus server-side integration and response validation in `app/ingestion/ai/`. Own the upload, extraction, and review UI. |
| 3A | Approvals API and services. Own GL coding and validation, workflow transitions, and audit records. |
| 3B | Approvals templates and browser assets. Own the review queue, decision controls, and approval history presentation. |
| 4A | Export API and services. Own reporting queries, approved-record reads, aggregations, and payload construction and validation. |
| 4B | Export templates and browser assets. Own dashboards and the payload preview UI. |

Both developers on a team may contribute tests and OpenAPI changes. Assign distinct feature files when working concurrently. Coordinate changes to a cross-team contract with the team that owns it. For example, use Master Data's vendor and GL queries through its contract and use the approval state produced by Approvals. Start with a single API file per feature and add a subfolder when several related files need one.

## Shared boundaries

- Reuse `app/bootstrap.php`, `OracleDatabase`, the shared environment loader, and the existing session, CSRF, and permissions helpers. Bind data values in SQL. Keep `.env` local and use `.env.example` for safe sample values. All teams use the same `INTELLIFLOW_DB_*` configuration in `app/common/config/environment.php`, with process environment values taking precedence over `.env`.
- Keep PHP entry points in `public/` thin and delegate to the owning domain. When adding the first team API routes, coordinate a small registration change with the integration owner. If using the existing dispatcher, apply shared session and CSRF checks and the domain's authorization. The existing `users` admin gate belongs to user management.
- Call `intelliFlowCan()` for each protected server-side action. Reuse the registered keys `vendors`, `gl_accounts`, `invoices`, `approvals`, and `exports`. Changes to registry keys require shared review.
- Render team templates through the shared Smarty helper. Load feature CSS and vanilla JavaScript from the team's asset directory. Keep shared template and asset changes focused on behavior used across the application.
- Keep LLM calls and credentials on the server and validate model output before saving it. Store uploaded invoices under ignored `storage/uploads/`. Write an approval status change and its `APPROVAL_LOGS` record in the same Oracle transaction. Sage Intacct output is a local preview. Live delivery requires a verified API contract, authentication, error semantics, idempotency strategy, and authorized tenant access.
- For debugging, log the domain, operation, outcome, categorized error, and correlation ID when available. Keep credentials, session cookies, CSRF tokens, and invoice contents out of logs. Keep local secrets, uploaded invoices, generated exports, and compiled Smarty templates out of Git.

The team should name one integration owner to coordinate changes to `app/bootstrap.php`, `app/common/`, `app/users/`, shared Smarty templates and assets, `public/index.php`, `public/api/index.php`, `openapi/openapi.yaml` and `openapi/common/`, migration numbering and runner files, `.env.example`, and Composer files. Request that person's review for shared edits. Use the table above for review routing until GitHub usernames or team handles are available.

## OpenAPI

[openapi/openapi.yaml](openapi/openapi.yaml) is the OpenAPI 3.1 entry point. It describes the current starter API and references draft team operations marked `x-status: planned`. Each feature file contains a named path item. Update that item for routine contract changes and ask the integration owner to add or update a root reference when a route path changes. Add the method, parameters, body if applicable, success and error responses, and the registered permission key and action. Use the PHP session cookie and, for authenticated writes, `X-CSRF-Token`.

With `openapi-spec-validator` installed in your Python environment, validate the root and its references from the repository root.

```sh
openapi-spec-validator openapi/openapi.yaml
```

## Migrations

Create a migration only when a feature needs a schema or seed change. The integration owner assigns the next unused three-digit top-level `database/` prefix in merge order. Coordinate the number before applying the migration to a shared schema. Keep baseline and applied paths and contents intact. Run `./migration.sh --plan` on your development schema to review ordering. Oracle DDL can commit implicitly, so inspect the schema and history before attempting to recover a failed migration.

## Branches and checks

Use `main` for stable integrated work and `develop` as the target for short feature branches such as `feature/ingestion-upload-api` or `feature/approvals-review-ui`. Before opening or updating a PR, fetch the latest `develop`, merge or rebase it according to team policy, resolve conflicts locally, run checks, then push the feature branch and open or update the PR into `develop`. Keep PRs to one feature or one integration change. Leave unrelated formatting, ordering, and filenames alone.

After `composer install`, run the existing checks from the repository root. The user and HTTP checks need PHP with PDO SQLite. The HTTP test also needs Python 3 and permission to create directory symlinks. Use `PHP_BIN` if PHP is outside your path.

```sh
git ls-files '*.php' -z | xargs -0 -n 1 php -l
php tests/test_migrations.php
php tests/test_users.php
python3 tests/test_http.py
```

Run new domain tests alongside the shared checks. The offline tests cover migration control flow and the HTTP checks use SQLite. Use a disposable Oracle schema for OCI8 and migration application checks.
