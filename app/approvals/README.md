<!--
Purpose: Defines Team 3's initial module boundary for approval workflow, GL coding, and audit integrity.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 3 — Approval and GL Coding

Own line-item GL coding, state transitions, multi-level approval rules, and `APPROVAL_LOGS`. Any decision that changes `INVOICES.STATUS` must write its audit event in the same `OracleDatabase` transaction.

For concurrent actions, first read the invoice with `SELECT ... FOR UPDATE` inside the transaction, validate the expected current status, then write the status and the audit log before committing.
