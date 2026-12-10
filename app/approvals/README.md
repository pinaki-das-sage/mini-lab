<!--
Purpose: Defines Team 3's initial module boundary for approval workflow, GL coding, and audit integrity.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 3 — Approval and GL Coding

**Current state:** The Approvals page lists the signed-in approver's queue (level 1 or level 2) with approve and reject actions. The rules live in `services/ApprovalTransitions.php`, decisions in `services/ApprovalService.php`, and the JSON API in `api/routes.php` (`GET /approvals/queue?level=1|2`, `POST /approvals/invoices/{id}/decision`). Approval state is derived from `APPROVAL_LOGS`; no extra `INVOICES` columns are used. Run `php app/approvals/tests/test_approval_transitions.php`, `test_approval_service.php` and `test_approval_api.php`.

The team owns line-item GL coding, state transitions, multi-level approval rules, and `APPROVAL_LOGS`. Use the shared Smarty layout and enforce applicable `approvals` and `invoices` permissions in server-side actions. Any decision that changes `INVOICES.STATUS` must write its audit event in the same `OracleDatabase` transaction.

For concurrent actions, first read the invoice with `SELECT ... FOR UPDATE` inside the transaction, validate the expected current status, then write the status and the audit log before committing.
