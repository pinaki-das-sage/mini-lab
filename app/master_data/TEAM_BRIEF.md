<!--
Purpose: Gives Team 1 a practical onboarding brief, starter tasks, and completion criteria for the Master Data module.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 1 brief — Master Data

The team page is currently a placeholder. Login, Smarty views, the Oracle schema, and user permissions are shared foundations. The Master Data API now supports vendor and GL-account reads, creation, partial updates, and soft deactivation; UI forms remain future work. Mutations use action-specific POST endpoints with the registered `vendors` and `gl_accounts` permissions.

## Your mission

Build the trustworthy reference data that every other IntelliFlow Hub module uses. Your first users need to create, find, view, and maintain vendors and GL accounts without introducing duplicates or unsafe SQL.

## You own

- `VENDORS` and `GL_ACCOUNTS` records.
- Local business identifiers (`VENDOR_CODE`, `ACCOUNT_NUMBER`) and Intacct mapping identifiers (`INTACCT_VENDOR_ID`, `INTACCT_GL_ACCOUNT_ID`).
- Input validation and friendly validation errors for vendor and GL-account screens.
- Read-only lookup data that Teams 2 and 3 can reuse when they verify invoices and assign GL codes.

## You do not own

- Uploading or AI extraction (Team 2).
- Changing `INVOICES.STATUS` or writing `APPROVAL_LOGS` (Team 3).
- Sage Intacct delivery or export status (Team 4).

## Day 1 starting points

1. Read the [master data migrations](../../database/001-master-data), especially the `VENDORS` and `GL_ACCOUNTS` constraints.
2. Run `./migration.sh --with-seed` in a disposable development schema and inspect the 50 sample records of each type.
3. Read `../common/db/class.db.php`. Every SQL value must be passed as a named bind variable.
4. Use the existing authenticated GET endpoints for vendor and GL-account lookups.
5. Add UI forms that call the existing POST create, update, and deactivate actions.

## Suggested task order

| Order | Task | Learning focus | Deliverable |
| --- | --- | --- | --- |
| 1 | Draw the vendor and GL-account field list | Translate schema into UI needs | One-page field/reference map |
| 2 | Build vendor and GL list pages | `select()` and HTML escaping | Two read-only lists with empty states |
| 3 | Add search and status filters | Named OCI binds and query parameters | Search works without SQL concatenation |
| 4 | Add create forms | Server-side validation | New vendor and GL-account records |
| 5 | Add guarded edit forms | Unique-constraint error handling | Updates change `UPDATED_AT` |
| 6 | Provide lookup endpoints/helpers | Reusable module boundaries | Team 2/3 can select active vendors/GL accounts |

## Important rules

- Treat database constraints as the final protection, but still validate input in PHP so users receive clear messages.
- Do not use `SELECT MAX(VENDOR_ID) + 1`. Insert with `VENDORS_SEQ.NEXTVAL` or `GL_ACCOUNTS_SEQ.NEXTVAL` in reviewed SQL.
- `INTACCT_VENDOR_ID` and `INTACCT_GL_ACCOUNT_ID` are local mapping fields, not proof that any record was sent to Sage Intacct.
- Keep vendor tax IDs masked in list pages. Do not log tax IDs.
- Payment terms are currently controlled values in `VENDORS.PAYMENT_TERM_CODE`; do not add a new table without agreeing a schema change with the cohort.

## Definition of done

- A user can list, search, create, and update vendors and GL accounts.
- Duplicate codes and invalid status/term values show useful errors and do not corrupt data.
- Every query containing a value uses a named bind through `OracleDatabase`.
- Team 2 can obtain active vendors, and Team 3 can obtain active GL accounts, without copying SQL into their modules.
- You demonstrate the feature with seed data and one newly created record.

## Questions to resolve together

- Which vendor fields are mandatory at invoice-capture time versus optional until later review?
- Will multiple legal entities require vendor/location mappings in this mini-project, or is one local entity sufficient?
- Should inactive GL accounts remain visible on historical invoices but disappear from new-code selection? The recommended answer is yes.
