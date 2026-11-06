<?php
/**
 * Purpose: Provides Team 2's starter page for secure invoice ingestion and AI extraction work.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/bootstrap.php';

intelliFlowRenderPageStart('Ingestion');
?>
<p class="eyebrow">Team 2</p>
<h1>Ingestion and AI Engine</h1>
<p>Build a browser upload flow, but keep provider calls and API credentials in PHP on the server.</p>
<div class="callout">
    <strong>First exercise:</strong> Define the extraction JSON contract before calling an LLM, then make the reviewer confirm every value before it reaches an invoice record.
</div>
<?php intelliFlowRenderPageEnd(); ?>
