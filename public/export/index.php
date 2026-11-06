<?php
/**
 * Purpose: Provides Team 4's starter page for dashboards and Sage Intacct-ready payload preview work.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

intelliFlowRenderPageStart('Finance Export');
?>
<p class="eyebrow">Team 4</p>
<h1>Finance Dashboard and Export</h1>
<p>The seed script provides data for status, vendor, amount, and approval-turnaround dashboard exercises from day one.</p>
<div class="callout">
    <strong>First exercise:</strong> Render approved-invoice metrics, then transform one approved record into a JSON preview. Do not send it to a live service in this project phase.
</div>
<?php intelliFlowRenderPageEnd(); ?>
