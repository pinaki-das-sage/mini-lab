<!--
Purpose: Defines Team 1's initial module boundary and shared-data responsibilities.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 1 — Master Data

**Current state:** The schema, login, shared Smarty layout, and permission registry exist. The Master Data page is a placeholder; vendor and GL-account CRUD are still to be built.

The team owns vendor and GL-account CRUD, validation, and local-to-Intacct identifier mapping. Use `../common/db/class.db.php` through `app/bootstrap.php`; all values in SQL must be named binds. Render views through the [shared Smarty helpers](../common/view/web.php), and enforce the registered `vendors` and `gl_accounts` CRUD permissions in each implemented server-side action.

Do not change invoice approval status from this module. Before adding a payment-terms table or tax master table, agree the schema change with the cohort because the Day 1 baseline stores a controlled term code and vendor tax ID only.
