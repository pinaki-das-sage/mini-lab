# IntelliFlow Hub - Approvals Design

## 1. Introduction

IntelliFlow Hub is a graduate learning app (PHP 8, Oracle 19c via OCI8, Smarty views, session login). Invoices are uploaded, extracted by Ingestion, coded to GL accounts, approved in IntelliFlow, and later exported by Team 4.

This document covers the approvals section only:

- Line-level GL coding and its validation.
- Invoice status transitions through approval.
- Two-level chained approval, with a separate screen for each level.
- Append-only `APPROVAL_LOGS` audit events written in the same Oracle transaction as every status change.

Approval is IntelliFlow-only. Nothing is sent to Sage Intacct in this phase.

Goals:

- An approver sees confirmed invoice data and GL coding, makes an allowed decision, and leaves a permanent event.
- A status change and its audit event succeed or fail together.
- A stale, duplicate, or unauthorized action changes nothing.

## 2. Terminology

| Term | Meaning |
|---|---|
| X | Amount threshold. Total <= X needs one approval, total > X needs two. Value not decided yet. |
| Required levels | `INVOICES.REQUIRED_APPROVAL_LEVELS`, 1 or 2, set at submit. |
| Current level | `INVOICES.CURRENT_APPROVAL_LEVEL`, levels approved so far in the live cycle (0, 1, or 2). |
| Approval cycle | Everything logged after the latest SUBMITTED row of an invoice. A resubmit starts a new cycle. |

## 3. Requirements

Decisions:

- Roles stay admin and non-admin. User types are defined by permission flags.
- Exactly two chained levels. Total <= X needs level 1. Total > X needs level 1, then level 2. Level 2 acts only after level 1 approves.
- Approver 1 covers every invoice <= X and also level 1 of invoices > X. Approver 2 is the additional level for invoices > X only and never acts on invoices <= X.
- The level 1 and level 2 approvers of an invoice must be different people. The submitter cannot approve their own invoice.
- A rejection reason is mandatory and stored in `APPROVAL_LOGS.COMMENTS`. A rejected invoice goes back to the submitter, who fixes and resubmits. Approval restarts at level 1.
- APPROVED is final and read-only. There is no admin cancel or correction.
- Every action is logged (SUBMITTED, APPROVED per level, REJECTED with reason).
- `MODIFIED_BY` comes from the server session, never from request input.
- Admin creates users and permissions. Admins may approve at either level, and the same person may approve both levels.

## 4. Screens

Each approval level has its own screen. Users with only one level flag see only that screen.

| Screen | Route (proposed) | Who | Content |
|---|---|---|---|
| Users and permissions | `public/users/index.php` (exists) | admin | Create users, tick permissions. Needs deactivate for users with history. |
| My invoices | `public/approvals/my_invoices.php` | `invoices` read | Own invoices only. Status text, rejection reason, submit and resubmit, GL coding edit. |
| Level 1 approvals | `public/approvals/level1.php` | `approval_level_1` update | Queue of invoices waiting for level 1. Invoice detail, approve, reject with reason, bulk approve. |
| Level 2 approvals | `public/approvals/level2.php` | `approval_level_2` update | Queue of invoices already approved at level 1 and needing level 2. Shows the level 1 approver and time. Approve, reject with reason, bulk approve. |

Notes:

- Each screen has its own queue and its own action endpoint. A level 1 action posted to the level 2 endpoint (or the reverse) is refused.
- Invoice detail (header, lines, GL accounts, history) is one shared Smarty partial used by all three invoice screens. Only the buttons differ.
- Level 1 queue: `STATUS = 'PENDING_APPROVAL' AND CURRENT_APPROVAL_LEVEL = 0 AND CREATED_BY IS NOT NULL`.
- Level 2 queue: `STATUS = 'PARTIALLY_APPROVED' AND CURRENT_APPROVAL_LEVEL = 1 AND REQUIRED_APPROVAL_LEVELS = 2 AND CREATED_BY IS NOT NULL`.
- Status text for users: "Waiting for level 1", "Waiting for level 2", "Rejected at level N: reason", "Approved".

User setups (all non-admin):

| User type | invoices | approvals | approval_level_1 | approval_level_2 |
|---|---|---|---|---|
| Normal user | Create, Read, Update | Read | none | none |
| Approver 1 | Read | Read | Update | none |
| Approver 2 | Read | Read | none | Update |

## 5. Scope and dependencies

In scope: Smarty pages and POST actions, ApprovalService, transition table, GL coding validation, two new permission objects, `APPROVAL_LOGS`, light logging of decisions and errors, threshold X in config.

Out of scope: vendor and GL creation (Team 1), upload and extraction (Team 2), dashboards and Intacct export (Team 4), any Intacct call, background jobs, caching, new roles.

| Team | Need |
|---|---|
| Team 1, Master Data | `GL_ACCOUNTS` has a reliable active/inactive flag. |
| Team 2, Ingestion | Hands over invoices as EXTRACTED with `CREATED_BY` set. |
| Team 4, Export | Reads APPROVED only. Approvals never writes EXPORTED, `INTACCT_BILL_ID`, or `EXPORTED_AT`. |
| Shared foundation | Session login, CSRF, Smarty layout, permission registry, OracleDatabase transactions. |

## 6. Security

