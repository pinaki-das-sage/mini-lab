{*
Purpose: Team 2 upload page: uploads one or many documents, reads their text in the browser or on the server, splits
PDFs holding several bills, and lets a reviewer correct the values and confirm them into an invoice.
@author    Team 2 (Ingestion)
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='head'}<link rel="stylesheet" href="{$base_path|escape}/assets/css/ingestion.css?v={$asset_version|escape}">{/block}
{block name='content'}
<section id="ingestion-app"
  data-api="{$base_path|escape}/ingestion/index.php/api"
  data-csrf="{$csrf|escape}"
  data-max-bytes="{$max_bytes|escape}"
  data-batch-max-files="{$batch_max_files|escape}"
  data-batch-max-bytes="{$batch_max_bytes|escape}"
  data-can-view="{if $can_view}1{else}0{/if}"
  data-can-upload="{if $can_upload}1{else}0{/if}"
  data-can-edit="{if $can_edit}1{else}0{/if}"
  data-can-submit="{if $can_submit}1{else}0{/if}"
  data-user-id="{$user_id|escape}"
  data-is-admin="{if $is_admin}1{else}0{/if}"
  data-server-read="{if $server_read_available}1{else}0{/if}"
  data-pdfjs="{$base_path|escape}/assets/vendor/pdfjs/pdf.min.js"
  data-pdfjs-worker="{$base_path|escape}/assets/vendor/pdfjs/pdf.worker.min.js"
  data-tesseract="{$base_path|escape}/assets/vendor/tesseract/tesseract.min.js"
  data-tesseract-worker="{$base_path|escape}/assets/vendor/tesseract/worker.min.js"
  data-tesseract-core="{$base_path|escape}/assets/vendor/tesseract/core"
  data-tesseract-lang="{$base_path|escape}/assets/vendor/tesseract/lang">
  <section id="workspace-screen" class="workspace-screen">
    <header class="workspace-header">
      <div><h1>Ingestion</h1><p>Manage uploaded invoices, review extracted details, and track submissions.</p></div>
      {if $can_upload}<button id="open-upload-modal" class="button" type="button">+ Upload Invoices</button>{/if}
    </header>

    <section class="summary-cards" aria-label="Invoice summary">
      <article class="summary-card"><h2>Total Invoices</h2><p id="summary-total" class="summary-card__value" aria-live="polite">Loading…</p></article>
      <article class="summary-card"><h2>Needs Review</h2><p id="summary-needs-review" class="summary-card__value" aria-live="polite">Loading…</p></article>
      <article class="summary-card"><h2>Submitted</h2><p id="summary-submitted" class="summary-card__value" aria-live="polite">Loading…</p></article>
      <p id="summary-error" class="summary-error" role="status" hidden></p>
    </section>

    <div class="workspace-filters" role="search" aria-label="Filter invoices">
      <label class="workspace-search"><span class="sr-only">Search invoices</span>
        <input id="workspace-search" type="search" placeholder="Search upload ID, filename, vendor, invoice number" autocomplete="off">
      </label>
      <label><span class="sr-only">Status</span>
        <select id="workspace-status">
          <option value="">Status: All</option>
          <option value="UPLOADED">Uploaded</option><option value="EXTRACTED">Extracted</option>
          <option value="CONFIRMED">Confirmed</option><option value="SUBMITTED">Submitted</option>
          <option value="APPROVED">Approved</option><option value="REJECTED">Rejected</option>
          <option value="EXPORTED">Exported</option>
        </select>
      </label>
      <label><span class="sr-only">Upload date</span><input id="workspace-upload-date" type="date" aria-label="Upload date"></label>
      <label class="workspace-page-size">Rows per page
        <select id="workspace-page-size" aria-label="Rows per page">
          <option value="10" selected>10</option><option value="25">25</option><option value="50">50</option>
        </select>
      </label>
      <button id="clear-workspace-filters" class="button button--secondary" type="button">Clear Filters</button>
    </div>

    <section class="card workspace-table" aria-label="Invoices">
      <div class="workspace-bulk-toolbar">
        <div>
          <strong id="workspace-selection-count">0 invoices selected</strong>
          <p id="workspace-selection-limit" class="hint" role="status" hidden></p>
        </div>
        <button id="workspace-submit-selected" class="button" type="button" disabled>Submit Selected (0)</button>
      </div>
      <div class="table-wrap"><table>
        <thead><tr>
          <th class="select-column"><input id="select-page" type="checkbox" aria-label="Select invoices on this page"></th>
          <th>Upload ID</th><th>File Name</th><th>Vendor</th><th>Uploaded By</th>
          <th>Status</th><th>Reviewed</th><th>Uploaded Date</th><th>Actions</th>
        </tr></thead>
        <tbody id="invoice-rows"><tr><td colspan="9">Loading…</td></tr></tbody>
      </table></div>
      <div class="workspace-pagination">
        <span id="workspace-range" class="hint" aria-live="polite">Loading invoices…</span>
        <div class="pagination-controls">
          <button id="workspace-previous" class="button button--secondary button--small" type="button" aria-label="Previous page">‹</button>
          <span id="workspace-page" aria-live="polite">1 / 1</span>
          <button id="workspace-next" class="button button--secondary button--small" type="button" aria-label="Next page">›</button>
        </div>
      </div>
    </section>
  </section>

  {if $can_upload}
  <dialog id="upload-modal" class="upload-modal" aria-labelledby="upload-modal-title">
    <header class="upload-modal__header">
      <div><h2 id="upload-modal-title">Upload Invoices</h2><p>Upload PDF, PNG, JPEG, Word, or text invoices for processing.</p></div>
      <button id="close-upload-modal" class="icon-button" type="button" aria-label="Close upload modal">×</button>
    </header>
    <form id="upload-form" class="upload-form" novalidate>
      <label id="drop-zone" class="drop-zone">
        <input id="file-input" name="file" type="file" multiple
          accept="application/pdf,image/png,image/jpeg,.docx,application/vnd.openxmlformats-officedocument.wordprocessingml.document,.txt,text/plain" class="sr-only">
        <strong>Drag and drop invoices here</strong>
        <span class="upload-browse">or Browse Files</span>
        <span class="hint">PDF, PNG, JPEG, Word (.docx) or TXT · up to {$max_size_label|escape} each · at most {$batch_max_files|escape} files and {$batch_max_label|escape} total</span>
      </label>
      <section id="selected-files-panel" class="selected-files" hidden>
        <div class="selected-files__heading"><h3>Selected files</h3><span id="selected-files-count" class="hint"></span></div>
        <ul id="selected-files"></ul>
      </section>
      <div id="batch-choice" class="notice batch-choice" hidden>
        <p id="batch-choice-text"></p>
        <div class="form-actions">
          <button id="batch-server" class="button button--small" type="button">Read them on the server</button>
          <button id="batch-browser" class="button button--secondary button--small" type="button">Read them in this browser</button>
          <button id="batch-cancel" class="button button--secondary button--small" type="button">Cancel</button>
        </div>
      </div>
      <div id="upload-progress" class="progress" hidden><div class="progress__bar"></div></div>
      <ol id="steps" class="steps" hidden>
        <li data-step="upload">Upload file</li>
        <li data-step="read">Read text</li>
        <li data-step="extract">Extract values</li>
        <li data-step="server" hidden>Server re-read</li>
      </ol>
      <p id="upload-current-file" class="hint upload-current-file" aria-live="polite"></p>
      <p id="upload-current-reading" class="hint read-info" aria-live="polite"></p>
      <div id="batch" class="batch" hidden>
        <h3 class="batch__title">Upload progress</h3>
        <div class="table-wrap"><table><thead><tr><th>File</th><th>Size</th><th>Progress</th><th></th></tr></thead><tbody id="batch-rows"></tbody></table></div>
      </div>
      {if $user.role === 'admin'}<p class="hint server-status">Server reading: {if $server_read_available}available (unclear bills get a second reading with RapidOCR){else}not set up. Run tools/setup_reader.sh on the server{/if}</p>{/if}
      <div id="ingestion-message" class="notice" role="status" hidden></div>
      <div class="upload-modal__footer">
        <button id="cancel-upload" class="button button--secondary" type="button">Cancel</button>
        <button id="upload-start" class="button" type="button" disabled>Upload Files</button>
      </div>
    </form>
  </dialog>
  {else}
  <p class="hint upload-permission-note">You can view invoices. Uploading and submission require invoices create; editing and confirming require invoices update.</p>
  {/if}

  <section id="invoice-detail-screen" class="invoice-detail-screen" hidden>
    <header class="detail-header">
      <a id="back-to-invoices" class="button button--secondary" href="{$base_path|escape}/ingestion/index.php">← Back to Invoices</a>
      <h1 id="detail-page-title">Invoice details</h1>
      <button id="edit-invoice-detail" class="button" type="button" hidden>Edit details</button>
    </header>
    <div id="detail-message" class="notice" role="status" hidden></div>
    <section id="invoice-only-detail" class="card invoice-only-detail" hidden>
      <div class="page-heading"><h2 id="invoice-only-title"></h2><span id="invoice-only-status" class="status"></span></div>
      <dl id="invoice-only-fields" class="invoice-facts"></dl>
      <h3>Line items</h3>
      <div class="table-wrap"><table><thead><tr><th>#</th><th>Description</th><th>Quantity</th><th>Unit price</th><th>Amount</th><th>GL Account</th><th>Project</th></tr></thead><tbody id="invoice-only-lines"></tbody></table></div>
    </section>
  <section id="result" class="card result" hidden>
    <div class="page-heading"><h2 id="result-title">Result</h2><div class="result-actions"><button id="result-read" class="button button--small" type="button" hidden>Read text now</button><button id="result-server-read" class="button button--secondary button--small" type="button" hidden>Try again on the server</button></div></div>
    <p id="result-parent" class="hint" hidden></p>

    <div id="split-panel" class="split-panel" hidden>
      <h3 id="split-title">Several bills in this PDF</h3>
      <p class="hint">Each bill becomes its own upload to review and confirm. Adjust the pages if needed; pages left out (a cover letter, for example) are not used.</p>
      <div class="table-wrap"><table><thead><tr><th>Bill</th><th>From page</th><th>To page</th><th>Invoice number</th><th>Vendor</th><th>Total</th></tr></thead><tbody id="split-rows"></tbody></table></div>
      <div class="form-actions"><button id="split-button" class="button button--small" type="button">Split into bills</button></div>
    </div>
    <div id="split-done" class="split-panel" hidden>
      <h3>Split into separate bills</h3>
      <ul id="split-bills" class="split-bills"></ul>
    </div>

    <div class="result-grid">
      <div><h3>Extracted values</h3><p id="result-extractor" class="hint"></p><div class="table-wrap"><table><tbody id="result-fields"></tbody></table></div>
        <h3>Line items</h3><div class="table-wrap"><table><thead><tr><th>#</th><th>Description</th><th>Qty</th><th>Unit price</th><th>Amount</th></tr></thead><tbody id="result-lines"></tbody></table></div>
        <h3>Issues</h3><ul id="result-issues" class="issues"></ul></div>
      <div class="doc-pane">
        <p id="result-read-info" class="hint read-info"></p>
        <div class="tabs" role="tablist" aria-label="Document view">
          <button id="tab-original" class="tab" type="button" role="tab" aria-selected="true" aria-controls="panel-original">Original document</button>
          <button id="tab-json" class="tab" type="button" role="tab" aria-selected="false" aria-controls="panel-json">Raw JSON</button>
        </div>
        <div id="panel-original" role="tabpanel" aria-labelledby="tab-original">
          <div class="document-viewer">
            <div id="result-preview" class="preview"></div>
            <div class="preview-toolbar" aria-label="Document preview zoom controls">
              <button id="preview-zoom-out" type="button" aria-label="Zoom out" title="Zoom out">−</button>
              <select id="preview-zoom-level" aria-label="Zoom level">
                <option value="50">50%</option>
                <option value="75">75%</option>
                <option value="100" selected>100%</option>
                <option value="125">125%</option>
                <option value="150">150%</option>
                <option value="175">175%</option>
                <option value="200">200%</option>
              </select>
              <button id="preview-zoom-in" type="button" aria-label="Zoom in" title="Zoom in">+</button>
            </div>
          </div>
          <a id="result-document" class="hint" target="_blank" rel="noopener">Open in new tab</a>
        </div>
        <div id="panel-json" role="tabpanel" aria-labelledby="tab-json" hidden>
          <h4 id="json-browser-title" class="json-title">Browser reading</h4><pre id="result-json-browser" class="raw-text"></pre>
          <h4 id="json-server-title" class="json-title">Server reading</h4><pre id="result-json-server" class="raw-text"></pre>
        </div>
      </div>
    </div>
  </section>

  <section id="review" class="card review" hidden>
    <div class="page-heading"><div><p class="eyebrow">Review &amp; confirm</p><h2 id="review-title">Check the extracted bill</h2></div><span id="review-state" class="status"></span></div>
    <p id="review-intro" class="hint">Compare with the document, correct any value, choose the vendor and a GL account for every line, then confirm. Saving keeps a draft.</p>
    <div id="review-problems" class="notice notice--warning" hidden><strong>Before confirming:</strong><ul></ul></div>
    <form id="review-form" class="review-form" novalidate>
      <div class="form-grid review-grid">
        <label><span class="label-text">Vendor <span class="required">Required</span></span>
          <select name="vendor_id" data-field="vendor_id"><option value="">Choose a vendor…</option></select>
          <span class="hint" id="review-vendor-hint">Intacct: vendor.id</span></label>
        <label><span class="label-text">Location</span><textarea name="location" data-field="location" maxlength="1000" rows="2"></textarea></label>
        <label><span class="label-text">Bill number <span class="required">Required</span></span><input name="invoice_number" data-field="invoice_number" maxlength="100"><span class="hint">Intacct: billNumber</span></label>
        <label><span class="label-text">Bill date <span class="required">Required</span></span><input name="invoice_date" data-field="invoice_date" type="date"><span class="hint">Intacct: createdDate</span></label>
        <label><span class="label-text">Due date <span class="required">Required</span></span><input name="due_date" data-field="due_date" type="date"><span class="hint">Intacct: dueDate</span></label>
        <label><span class="label-text">Transaction Currency <span class="required">Required</span></span><input name="currency" data-field="currency" maxlength="3" list="currency-list" autocomplete="off"><span class="hint">Intacct: currency.txnCurrency</span></label>
        <label><span class="label-text">Subtotal <span class="required">Required</span></span><input name="subtotal" data-field="subtotal" inputmode="decimal"></label>
        <label><span class="label-text">Tax <span class="required">Required</span></span><input name="tax" data-field="tax" inputmode="decimal"></label>
        <label><span class="label-text">Total <span class="required">Required</span></span><input name="total" data-field="total" inputmode="decimal"><span class="hint">Must equal subtotal plus tax</span></label>
      </div>
      <datalist id="currency-list"><option value="INR"><option value="USD"><option value="EUR"><option value="GBP"><option value="AUD"><option value="CAD"><option value="SGD"></datalist>
      <h3>Lines <span class="hint" id="review-line-sum"></span></h3>
      <div class="notice review-currency-conversion" aria-live="polite">
        <label><span class="label-text">Base Currency</span>
          <select name="base_currency" data-field="base_currency">
            <option value="">Choose a base currency…</option>
            <option value="USD">USD</option><option value="EUR">EUR</option><option value="GBP">GBP</option>
            <option value="INR">INR</option><option value="CAD">CAD</option>
          </select>
        </label>
        <p>Conversion direction: <span id="review-conversion-direction">— → —</span></p>
        <p>Exchange rate: <span id="review-exchange-rate">—</span></p>
        <p>Converted total: <span id="review-converted-total">—</span></p>
      </div>
      <div class="table-wrap"><table class="review-lines"><thead><tr><th>#</th><th>Description <span class="hint">lines[].memo</span></th><th>Qty</th><th>Unit price</th><th>Amount <span class="hint">lines[].txnAmount</span></th><th>GL account <span class="hint">lines[].glAccount.id</span></th><th>Project <span class="hint">optional</span></th><th></th></tr></thead><tbody id="review-lines"></tbody></table></div>
      <div class="form-actions review-actions">
        <button id="review-add-line" class="button button--secondary button--small" type="button">Add line</button>
        <span class="spacer"></span>
        <span id="review-saved" class="hint"></span>
        <button id="review-save" class="button button--secondary" type="button">Save draft</button>
        <button id="review-confirm" class="button" type="button">Confirm invoice</button>
        <button id="review-submit" class="button" type="button" hidden>Submit for approval</button>
      </div>
      <p id="review-submit-message" class="notice" role="status" hidden></p>
    </form>
  </section>
  </section>
</section>
{/block}
{block name='scripts'}<script src="{$base_path|escape}/assets/js/ingestion-review.js?v={$asset_version|escape}" defer></script><script src="{$base_path|escape}/assets/js/ingestion.js?v={$asset_version|escape}" defer></script>{/block}
