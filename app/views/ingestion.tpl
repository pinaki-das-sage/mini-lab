{*
Purpose: Team 2 upload page: sends a document, reads PDF text in the browser and shows the server's draft extraction.
@author    Team 2 (Ingestion)
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='head'}<link rel="stylesheet" href="{$base_path|escape}/assets/css/ingestion.css">{/block}
{block name='content'}
<section id="ingestion-app"
  data-api="{$base_path|escape}/ingestion/index.php/api"
  data-csrf="{$csrf|escape}"
  data-max-bytes="{$max_bytes|escape}"
  data-pdfjs="{$base_path|escape}/assets/vendor/pdfjs/pdf.min.js"
  data-pdfjs-worker="{$base_path|escape}/assets/vendor/pdfjs/pdf.worker.min.js">
  <div class="page-heading"><div><p class="eyebrow">Team 2</p><h1>Ingestion</h1>
  <p>Upload an invoice PDF or photo. Text is read in your browser, then the server turns it into draft values for review.</p></div></div>

  {if $can_upload}
  <form id="upload-form" class="card upload-card" novalidate>
    <label id="drop-zone" class="drop-zone">
      <input id="file-input" name="file" type="file" accept="application/pdf,image/png,image/jpeg" class="sr-only">
      <strong>Choose a file</strong> or drop it here
      <span class="hint">PDF, PNG or JPEG, up to {$max_size_label|escape}</span>
    </label>
    <div id="upload-progress" class="progress" hidden><div class="progress__bar"></div></div>
    <ol id="steps" class="steps" hidden>
      <li data-step="upload">Upload file</li>
      <li data-step="read">Read text</li>
      <li data-step="extract">Extract values</li>
    </ol>
  </form>
  {else}
  <div class="notice">You can view uploads, but uploading needs the invoices create permission.</div>
  {/if}

  <div id="ingestion-message" class="notice" role="status" hidden></div>

  <section id="result" class="card result" hidden>
    <div class="page-heading"><h2 id="result-title">Result</h2><div class="result-actions"><button id="result-read" class="button button--small" type="button" hidden>Read text now</button><a id="result-document" class="button button--secondary button--small" target="_blank" rel="noopener">Open original</a></div></div>
    <div class="result-grid">
      <div><h3>Extracted values</h3><p id="result-extractor" class="hint"></p><div class="table-wrap"><table><tbody id="result-fields"></tbody></table></div>
        <h3>Line items</h3><div class="table-wrap"><table><thead><tr><th>#</th><th>Description</th><th>Qty</th><th>Unit price</th><th>Amount</th></tr></thead><tbody id="result-lines"></tbody></table></div>
        <h3>Issues</h3><ul id="result-issues" class="issues"></ul></div>
      <div><h3>Text read from the document</h3><p id="result-read-info" class="hint read-info"></p><pre id="result-text" class="raw-text"></pre></div>
    </div>
  </section>

  <section class="card recent">
    <div class="page-heading"><h2>Recent uploads</h2><button id="refresh-uploads" class="button button--secondary button--small" type="button">Refresh</button></div>
    <div class="table-wrap"><table><thead><tr><th>ID</th><th>File</th><th>Type</th><th>Size</th><th>Status</th><th>Uploaded</th><th></th></tr></thead>
    <tbody id="upload-rows"><tr><td colspan="7">Loading…</td></tr></tbody></table></div>
  </section>
</section>
{/block}
{block name='scripts'}<script src="{$base_path|escape}/assets/js/ingestion.js" defer></script>{/block}
