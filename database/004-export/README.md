<!--
Purpose: Reserves the export team's initial migration folder without adding a no-op migration.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
-->

# Export migrations

The export team has no database objects in the initial schema. Add numbered PHP
migrations only when a database change is needed, following the versioning rules
in the project README.
