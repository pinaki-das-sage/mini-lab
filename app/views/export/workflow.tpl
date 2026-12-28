{extends file='layout.tpl'}
{block name='head'}
  <link rel="stylesheet" href="{$base_path|escape}/assets/export/ap/dashboard.css">
  <link rel="stylesheet" href="{$base_path|escape}/assets/export/ap/workflow.css">
{/block}
{block name='content'}
<div class="ap" id="ap-export-workflow" data-feeder="{$feeder_config|escape}" data-api="{$base_path|escape}/api/index.php" data-csrf="{$csrf|escape}" data-vendor-sync="{if $can_sync_vendors}1{else}0{/if}">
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
  <div class="ap-export-tabs" role="tablist" aria-label="Export requests">
    <button type="button" role="tab" id="ap-bills-tab" aria-controls="ap-bills-panel" aria-selected="true" data-tab="bills">Bills</button>
    <button type="button" role="tab" id="ap-vendors-tab" aria-controls="ap-vendors-panel" aria-selected="false" tabindex="-1" data-tab="vendors">Vendors <span data-vendor-count></span></button>
  </div>
  <div class="ap-export-grid" id="ap-bills-panel" role="tabpanel" aria-labelledby="ap-bills-tab" data-panel="bills">
    <section aria-labelledby="ap-export-queue-title" data-queue>
      <h2 id="ap-export-queue-title">AP Bill requests</h2>
      <p class="ap-export-status" data-queue-status role="status">Loading bills…</p>
      <p class="ap-export-status" data-queue-empty hidden>Ready bills need approval, Intacct vendor and GL mappings, bill and due dates, and line amounts that match the subtotal.</p>
      <ul class="ap-export-bills" data-queue-bills></ul>
      <div class="ap-actions ap-pagination" aria-label="AP Bill request pages" data-queue-pagination hidden>
        <button type="button" data-queue-previous disabled>Previous</button>
        <span data-queue-page></span>
        <button type="button" data-queue-next disabled>Next</button>
      </div>
    </section>
    <section class="ap-panel ap-export-preview" aria-labelledby="ap-preview-title" data-preview>
      <div class="ap-row"><h2 id="ap-preview-title" tabindex="-1">JSON payload preview</h2><button type="button" data-preview-close hidden>Close</button></div>
      <p class="ap-export-status" data-preview-status role="status">Select an AP Bill request to preview its details.</p>
      <div data-preview-content hidden>
        <div data-preview-details></div>
        <label class="ap-export-json-label" for="ap-export-json">Sage Intacct JSON</label>
        <textarea id="ap-export-json" data-preview-json rows="14" spellcheck="false" readonly wrap="off"></textarea>
        <button type="button" class="ap-primary" data-preview-export hidden>Export</button>
      </div>
    </section>
  </div>
  <section id="ap-vendors-panel" role="tabpanel" aria-labelledby="ap-vendors-tab" data-panel="vendors" hidden>
    <h2>Vendor requests</h2>
    <p>Synchronize local vendors for bills otherwise ready to export.</p>
    <p class="ap-export-status" role="status" data-vendor-status>Loading vendors…</p>
    <ul class="ap-export-bills" data-vendor-list></ul>
  </section>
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
