<!--
Purpose: Defines Team 4's initial module boundary for finance analytics and Sage Intacct-ready payload generation.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 4 — Finance Dashboard and Export

**Current state:** The schema, login, shared Smarty layout, and permission registry exist. The Export page is a placeholder; dashboards and payload previews are not implemented. The optional sample-data migration is designed to provide 50 invoices across several statuses.

The team owns read-only dashboard queries, charts, and transformations of approved local records into preview payloads for Sage Intacct AP Bills and Vendors. Use the shared Smarty layout and enforce applicable `exports` permissions in server-side actions.

Do not mark a record exported merely because JSON was generated. A later, approved integration design must distinguish payload preview, delivery attempt, accepted response, and failed response, and must validate the current `/v1/purchasing/bills` and `/v1/accounts-payable/vendors` contract before live integration.
