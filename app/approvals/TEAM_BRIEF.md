<!--
Purpose: Gives Team 3 a practical onboarding brief, starter tasks, and completion criteria for the Approval and GL Coding module.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 3 brief — Approval and GL Coding

The team page is currently a placeholder. Login, Smarty views, the Oracle schema, and user permissions are shared foundations; approval and coding workflows remain to be implemented. Enforce the applicable registered `approvals` and `invoices` permissions in server-side actions.

## Your mission

Make invoice decisions reliable and auditable. An approver must see confirmed invoice data and line-level GL coding, make an allowed decision, and leave a permanent event explaining what happened.

## You own

- Invoice line GL-account selection and coding validation.
- Valid workflow transitions into, through, and out of approval.
- Multi-level approval rules appropriate for the mini-project.
- Append-only `APPROVAL_LOGS` events.
- Oracle transaction handling with `beginTransaction()`, `commit()`, and `rollback()`.

## You do not own

- Vendor and GL-account creation (Team 1).
- Original document upload or LLM extraction (Team 2).
- Analytics and Intacct payload transformation/delivery (Team 4).

## Day 1 starting points

1. Read `INVOICES` and `INVOICE_ITEMS` in the [ingestion migrations](../../database/002-ingestion), and `APPROVAL_LOGS` in the [approval migrations](../../database/003-approvals).
2. Inspect seed invoices in `PENDING_APPROVAL`, `APPROVED`, `DRAFT`, `REJECTED`, and `EXTRACTED` states.
3. Write the allowed transitions in plain language before building buttons.
4. Build an invoice detail page showing header values, line items, selected GL accounts, and existing approval events.
5. Implement exactly one guarded transition: `PENDING_APPROVAL` to `APPROVED`.

## Recommended Day 1 state model

| Current state | Allowed next state | Who acts | Required audit event |
| --- | --- | --- | --- |
| `EXTRACTED` | `PENDING_REVIEW` | Reviewer | `SUBMITTED` |
| `PENDING_REVIEW` | `PENDING_APPROVAL` | Reviewer | `SUBMITTED` |
| `PENDING_APPROVAL` | `APPROVED` | Approver | `APPROVED` |
| `PENDING_APPROVAL` | `REJECTED` | Approver | `REJECTED` |
| `PENDING_APPROVAL` | `PENDING_REVIEW` | Approver | `RETURNED` |

Do not allow `APPROVED` invoices to become `EXPORTED`; that is a Team 4 delivery outcome after a separately agreed export workflow.

## Suggested task order

| Order | Task | Learning focus | Deliverable |
| --- | --- | --- | --- |
| 1 | Write state-transition table | Make business rules explicit | Reviewed transition map |
| 2 | Build invoice/line detail page | Relational joins and output escaping | One complete approval view |
| 3 | Add GL coding form | FK validation and active account lookup | Each line can be coded safely |
| 4 | Implement approve transaction | Locking and atomic writes | Status and log update together |
| 5 | Implement reject/return paths | Validation and mandatory comments | Clear rework loop |
| 6 | Add second-level rule | Simple configurable workflow | Amount-based or role-based level 2 |

## Required transaction pattern

For every decision, follow this order:

1. Call `beginTransaction()`.
2. Read the target invoice using `SELECT ... FOR UPDATE` and a bound invoice ID.
3. Confirm its current status is still the expected status and its lines have valid GL coding.
4. Update the invoice status with a bound value.
5. Insert one `APPROVAL_LOGS` event in the same transaction.
6. Call `commit()` only after both writes succeed; otherwise call `rollback()` and display a safe retry message.

This prevents two approvers from silently overwriting each other's decision and prevents a status change with no audit trail.

## Definition of done

- Every decision follows the approved transition table and requires a known actor.
- An approver cannot approve an invoice with missing or inactive GL coding.
- Success produces exactly one matching audit event in the same Oracle transaction.
- A stale or duplicate action is rejected cleanly rather than changing the record twice.
- You demonstrate approval, rejection, and returned-for-correction flows using seed records.

## Questions to resolve together

- What amount threshold needs a second approval level for the exercise?
- Is a comment mandatory for rejection and return? The recommended answer is yes.
- How should the authenticated user's identity be represented in each approval audit event? Use the server-side session identity rather than a free-text browser value.
