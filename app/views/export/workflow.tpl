{extends file='layout.tpl'}
{block name='head'}
  <link rel="stylesheet" href="{$base_path|escape}/assets/export/ap/dashboard.css">
  <link rel="stylesheet" href="{$base_path|escape}/assets/export/ap/workflow.css">
{/block}
{block name='content'}
<div class="ap" id="ap-export-workflow" data-feeder="{$feeder_config|escape}">
  <header class="ap-heading ap-row">
    <div><p class="ap-eyebrow">Downstream handoff</p><h1>Ready to export</h1>
      <p>Review a ready AP Bill request, then export its JSON to your clipboard.</p>
    </div>
    <div class="ap-actions">
      <a href="{$base_path|escape}/export/index.php" data-queue-clear hidden>Clear dashboard filters</a>
      <button type="button" data-queue-refresh>Refresh</button>
    </div>
  </header>
  <noscript><p class="ap-message">Enable JavaScript to preview AP Bill requests.</p></noscript>
  <div class="ap-export-grid">
    <section aria-labelledby="ap-export-queue-title" data-queue>
      <h2 id="ap-export-queue-title">AP Bill requests</h2>
      <p class="ap-export-status" data-queue-status role="status">Loading bills…</p>
      <p class="ap-export-status" data-queue-empty hidden>Ready bills need approval, Intacct vendor and GL mappings, bill and due dates, and matching totals. Taxed bills also need matching Intacct tax codes on their positive-amount lines.</p>
      <ul class="ap-export-bills" data-queue-bills></ul>
      <div class="ap-actions ap-pagination" aria-label="AP Bill request pages" data-queue-pagination hidden>
        <button type="button" data-queue-previous disabled>Previous</button>
        <span data-queue-page></span>
        <button type="button" data-queue-next disabled>Next</button>
      </div>
    </section>
    <section class="ap-panel ap-export-preview" aria-labelledby="ap-preview-title" data-preview>
      <h2 id="ap-preview-title" tabindex="-1">JSON payload preview</h2>
      <p class="ap-export-status" data-preview-status role="status">Select an AP Bill request to preview its details.</p>
      <div data-preview-content hidden>
        <div data-preview-details></div>
        <label class="ap-export-json-label" for="ap-export-json">Sage Intacct JSON</label>
        <textarea id="ap-export-json" data-preview-json rows="14" spellcheck="false" readonly wrap="off"></textarea>
        <button type="button" class="ap-primary" data-preview-export hidden>Export</button>
      </div>
    </section>
  </div>
  <div class="ap-toast" data-export-toast hidden>
    <span data-export-toast-text></span>
    <button type="button" aria-label="Dismiss notification" data-export-toast-close>&times;</button>
  </div>
  <div class="ap-sr" role="status" data-export-announcement></div>
</div>
{/block}
{block name='scripts'}
  <script type="module" src="{$base_path|escape}/assets/export/ap/workflow.js"></script>
{/block}
