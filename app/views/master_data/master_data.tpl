{*
Purpose: Provides vendor and GL-account master-data management.
*}
{extends file='layout.tpl'}
{block name='content'}
<section id="master-data-app" data-api="{$base_path|escape}/api/index.php" data-csrf="{$csrf|escape}"
  data-vendors-create="{if $permissions.vendors.create}true{else}false{/if}" data-vendors-update="{if $permissions.vendors.update}true{else}false{/if}" data-vendors-delete="{if $permissions.vendors.delete}true{else}false{/if}"
  data-gl-create="{if $permissions.gl_accounts.create}true{else}false{/if}" data-gl-update="{if $permissions.gl_accounts.update}true{else}false{/if}" data-gl-delete="{if $permissions.gl_accounts.delete}true{else}false{/if}">
  <div class="page-heading master-data-heading"><div><p class="eyebrow">Team 1</p><h1>Master Data</h1><p>Manage vendor and GL-account master data used throughout IntelliFlow Hub.</p></div></div>
  <div id="master-data-message" class="notice" role="status" hidden></div>
  <div class="master-tabs" role="tablist" aria-label="Master data types">
    <button id="vendors-tab" class="master-tab is-selected" type="button" role="tab" aria-selected="true" aria-controls="vendors-panel">Vendors</button>
    <button id="gl-tab" class="master-tab" type="button" role="tab" aria-selected="false" aria-controls="gl-panel" tabindex="-1">GL Accounts</button>
  </div>

  <section id="vendors-panel" class="master-panel" role="tabpanel" aria-labelledby="vendors-tab">
  {if !$permissions.vendors.read}<div class="card"><h2>Vendors</h2><p>You do not have permission to view vendors.</p>{if $permissions.vendors.create}<button id="vendor-create" class="button" type="button">Create Vendor</button>{/if}</div>
  {else}
    <div class="master-toolbar card">
      <form id="vendor-filters" class="filter-form">
        <div class="filter-group filter-group--search"><label for="vendor-search">Search vendors</label><input id="vendor-search" type="search" maxlength="100" placeholder="Vendor code or name"></div>
        <div class="filter-group"><label for="vendor-status">Status</label><select id="vendor-status"><option value="">All statuses</option><option value="ACTIVE">Active</option><option value="INACTIVE">Inactive</option><option value="ON_HOLD">On hold</option></select></div>
        <button class="button button--secondary" type="submit">Search</button><button id="vendor-clear" class="button button--secondary" type="button" hidden>Clear filters</button>
        <button id="vendor-refresh" class="button button--secondary" type="button">Refresh</button>
        {if $permissions.vendors.create}<button id="vendor-create" class="button" type="button">Create Vendor</button>{/if}
      </form>
    </div>
    <p id="vendor-error" class="notice notice--error" role="alert" hidden></p>
    <div class="card table-wrap master-table-wrap"><table class="vendor-table"><thead><tr><th>Vendor Code</th><th>Vendor Name</th><th>Email</th><th>Phone</th><th>Payment Terms</th><th>Currency</th><th>Status</th><th>Actions</th></tr></thead><tbody id="vendor-rows"><tr><td colspan="8">Loading vendors...</td></tr></tbody></table></div>
    <nav id="vendor-pagination" class="master-pagination" aria-label="Vendor pages" hidden>
      <span class="pagination-summary" aria-live="polite"></span><div class="pagination-buttons"></div>
    </nav>
  {/if}
  {if $permissions.vendors.create || ($permissions.vendors.read && $permissions.vendors.update)}
    <dialog id="vendor-editor" class="editor-dialog" aria-labelledby="vendor-editor-title">
      <div class="dialog-heading"><h2 id="vendor-editor-title">Create Vendor</h2><button id="vendor-close" class="button button--secondary" type="button" aria-label="Close vendor form">&times;</button></div>
      <form id="vendor-form" class="form-stack" novalidate>
        <div class="form-grid">
          <div class="field-group"><label for="vendor-code">Vendor Code <span aria-hidden="true">*</span></label><input id="vendor-code" name="vendor_code" maxlength="30" required></div>
          <div class="field-group"><label for="vendor-name">Vendor Name <span aria-hidden="true">*</span></label><input id="vendor-name" name="vendor_name" maxlength="200" required></div>
          <div class="field-group"><label for="vendor-legal">Legal Name</label><input id="vendor-legal" name="legal_name" maxlength="200"></div>
          <div class="field-group"><label for="vendor-email">Email</label><input id="vendor-email" name="email_address" type="email" maxlength="254"></div>
          <div class="field-group"><label for="vendor-phone">Phone</label><input id="vendor-phone" name="phone_number" maxlength="50"></div>
          <div class="field-group"><label for="vendor-terms">Payment Terms</label><select id="vendor-terms" name="payment_term_code"><option>DUE_ON_RECEIPT</option><option>NET15</option><option selected>NET30</option><option>NET45</option><option>NET60</option></select></div>
          <div class="field-group"><label for="vendor-currency">Currency Code</label><input id="vendor-currency" name="currency_code" minlength="3" maxlength="3" value="USD" required></div>
          <div class="field-group"><label for="vendor-status-form">Status</label><select id="vendor-status-form" name="status"><option>ACTIVE</option><option>INACTIVE</option><option>ON_HOLD</option></select></div>
          <div class="field-group"><label id="vendor-tax-label" for="vendor-tax">Tax ID</label><input id="vendor-tax" name="tax_id" maxlength="50" autocomplete="off"><span id="vendor-tax-hint" class="hint">Tax IDs are not displayed after saving.</span></div>
        </div>
        <p id="vendor-form-error" class="notice notice--error" role="alert" hidden></p>
        <div class="form-actions"><button class="button" type="submit">Save Vendor</button><button id="vendor-cancel" class="button button--secondary" type="button">Cancel</button></div>
      </form>
    </dialog>
  {/if}
  </section>

  <section id="gl-panel" class="master-panel" role="tabpanel" aria-labelledby="gl-tab" hidden>
  {if !$permissions.gl_accounts.read}<div class="card"><h2>GL Accounts</h2><p>You do not have permission to view GL accounts.</p>{if $permissions.gl_accounts.create}<button id="gl-create" class="button" type="button">Create GL Account</button>{/if}</div>
  {else}
    <div class="master-toolbar card"><form id="gl-filters" class="filter-form">
      <div class="filter-group filter-group--search"><label for="gl-search">Search GL accounts</label><input id="gl-search" type="search" maxlength="100" placeholder="Account number or name"></div>
      <div class="filter-group"><label for="gl-active">Active status</label><select id="gl-active"><option value="">All statuses</option><option value="Y">Active</option><option value="N">Inactive</option></select></div>
      <button class="button button--secondary" type="submit">Search</button><button id="gl-clear" class="button button--secondary" type="button" hidden>Clear filters</button>
      <button id="gl-refresh" class="button button--secondary" type="button">Refresh</button>
      {if $permissions.gl_accounts.create}<button id="gl-create" class="button" type="button">Create GL Account</button>{/if}
    </form></div>
    <p id="gl-error" class="notice notice--error" role="alert" hidden></p>
    <div class="card table-wrap master-table-wrap"><table><thead><tr><th>Account Number</th><th>Account Name</th><th>Account Type</th><th>Active Status</th><th>Actions</th></tr></thead><tbody id="gl-rows"><tr><td colspan="5">Loading GL accounts...</td></tr></tbody></table></div>
    <nav id="gl-pagination" class="master-pagination" aria-label="GL account pages" hidden>
      <span class="pagination-summary" aria-live="polite"></span><div class="pagination-buttons"></div>
    </nav>
  {/if}
  {if $permissions.gl_accounts.create || ($permissions.gl_accounts.read && $permissions.gl_accounts.update)}
    <dialog id="gl-editor" class="editor-dialog" aria-labelledby="gl-editor-title"><div class="dialog-heading"><h2 id="gl-editor-title">Create GL Account</h2><button id="gl-close" class="button button--secondary" type="button" aria-label="Close GL account form">&times;</button></div><form id="gl-form" class="form-stack" novalidate>
      <div class="form-grid">
        <div class="field-group"><label for="gl-number">Account Number <span aria-hidden="true">*</span></label><input id="gl-number" name="account_number" maxlength="30" required></div>
        <div class="field-group"><label for="gl-name">Account Name <span aria-hidden="true">*</span></label><input id="gl-name" name="account_name" maxlength="200" required></div>
        <div class="field-group"><label for="gl-type">Account Type <span aria-hidden="true">*</span></label><select id="gl-type" name="account_type" required><option>ASSET</option><option>LIABILITY</option><option>EQUITY</option><option>REVENUE</option><option>EXPENSE</option></select></div>
        <div class="field-group"><label for="gl-is-active">Active Status</label><select id="gl-is-active" name="is_active"><option value="Y">Active</option><option value="N">Inactive</option></select></div>
      </div>
      <p id="gl-form-error" class="notice notice--error" role="alert" hidden></p>
      <div class="form-actions"><button class="button" type="submit">Save GL Account</button><button id="gl-cancel" class="button button--secondary" type="button">Cancel</button></div>
    </form></dialog>
  {/if}
  </section>
  <dialog id="record-dialog" class="record-dialog" aria-labelledby="record-dialog-title"><div class="dialog-heading"><h2 id="record-dialog-title">Record details</h2><button id="record-dialog-close" class="button button--secondary" type="button">Close</button></div><dl id="record-details" class="details-list"></dl></dialog>
</section>
{/block}
{block name='scripts'}<script src="{$base_path|escape}/assets/master_data/master_data.js" defer></script>{/block}
