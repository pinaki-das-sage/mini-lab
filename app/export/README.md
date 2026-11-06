<!--
Purpose: Defines Team 4's initial module boundary for finance analytics and Sage Intacct-ready payload generation.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 4 — Finance Dashboard and Export

Own read-only dashboard queries, charts, and transformations of approved local records into preview payloads for Sage Intacct AP Bills and Vendors. The Day 1 seed data gives this team 50 invoices across several statuses without waiting for UI forms.

Do not mark a record exported merely because JSON was generated. A later, approved integration design must distinguish payload preview, delivery attempt, accepted response, and failed response, and must validate the current `/v1/purchasing/bills` and `/v1/accounts-payable/vendors` contract before live integration.
