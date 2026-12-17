{* Displays a single vendor within the Master Data module. *}
{extends file='layout.tpl'}
{block name='content'}
<section id="vendor-details-page" data-api="{$vendor_api_url|escape}" data-source="{$vendor_source|escape}">
  <header class="page-heading vendor-details-heading">
    <h1 id="vendor-details-title">Vendor Details</h1>
    <a class="button button--secondary" href="{$base_path|escape}/master_data/index.php">Back to Master Data</a>
  </header>
  <p id="vendor-details-loading" class="notice" role="status">Loading vendor details…</p>
  <p id="vendor-details-error" class="notice notice--error" role="alert" hidden></p>
  <div id="vendor-details-content" hidden>
    <div id="vendor-details-tabs" role="tablist" aria-label="Vendor details"></div>
    <div id="vendor-details-panels"></div>
  </div>
</section>
{/block}
{block name='scripts'}<script src="{$base_path|escape}/assets/master_data/vendor_details.js?v=2" defer></script>{/block}
