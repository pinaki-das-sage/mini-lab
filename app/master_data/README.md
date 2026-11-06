<!--
Purpose: Defines Team 1's initial module boundary and shared-data responsibilities.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Team 1 — Master Data

Own vendor and GL-account CRUD, validation, and local-to-Intacct identifier mapping. Use `../common/db/class.db.php` through `app/bootstrap.php`; all values in SQL must be named binds.

Do not change invoice approval status from this module. Before adding a payment-terms table or tax master table, agree the schema change with the cohort because the Day 1 baseline stores a controlled term code and vendor tax ID only.
