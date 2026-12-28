# Contributing to IntelliFlow Hub

Read this file at the start of every repository task, including when you pick up work from another developer or chat. This is the shared source for team ownership and the development workflow.

## Start with one folder check

1. Check the current branch and working tree with `git status --short --branch`. Inspect and preserve existing edits. Continue existing work on its feature branch, or start separate work from the latest `origin/main-clone` as described under [Git](#git). Review the relevant folders on the working branch once against the [repository map](#repository-map), including files already added by other contributors.
2. Before feature edits, fix clear placement issues in the area you are working on. Move files to the correct team folder, create missing folders as needed, and update affected PHP includes, Smarty paths, asset URLs, OpenAPI references, and tests. Preserve file contents and behavior. Coordinate any move that affects shared code, another team's files, or a published route. Leave working public entry points and existing migration paths in place.
3. If the layout is already correct, continue immediately. Carry the initial check forward for the rest of the task, including follow-ups and handoffs. Revisit the layout only if the checkout or task scope changes.

## Continue with the task

Use the map below to open only the files needed for the task. Read the owning team's `app/<team>/TEAM_BRIEF.md` when you need domain context. Open the root README for setup, deployment, or troubleshooting details when the task needs them. Keep edits scoped to the requested behavior and target pull requests to `main-clone`.

For a chat that cannot open the repository, attach `rules.md` or paste its contents into the chat before asking it to start work.

## Repository map

`<team>` is `master_data` (Team 1), `ingestion` (Team 2), `approvals` (Team 3), or `export` (Team 4). Use these paths to decide where files belong and where to trace a request.

```text
app/<team>/{api,services,tests}/    Domain handlers, business logic, and tests
app/<team>/TEAM_BRIEF.md            Domain scope and workflow
app/ingestion/ai/                   Server-side AI code
app/views/<team>/                   Team Smarty templates
public/assets/<team>/               Team JavaScript and CSS
public/<team>/index.php             Team page entry point
openapi/<team>/                     Team API contracts
openapi/openapi.yaml                Root OpenAPI document
public/api/index.php                Shared JSON entry point
public/docs/index.php               Shared Swagger UI and allowlisted OpenAPI documents
app/bootstrap.php                   Shared startup and Oracle connection
app/common/view/web.php             Smarty, sessions, and CSRF
app/common/auth/permissions.php     Permission registry and checks
app/common/db/class.db.php          OracleDatabase wrapper
app/common/config/environment.php   Process environment and .env loader
app/users/service.php               User administration
app/views/layout.tpl                Shared Smarty layout
database/                           Numbered migration folders
migration.sh, scripts/migrate.php  Migration commands
tests/                              Existing shared checks
.env.example, composer.json         Settings template and PHP dependencies
```

Update the affected line here when a shared path, entry point, or team folder convention changes. Keep individual feature files out of this map.

## Basic rules

1. Work inside your team's folders as much as possible.
2. Don't change another team's code without talking to them.
3. Don't copy another team's logic into your folder. Use their API/service/data instead.
4. Keep `public/` PHP files small. Business logic belongs in `app/`.
5. Use the existing `OracleDatabase` connection. Don't create another DB connection.
6. Use bind variables for SQL. Never join user input directly into SQL.
7. Use the existing login, session, CSRF and permission functions.
8. Never commit `.env`, passwords, API keys, uploads or generated exports.
9. Keep AI/LLM keys on the server, never in JavaScript.
10. Avoid changing shared files unless needed.
11. Don't reformat or rename unrelated files.
12. Prefer a new feature file instead of putting everything into one large file.

## Team rules

### Master Data

Handles vendors, GL accounts and other master data.

Don't add approval, ingestion or export logic here.

### Ingestion

Handles uploads, invoice extraction and AI processing.

Don't decide whether an invoice is approved.

### Approvals

Handles approval/rejection and approval history.

An invoice status change and its `APPROVAL_LOGS` entry must happen in the same Oracle transaction.

### Export

Handles dashboards and Sage Intacct payload previews.

Use the approval result from Approvals. Don't create separate approval rules here.

## OpenAPI

There is one main OpenAPI file:

```text
openapi/openapi.yaml
```

Each team keeps its API definitions inside:

```text
openapi/master_data/
openapi/ingestion/
openapi/approvals/
openapi/export/
```

When adding an API:

1. Add the API code in your team folder.
2. Add/update the OpenAPI file in your team folder.
3. Link it to `openapi/openapi.yaml` if needed.
4. Don't edit another team's OpenAPI files.

Common OpenAPI definitions can go in:

```text
openapi/common/
```

## Migrations

Don't change old migrations.

For a database change, create a new numbered migration using the existing migration system.

Check with the team before choosing the next number so two people don't create the same migration number.

Run:

```sh
./migration.sh --plan
```

before applying migrations.

## Git

`main` is kept separate.

We do our development from:

```text
main-clone
```

Normal flow:

```text
main-clone
    ↓
feature branch
    ↓
main-clone
```

There is no `develop` branch.

To start a new feature with a clean working tree, fetch the integration branch and create a branch from it. Replace `feature/team-short-task` with your feature branch name.

```sh
git fetch origin
git switch --no-track -c feature/team-short-task origin/main-clone
```

Examples:

```text
feature/master-data-vendors
feature/ingestion-upload
feature/approvals-review
feature/export-dashboard
```

Before opening or updating the PR, run these commands from your feature branch after saving your work:

```sh
git fetch origin
git merge origin/main-clone
```

Resolve conflicts in your feature branch, test it, push it, then create the PR:

```text
feature branch -> main-clone
```

Don't directly push feature work to `main`.

## Before merging

Run:

```sh
git ls-files '*.php' -z | xargs -0 -n 1 php -l

php tests/test_migrations.php
php tests/test_users.php
python3 tests/test_http.py
```

Also run any tests added for your feature.

Check the affected workflow through its normal entry point when possible. In your handoff or PR, summarize what changed, which checks passed, and what you could not verify. Mention any shared-file or cross-team contract changes explicitly so the next developer can pick up the work.

Before the PR, quickly check:

- No `.env` or secrets committed
- No unnecessary changes to other teams' files
- No unrelated formatting
- OpenAPI updated if the API changed
- New migration added if the database changed
- Latest `origin/main-clone` merged into your branch

Keep PRs small and preferably limited to one feature.
