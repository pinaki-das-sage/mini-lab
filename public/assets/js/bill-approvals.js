/**
 * Purpose: Reloads a Bill approvals list when its status or page-size dropdown changes; search and paging run on the server.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
'use strict';

document.querySelectorAll('select[data-autosubmit]').forEach((select) => {
    select.addEventListener('change', () => select.form.submit());
});
