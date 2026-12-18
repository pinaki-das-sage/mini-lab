{*
Purpose: Provides vendor and GL-account master-data management.
*}
{extends file='layout.tpl'}
{block name='content'}
<section id="master-data-app" data-api="{$base_path|escape}/api/index.php" data-csrf="{$csrf|escape}" data-can-sync="{if $permissions.vendors.read && $permissions.vendors.create}true{else}false{/if}">
  <div class="page-heading master-data-heading">
    <div><p class="eyebrow">Team 1</p><h1>Master Data</h1><p>Manage vendor and GL-account master data used throughout IntelliFlow Hub.</p></div>
  </div>
  <div id="master-data-message" class="notice" role="status" hidden></div>
  <div class="master-tabs" role="tablist" aria-label="Master data types">
    {if $show_vendor_tab}<button id="vendors-tab" class="master-tab is-selected" type="button" role="tab" aria-selected="true" aria-controls="vendors-panel">Vendors</button>{/if}
    {if $permissions.gl_accounts.read}<button id="gl-tab" class="master-tab{if !$show_vendor_tab} is-selected{/if}" type="button" role="tab" aria-selected="{if $show_vendor_tab}false{else}true{/if}" aria-controls="gl-panel"{if $show_vendor_tab} tabindex="-1"{/if}>GL Accounts</button>{/if}
  </div>

  {if $show_vendor_tab}
  <section id="vendors-panel" class="master-panel" role="tabpanel" aria-labelledby="vendors-tab">
  {if !$permissions.vendors.read}<div class="card"><h2>Vendors</h2><p>You do not have permission to view vendors.</p>{if $permissions.vendors.create}<button id="vendor-create" class="button" type="button">Create Vendor</button>{/if}</div>
  {else}
    <div class="master-toolbar card">
      <form id="vendor-filters" class="filter-form">
        <div class="master-filter-fields">
          <div class="filter-group"><label for="vendor-search">Search vendors</label><input id="vendor-search" data-filter="search" type="search" maxlength="100" placeholder="Vendor ID or name"></div>
          <div class="filter-group"><label for="vendor-filter-id">Vendor ID</label><input id="vendor-filter-id" data-filter="code" type="search"></div>
          <div class="filter-group"><label for="vendor-filter-name">Vendor name</label><input id="vendor-filter-name" data-filter="name" type="search"></div>
          <div class="filter-group"><label for="vendor-filter-email">Email</label><input id="vendor-filter-email" data-filter="email_address" type="search"></div>
          <div class="filter-group"><label for="vendor-filter-terms">Payment terms</label><select id="vendor-filter-terms" data-filter="payment_term_code"><option value="">All</option></select></div>
          <div class="filter-group"><label for="vendor-filter-currency">Currency</label><select id="vendor-filter-currency" data-filter="currency_code"><option value="">All</option></select></div>
          <div class="filter-group"><label for="vendor-status">Status</label><select id="vendor-status" data-filter="status"><option value="">All</option></select></div>
          <div class="filter-group"><label for="vendor-filter-source">Source</label><select id="vendor-filter-source" data-filter="source"><option value="">All</option></select></div>
          <div class="filter-group"><label for="vendor-filter-sync">Synchronization status</label><select id="vendor-filter-sync" data-filter="sync"><option value="">All</option></select></div>
        </div>
        <div class="master-filter-actions">
          <button class="button button--secondary" type="submit">Apply Filters</button>
          <button id="vendor-clear" class="button button--secondary" type="button">Clear Filters</button>
          <div class="filter-group"><label for="vendor-group">Group By</label><select id="vendor-group">
            <option value="">None</option><option value="source">Source</option><option value="status">Status</option><option value="currency_code">Currency</option><option value="payment_term_code">Payment terms</option><option value="sync">Synchronization status</option>
          </select></div>
          <button id="vendor-refresh" class="button button--secondary master-refresh" type="button">Refresh</button>
          {if $permissions.vendors.create}<button id="vendor-create" class="button" type="button">Create Vendor</button>{/if}
        </div>
      </form>
    </div>
    <p id="vendor-error" class="notice notice--error" role="alert" hidden></p>
    <p id="vendor-warning" class="notice master-data-warning" role="status" hidden></p>
    <div class="card table-wrap master-table-wrap"><table id="vendor-table" class="vendor-table"><thead><tr>
      <th scope="col" aria-sort="ascending"><button class="master-sort" type="button" data-sort="code">Vendor ID <span aria-hidden="true">↑</span></button></th>
      <th scope="col"><button class="master-sort" type="button" data-sort="name">Vendor Name <span aria-hidden="true">↕</span></button></th>
      <th scope="col"><button class="master-sort" type="button" data-sort="email_address">Email <span aria-hidden="true">↕</span></button></th>
      <th scope="col">Phone</th>
      <th scope="col"><button class="master-sort" type="button" data-sort="payment_term_code">Payment Terms <span aria-hidden="true">↕</span></button></th>
      <th scope="col"><button class="master-sort" type="button" data-sort="currency_code">Currency <span aria-hidden="true">↕</span></button></th>
      <th scope="col"><button class="master-sort" type="button" data-sort="status">Status <span aria-hidden="true">↕</span></button></th>
      <th scope="col"><button class="master-sort" type="button" data-sort="source">Source <span aria-hidden="true">↕</span></button></th>
      <th scope="col">Comments</th><th scope="col">Actions</th>
    </tr></thead><tbody id="vendor-rows"><tr><td colspan="10">Loading vendors...</td></tr></tbody></table></div>
    <nav id="vendor-pagination" class="master-pagination" aria-label="Vendor pages" hidden>
      <span class="pagination-summary" aria-live="polite"></span><div class="pagination-buttons"></div>
    </nav>
  {/if}
  {if $permissions.vendors.create}
    <dialog id="vendor-editor" class="editor-dialog" aria-labelledby="vendor-editor-title">
      <div class="dialog-heading"><h2 id="vendor-editor-title">Create Vendor</h2><button id="vendor-close" class="button button--secondary" type="button" aria-label="Close vendor form">&times;</button></div>
      <form id="vendor-form" class="form-stack" novalidate>
        <div class="form-grid">
          <div class="field-group"><label for="vendor-code">Vendor Code <span aria-hidden="true">*</span></label><input id="vendor-code" name="vendor_code" maxlength="30" required></div>
          <div class="field-group"><label for="vendor-name">Vendor Name <span aria-hidden="true">*</span></label><input id="vendor-name" name="vendor_name" maxlength="200" required></div>
          <div class="field-group"><label for="vendor-legal">Legal Name</label><input id="vendor-legal" name="legal_name" maxlength="200"></div>
          <div class="field-group"><label for="vendor-email">Email</label><input id="vendor-email" name="email_address" type="email" maxlength="254"></div>
          <div class="field-group"><label for="vendor-phone">Phone</label><input id="vendor-phone" name="phone_number" maxlength="50"></div>
          <div class="field-group">
            <label for="vendor-terms">Payment Terms <span aria-hidden="true">*</span></label>
            <select id="vendor-terms" name="payment_term_code" required>
              <option value="10TH2">10TH2</option>
              <option value="N15">N15</option>
              <option value="N30">N30</option>
              <option value="Net 60">Net 60</option>
              <option value="Net 75">Net 75</option>
              <option value="NET15">NET15</option>
              <option value="Net30">Net30</option>
              <option value="Net90">Net90</option>
              <option value="New15">New15</option>
              <option value="NONE">NONE</option>
            </select>
          </div>
          <div class="field-group"><label for="vendor-currency">Currency Code</label><input id="vendor-currency" name="currency_code" minlength="3" maxlength="3" value="USD" required></div>
          <div class="field-group"><label for="vendor-status-form">Status</label><select id="vendor-status-form" name="status"><option value="ACTIVE">Active</option><option value="ACTIVE_NON_POSTING">Active Non Posting</option><option value="INACTIVE">Inactive</option></select></div>
        </div>
        <p id="vendor-form-error" class="notice notice--error" role="alert" hidden></p>
        <div class="form-actions"><button class="button" type="submit">Save Vendor</button><button id="vendor-cancel" class="button button--secondary" type="button">Cancel</button></div>
      </form>
    </dialog>
  {/if}
  </section>
  {/if}

  {if $permissions.gl_accounts.read}
  <section id="gl-panel" class="master-panel" role="tabpanel" aria-labelledby="gl-tab"{if $show_vendor_tab} hidden{/if}>
    <div class="master-toolbar card"><form id="gl-filters" class="filter-form">
      <div class="master-filter-fields">
        <div class="filter-group"><label for="gl-search">Search GL accounts</label><input id="gl-search" data-filter="search" type="search" maxlength="100" placeholder="Account ID or name"></div>
        <div class="filter-group"><label for="gl-filter-id">Account ID</label><input id="gl-filter-id" data-filter="number" type="search"></div>
        <div class="filter-group"><label for="gl-filter-name">Account name</label><input id="gl-filter-name" data-filter="name" type="search"></div>
        <div class="filter-group"><label for="gl-status">Status</label><select id="gl-status" data-filter="status"><option value="">All</option></select></div>
        <div class="filter-group"><label for="gl-account-type">Account Type</label><select id="gl-account-type" data-filter="accountType" data-filter-options="static"><option value="">All</option><option value="balanceSheet">Balance Sheet</option><option value="incomeStatement">Income Statement</option></select></div>
        <div class="filter-group"><label for="gl-normal-balance">Normal Balance</label><select id="gl-normal-balance" data-filter="normalBalance" data-filter-options="static"><option value="">All</option><option value="debit">Debit</option><option value="credit">Credit</option></select></div>
        <div class="filter-group"><label for="gl-closing-type">Closing Type</label><select id="gl-closing-type" data-filter="closingType" data-filter-options="static"><option value="">All</option><option value="non-closing account">Non-Closing Account</option><option value="closing account">Closing Account</option></select></div>
      </div>
      <div class="master-filter-actions">
        <button class="button button--secondary" type="submit">Apply Filters</button>
        <button id="gl-clear" class="button button--secondary" type="button">Clear Filters</button>
        <div class="filter-group"><label for="gl-group">Group By</label><select id="gl-group"><option value="">None</option><option value="status">Status</option></select></div>
        <button id="gl-refresh" class="button button--secondary master-refresh" type="button">Refresh</button>
      </div>
    </form></div>
    <p id="gl-error" class="notice notice--error" role="alert" hidden></p>
    <div class="card table-wrap master-table-wrap"><table id="gl-table" class="gl-table"><thead><tr>
      <th scope="col" aria-sort="ascending"><button class="master-sort" type="button" data-sort="number">Account Number <span aria-hidden="true">↑</span></button></th>
      <th scope="col"><button class="master-sort" type="button" data-sort="name">Account Name <span aria-hidden="true">↕</span></button></th>
      <th scope="col"><button class="master-sort" type="button" data-sort="accountType">Account Type <span aria-hidden="true">↕</span></button></th>
      <th scope="col"><button class="master-sort" type="button" data-sort="normalBalance">Normal Balance <span aria-hidden="true">↕</span></button></th>
      <th scope="col"><button class="master-sort" type="button" data-sort="closingType">Closing Type <span aria-hidden="true">↕</span></button></th>
      <th scope="col"><button class="master-sort" type="button" data-sort="status">Status <span aria-hidden="true">↕</span></button></th>
      <th scope="col">Actions</th>
    </tr></thead><tbody id="gl-rows"><tr><td colspan="7">Loading GL accounts...</td></tr></tbody></table></div>
    <nav id="gl-pagination" class="master-pagination" aria-label="GL account pages" hidden>
      <span class="pagination-summary" aria-live="polite"></span><div class="pagination-buttons"></div>
    </nav>
  </section>
  {/if}
  <dialog id="record-dialog" class="record-dialog" aria-labelledby="record-dialog-title">
    <div class="dialog-heading"><h2 id="record-dialog-title">Record details</h2><button id="record-dialog-close" class="button button--secondary" type="button">Close</button></div>
    <dl id="record-details" class="details-list"></dl>
    <div class="form-actions" hidden><a id="record-additional" class="button button--secondary" data-page="{$base_path|escape}/master_data/index.php" hidden>View Additional Details</a></div>
  </dialog>
</section>
{/block}
{block name='scripts'}<script src="{$base_path|escape}/assets/master_data/master_data.js?v=13" defer></script>{/block}
