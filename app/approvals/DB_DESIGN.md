# IntelliFlow Hub - Approvals Database Design

## 1. Schema additions

### INVOICES

| Column | Type | Rule | Why |
|---|---|---|---|
| CREATED_BY | NUMBER(12) | FK to APP_USERS through FK_INVOICES_CREATED_BY | Owner of the invoice. Drives My invoices, only-the-creator-can-submit, and cannot-approve-your-own-invoice rules. Nullable for existing rows. |
| REQUIRED_APPROVAL_LEVELS | NUMBER(3) | Must be 1 or 2 | Set at submit: 1 if total is at most X, otherwise 2. Stored on the invoice so later threshold changes do not alter in-flight invoices. Empty until first submit. |
| CURRENT_APPROVAL_LEVEL | NUMBER(3) | Must be 0, 1, or 2 | Tracks how many levels have approved in the current cycle. Enforces level ordering and drives queue queries. Reset to 0 on rejection. |

The approval levels live on the invoice, not only in the logs. This keeps queue queries and locked-transaction checks simple, while `APPROVAL_LOGS` remains the audit trail.

### APPROVAL_LOGS

| Column | Type | Why |
|---|---|---|
| MODIFIED_BY_USER_ID | NUMBER(12) | Stores the real actor identity. Rules such as "level 2 approver is not the level 1 approver" compare user IDs, not text. Nullable for seed rows. |
| MODIFIED_BY | Existing VARCHAR2, renamed from ACTED_BY | Preserves the username as it was at action time. |

Both actor columns are filled from the server session, never from form or request input.

## 2. Constraints and indexes

### Constraints

| Constraint | Table | Why |
|---|---|---|
| FK_INVOICES_CREATED_BY | INVOICES | Owner must be a real user |
| FK_APPROVAL_LOGS_USER | APPROVAL_LOGS | Actor must be a real user |
| CK_INVOICES_REQUIRED_LEVELS | INVOICES | Only a one-level or two-level chain exists |
| CK_INVOICES_CURRENT_LEVEL | INVOICES | Progress cannot leave the chain |
| CK_INVOICES_APPROVAL_PROGRESS | INVOICES | Rejects impossible states such as level 2 on an invoice that needs one level |
| CK_APPROVAL_LOGS_REJECT_REASON | APPROVAL_LOGS | A rejection always has a reason, even if PHP validation is bypassed |
| CK_INVOICES_STATUS | INVOICES | Allows PARTIALLY_APPROVED (migration 010) |

### Indexes

| Index | Table and columns | Query it serves |
|---|---|---|
| IX_INVOICES_CREATED_BY_STATUS | INVOICES (CREATED_BY, STATUS) | My invoices, filtered by owner and status |
| IX_INVOICES_APPROVAL_QUEUE | INVOICES (STATUS, CURRENT_APPROVAL_LEVEL, REQUIRED_APPROVAL_LEVELS) | Level 1 and level 2 approver queues |
| IX_APPROVAL_LOGS_USER | APPROVAL_LOGS (MODIFIED_BY_USER_ID) | Foreign key lookups, including deleting or deactivating a user |

The existing index IX_APPROVAL_LOGS_INVOICE_DATE (INVOICE_ID, MODIFIED_AT) already covers history and cycle queries, so no additional invoice-based log index is added.

## 3. Migration files

The DDL is in `database/008-approval-workflow/`:

- 001-add-invoice-created-by.php
- 002-add-invoice-approval-levels.php
- 003-add-approval-log-user.php
- 004-add-approval-log-reason-check.php
- 005-create-invoice-owner-index.php
- 006-create-invoice-queue-index.php
- 007-create-approval-log-user-index.php

The column rename is in `database/009-approval-column-rename/`:

- 001-rename-approval-log-actor-columns.php

The status check change is in `database/010-approval-partial-status/`:

- 001-drop-invoice-status-check.php
- 002-add-invoice-status-check.php

## 4. Approval state model

| Event | STATUS | CURRENT_APPROVAL_LEVEL | REQUIRED_APPROVAL_LEVELS | Log row |
|---|---|---|---|---|
| Extracted | EXTRACTED | 0 | Empty | None |
| Submit or resubmit | PENDING_APPROVAL | 0 | 1 if total is at most X, else 2; set again on every submit | SUBMITTED, level 1 |
| Level 1 approves, 1 level required | APPROVED | 1 | 1 | APPROVED, level 1 |
| Level 1 approves, 2 levels required | PARTIALLY_APPROVED | 1 | 2 | APPROVED, level 1 |
| Level 2 approves | APPROVED | 2 | 2 | APPROVED, level 2 |
| Reject at either level | REJECTED | 0 | Unchanged | REJECTED with COMMENTS, at that level |

SUBMITTED rows use level 1 because the existing check on `APPROVAL_LOGS` requires `APPROVAL_LEVEL > 0`. Level 0 exists only on the invoice.

APPROVED is final. The approval code never sets EXPORTED, INTACCT_BILL_ID or EXPORTED_AT. Team 4 reads APPROVED only.

## 5. Legacy rows

An invoice with an empty `CREATED_BY` is legacy and read-only. Only that column decides it. An empty `REQUIRED_APPROVAL_LEVELS` is normal for any invoice that has not been submitted yet.

- The 50 seed invoices have no owner, so they are legacy and cannot be submitted or approved.
- The mock script and the Ingestion handoff must set `CREATED_BY` to the uploading user. Otherwise a new invoice would be treated as legacy.
- Approver queues exclude legacy rows with an explicit `CREATED_BY IS NOT NULL`.
- In development, a dev-only script assigns owners to the seed invoices. No migration does, because migrations also run in production.

## 6. User types and stored permissions

All three non-admin types are stored as `USER_ROLE = 'non-admin'`. Admin is stored as `USER_ROLE = 'admin'` and passes every general permission check, so it normally has no permission rows. The one exception is approval: an admin has no automatic approval rights and can approve only where `approval_level_1` or `approval_level_2` is explicitly assigned to that account.

| User type | invoices | approvals | approval_level_1 | approval_level_2 |
|---|---|---|---|---|
| Normal user | create, read, update | read | None | None |
| Level 1 approver | read | read | update | None |
| Level 2 approver | read | read | None | update |
| Admin | Implicit | Implicit | Only if assigned | Only if assigned |

On `approval_level_1` and `approval_level_2`, only `CAN_UPDATE` has meaning: it grants the ability to approve or reject at that level. The flag works the same for admin and non-admin users. Approval checks read these two flags directly, not through the general permission check, which always passes for admin. An admin with no assigned flag cannot approve. Admin accounts hold permission rows only for these two objects, and only when assigned.
