<?php
/**
 * Purpose: Provides Team 1's starter page for vendor and GL-account work.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

intelliFlowRenderPageStart('Master Data');
?>
<p class="eyebrow">Team 1</p>
<h1>Master Data</h1>
<p>Start with vendors and GL accounts. The baseline schema exposes stable local IDs and separate Intacct mapping IDs.</p>
<div class="callout">
    <strong>First exercise:</strong> Build a read-only vendor list using <code>OracleDatabase::select()</code>, then add a bound-parameter vendor search.
</div>
<?php intelliFlowRenderPageEnd(); ?>
