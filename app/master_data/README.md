<!--
Purpose: Defines Team 1's initial module boundary and shared-data responsibilities.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 1 — Master Data

**Current state**

The Master Data page supports vendor and GL-account lists and details, plus vendor creation. The API uses `vendors.read`, `vendors.create`, and `gl_accounts.read`. Vendor creation also requires a valid CSRF token. Use `../common/db/class.db.php` through `app/bootstrap.php` with named binds for SQL values. Render views through the [shared Smarty helpers](../common/view/web.php).

Do not change invoice approval status from this module. Before adding a payment-terms table or tax master table, agree the schema change with the cohort because the Day 1 baseline stores a controlled term code and vendor tax ID only.