- Every single and bulk action calls the permission check on the server. Approval actions check the `approval_level_N` flags of the session user directly. `intelliFlowCan()` returns true for admin on everything, so it must not be what makes an admin an approver.
- Identity (`MODIFIED_BY`, `MODIFIED_BY_USER_ID`) comes only from the session.
- Separation of duties is checked inside the transaction.
- My invoices filters on `CREATED_BY`, because object-level permissions alone would show every invoice.
- All SQL values are named binds. All output is escaped. Every POST validates CSRF.
- Log rows are never updated or deleted.

## 7. Cost of support

- Every decision has a log row (who, level, when, why), so questions are answered from the database.
- Stale and duplicate actions return a clear message and change nothing, so no data repair is needed.
- Error logs include invoice ID, user ID, action, and expected versus actual status and level.
- By decision, an approved invoice cannot be corrected in IntelliFlow.

## 8. Details

### 8.1 Transitions

Approvals uses EXTRACTED, PENDING_APPROVAL, PARTIALLY_APPROVED, APPROVED, and REJECTED, and never writes EXPORTED or EXPORT_FAILED. Any other transition is refused. The table lives in one server-side structure (`ApprovalTransitions`) used by the service and the screens.

| # | From | To | Actor | Log (action, level) |
|---|---|---|---|---|
| T1 | EXTRACTED | PENDING_APPROVAL, level 0. Sets required levels (1 if total <= X, else 2). | Creator with invoices update | SUBMITTED, 1 |
| T2 | PENDING_APPROVAL, level 0 | APPROVED if required is 1, else PARTIALLY_APPROVED, level 1 | approval_level_1 | APPROVED, 1 |
| T3 | PARTIALLY_APPROVED, level 1 | APPROVED | approval_level_2 | APPROVED, 2 |
| T4 | PENDING_APPROVAL, level 0 | REJECTED, level 0 | approval_level_1, reason required | REJECTED, 1 |
| T5 | PARTIALLY_APPROVED, level 1 | REJECTED, level 0 | approval_level_2, reason required | REJECTED, 2 |
| T6 | REJECTED | PENDING_APPROVAL, level 0. Recomputes required levels. | Creator with invoices update | SUBMITTED, 1 |

SUBMITTED is logged with level 1 because the existing check constraint rejects level 0. Level 0 exists only in `CURRENT_APPROVAL_LEVEL`.

Header and GL coding edits are allowed only in EXTRACTED or REJECTED, by the creator. Approvers see the coding but cannot edit it.

A rejection by either level goes to the submitter, never to the other approver. If level 2 rejects, the level 1 approval stays in history but no longer counts.

### 8.2 Transaction pattern

For every decision:

1. Authorize and read the actor from the session.
2. `beginTransaction()`.
3. `SELECT ... FROM INVOICES WHERE INVOICE_ID = :id FOR UPDATE`.
4. Confirm status and level are still what the transition expects. Otherwise roll back with a "stale action" message.
5. Check rules: not the submitter, every line has an active GL account (approve), reason present (reject).
6. `UPDATE INVOICES` with named binds.
7. Insert exactly one `APPROVAL_LOGS` row.
8. `commit()`. On any error, `rollback()` and show a safe retry message.

Bulk approve runs this once per invoice, each in its own transaction, and reports success or failure per invoice. Bulk reject is out of scope because each rejection needs its own reason.

### 8.3 Tests

- Allowed transition succeeds with exactly one log row. Disallowed transition changes nothing.
- Approve with a missing or inactive GL account fails with line errors.
- Reject without a reason (or whitespace only) fails.
- Level 2 cannot act before level 1 approves in the current cycle, and never sees invoices <= X.
- Total <= X is APPROVED after level 1. Total > X waits for level 2.
- Resubmit after a level 2 rejection ignores the old level 1 approval.
- Stale or double-click action is refused. Two concurrent decisions produce one winner and one log row.
- Self-approval and same person at both levels are blocked.
- A level 1 action sent to the level 2 endpoint (and the reverse) is refused. An admin without approval flags cannot approve.
- Bulk approve with one failing invoice reports per-invoice results.
- A normal user cannot see another user's invoices.
- `MODIFIED_BY` ignores request input. Approval never writes export fields.

## 9. Workloads and execution paths

| ID | Workload | Result |
|---|---|---|
| W1 | Creator submits an EXTRACTED invoice | PENDING_APPROVAL, level 0, required levels set, one SUBMITTED row. |
| W2 | Approver 1 approves, total <= X | APPROVED, one APPROVED level 1 row. |
| W3 | Approver 1 approves, total > X | Becomes PARTIALLY_APPROVED, level 1. Moves from the level 1 screen to the level 2 screen. |
| W4 | Approver 2 approves | APPROVED, one APPROVED level 2 row. |
| W5 | Approver rejects with a reason | REJECTED, level 0, one REJECTED row with the reason. |
| W6 | Creator fixes and resubmits | PENDING_APPROVAL, level 0, new SUBMITTED row, new cycle. |
| W7 | Second click on an approved invoice | Refused, no change, no log row. |

Example for W5 and W6 (illustrative log IDs):

| Log ID | Action | Level | By | Cycle |
|---|---|---|---|---|
| 101 | SUBMITTED | 1 | submitter | 1 |
| 102 | APPROVED | 1 | approver 1 | 1 |
| 103 | REJECTED ("wrong GL") | 2 | approver 2 | 1 |
| 104 | SUBMITTED | 1 | submitter | 2 (current) |

After row 104 the cycle start is 104, so row 102 no longer counts and the invoice returns to the level 1 screen. Rows 101 to 103 stay visible under "Submission 1".
