{* Displays a single vendor within the Master Data module. *}
{extends file='layout.tpl'}
{block name='content'}
<section id="vendor-details-page" data-api="{$vendor_api_url|escape}" data-source="{$vendor_source|escape}">
  <header class="page-heading vendor-details-heading">
    <div>
      <h1>Vendor Details</h1>
      <p id="vendor-details-subtitle" hidden></p>
    </div>
    <a class="button button--secondary" href="{$base_path|escape}/master_data/index.php">Back to Master Data</a>
  </header>
  <p id="vendor-details-loading" class="notice" role="status">Loading vendor details…</p>
  <p id="vendor-details-error" class="notice notice--error" role="alert" hidden></p>
  <div id="vendor-details-content" hidden>
    <section class="card vendor-details-card" aria-labelledby="vendor-summary-title">
      <h2 id="vendor-summary-title">Summary</h2>
      <div id="vendor-details-summary"></div>
    </section>
    <div id="vendor-details-sections"></div>
  </div>
</section>
{/block}
{block name='scripts'}<script src="{$base_path|escape}/assets/master_data/vendor_details.js?v=1" defer></script>{/block}
