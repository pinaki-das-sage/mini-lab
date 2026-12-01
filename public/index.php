<?php
/**
 * Purpose: Provides the IntelliFlow Hub Day 1 landing page and links to each team's starter module.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

intelliFlowRenderPageStart('Day 1 Starter Kit');
?>
<section class="hero">
    <p class="eyebrow">Graduate onboarding mini-project</p>
    <h1>Invoice processing, built one clear step at a time.</h1>
    <p>
        Upload an invoice, verify AI extraction, code and approve it, then create an
        Intacct-ready payload preview. Each team owns one part of the workflow.
    </p>
</section>

<section class="card-grid" aria-label="Team modules">
    <article class="card">
        <h2>Team 1: Master Data</h2>
        <p>Vendors, GL accounts, controlled payment terms, and local-to-Intacct mapping IDs.</p>
        <a href="/master_data/">Open Master Data</a>
    </article>
    <article class="card">
        <h2>Team 2: Ingestion</h2>
        <p>Secure file intake, server-side AI extraction, and a verification experience.</p>
        <a href="/ingestion/">Open Ingestion</a>
    </article>
    <article class="card">
        <h2>Team 3: Approvals</h2>
        <p>GL coding, multi-level decisions, transaction safety, and audit history.</p>
        <a href="/approvals/">Open Approvals</a>
    </article>
    <article class="card">
        <h2>Team 4: Export</h2>
        <p>Finance metrics, Chart.js-ready data, and payload preview generation.</p>
        <a href="/export/">Open Export</a>
    </article>
</section>

<section class="callout">
    <h2>Before writing feature code</h2>
    <p>
        Run the Oracle schema and seed scripts, create your ignored local <code>.env</code> configuration,
        and read your team's README under <code>app/</code>. The first UI pages deliberately do
        not connect to Oracle, so the application can be introduced before credentials are shared.
    </p>
</section>
<?php intelliFlowRenderPageEnd(); ?>
