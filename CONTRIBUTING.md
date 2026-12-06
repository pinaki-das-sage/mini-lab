# Contributing to IntelliFlow Hub

Keep changes simple and try to stay inside your team's folders.

## Team folders

- Team 1: `master_data`
- Team 2: `ingestion`
- Team 3: `approvals`
- Team 4: `export`

Code is generally kept in:

```text
app/<team>/api/          PHP API code
app/<team>/services/     Business logic
app/<team>/tests/        Team tests

app/views/<team>/        Smarty pages
public/assets/<team>/    JavaScript/CSS
openapi/<team>/          OpenAPI files
```

Team 2 also uses:

```text
app/ingestion/ai/
```

for server-side AI code.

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

Before starting:

```sh
git checkout main-clone
git pull origin main-clone
git checkout -b feature/<team>-<feature>
```

Examples:

```text
feature/master-data-vendors
feature/ingestion-upload
feature/approvals-review
feature/export-dashboard
```

Before merging, get the latest `main-clone`:

```sh
git fetch origin
git checkout main-clone
git pull origin main-clone

git checkout <your-feature-branch>
git merge main-clone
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

Before the PR, quickly check:

- No `.env` or secrets committed
- No unnecessary changes to other teams' files
- No unrelated formatting
- OpenAPI updated if the API changed
- New migration added if the database changed
- Latest `main-clone` merged into your branch

Keep PRs small and preferably limited to one feature.