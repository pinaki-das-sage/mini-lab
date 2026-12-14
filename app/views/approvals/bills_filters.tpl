{*
Purpose: Search, status and page-size controls shared by the Bill approvals lists; submitted as a GET form.
Variables: $filters (view, q, status), $status_options, $page_sizes, $pager.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
<form method="get" action="{$base_path|escape}/approvals/index.php" class="form-grid bill-filters">
  <input type="hidden" name="view" value="{$filters.view|escape}">
  <label>Search<input type="search" name="q" value="{$filters.q|escape}" maxlength="100" placeholder="{$search_hint|default:'Invoice or vendor'|escape}" autocomplete="off"></label>
  <label>Status
    <select name="status" data-autosubmit>
      <option value="">All statuses</option>
      {foreach $status_options as $value => $label}<option value="{$value|escape}"{if $filters.status === $value} selected{/if}>{$label|escape}</option>{/foreach}
    </select>
  </label>
  <label>Bills per page
    <select name="per_page" data-autosubmit>
      {foreach $page_sizes as $size}<option value="{$size|escape}"{if $pager.per_page === $size} selected{/if}>{$size|escape}</option>{/foreach}
    </select>
  </label>
  <div class="form-actions bill-filters__apply"><button class="button" type="submit">Apply</button></div>
</form>
