<?php
/**
 * Purpose: Renders the shared HTML opening markup and navigation for all IntelliFlow Hub pages.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */

declare(strict_types=1);

/**
 * Starts a standard IntelliFlow Hub HTML page.
 */
function intelliFlowRenderPageStart(string $title): void
{
    $safeTitle = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

    echo <<<HTML
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{$safeTitle} | IntelliFlow Hub</title>
    <link rel="stylesheet" href="/assets/css/app.css">
    <script src="/assets/js/app.js" defer></script>
</head>
<body>
    <header class="site-header">
        <div class="site-header__inner">
            <a class="brand" href="/">IntelliFlow Hub</a>
            <nav aria-label="Primary navigation">
                <a href="/master_data/">Master Data</a>
                <a href="/ingestion/">Ingestion</a>
                <a href="/approvals/">Approvals</a>
                <a href="/export/">Export</a>
            </nav>
        </div>
    </header>
    <main class="page-shell">
HTML;
}
