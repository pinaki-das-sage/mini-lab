<nav class="ap-view-tabs" aria-label="Finance views">
  <a href="{$base_path|escape}/export/index.php" {if $export_page === 'dashboard'}aria-current="page"{/if}>Dashboard</a>
  <a href="{$base_path|escape}/export/index.php?view=export" {if $export_page === 'export'}aria-current="page"{/if}>Export</a>
</nav>
