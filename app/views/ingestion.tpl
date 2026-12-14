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
  data-server-read="{if $server_read_available}1{else}0{/if}"
  data-pdfjs="{$base_path|escape}/assets/vendor/pdfjs/pdf.min.js"
  data-pdfjs-worker="{$base_path|escape}/assets/vendor/pdfjs/pdf.worker.min.js"
  data-tesseract="{$base_path|escape}/assets/vendor/tesseract/tesseract.min.js"
  data-tesseract-worker="{$base_path|escape}/assets/vendor/tesseract/worker.min.js"
  data-tesseract-core="{$base_path|escape}/assets/vendor/tesseract/core"
  data-tesseract-lang="{$base_path|escape}/assets/vendor/tesseract/lang">
  <div class="page-heading"><div><p class="eyebrow">Team 2</p><h1>Ingestion</h1>
  <p>Upload an invoice PDF or photo. Text is read in your browser (pdf.js, or OCR for photos and scans), then the server turns it into draft values for review. Unclear photos and scans get a second reading on the server.</p></div></div>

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
      <li data-step="server" hidden>Server re-read</li>
    </ol>
  </form>
  {else}
  <div class="notice">You can view uploads, but uploading needs the invoices create permission.</div>
  {/if}
  {if $user.role === 'admin'}<p class="hint server-status">Server reading: {if $server_read_available}available (unclear bills get a second reading with RapidOCR){else}not set up. Run tools/setup_reader.sh on the server{/if}</p>{/if}

  <div id="ingestion-message" class="notice" role="status" hidden></div>

  <section id="result" class="card result" hidden>
    <div class="page-heading"><h2 id="result-title">Result</h2><div class="result-actions"><button id="result-read" class="button button--small" type="button" hidden>Read text now</button><button id="result-server-read" class="button button--secondary button--small" type="button" hidden>Try again on the server</button></div></div>
    <div class="result-grid">
      <div><h3>Extracted values</h3><p id="result-extractor" class="hint"></p><div class="table-wrap"><table><tbody id="result-fields"></tbody></table></div>
        <h3>Line items</h3><div class="table-wrap"><table><thead><tr><th>#</th><th>Description</th><th>Qty</th><th>Unit price</th><th>Amount</th></tr></thead><tbody id="result-lines"></tbody></table></div>
        <h3>Issues</h3><ul id="result-issues" class="issues"></ul></div>
      <div class="doc-pane">
        <p id="result-read-info" class="hint read-info"></p>
        <div class="tabs" role="tablist" aria-label="Document view">
          <button id="tab-original" class="tab" type="button" role="tab" aria-selected="true" aria-controls="panel-original">Original document</button>
          <button id="tab-browser-text" class="tab" type="button" role="tab" aria-selected="false" aria-controls="panel-browser-text">Browser text</button>
          <button id="tab-server-text" class="tab" type="button" role="tab" aria-selected="false" aria-controls="panel-server-text">Server text</button>
          <button id="tab-json" class="tab" type="button" role="tab" aria-selected="false" aria-controls="panel-json">Extracted JSON</button>
        </div>
        <div id="panel-original" role="tabpanel" aria-labelledby="tab-original">
          <div id="result-preview" class="preview"></div>
          <a id="result-document" class="hint" target="_blank" rel="noopener">Open in new tab</a>
        </div>
        <div id="panel-browser-text" role="tabpanel" aria-labelledby="tab-browser-text" hidden><pre id="result-browser-text" class="raw-text"></pre></div>
        <div id="panel-server-text" role="tabpanel" aria-labelledby="tab-server-text" hidden><pre id="result-server-text" class="raw-text"></pre></div>
        <div id="panel-json" role="tabpanel" aria-labelledby="tab-json" hidden><pre id="result-json" class="raw-text"></pre></div>
      </div>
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
