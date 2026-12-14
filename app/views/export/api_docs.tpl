{extends file='layout.tpl'}
{block name='head'}
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.34.1/swagger-ui.css">
{/block}
{block name='content'}
  <a href="{$base_path|escape}/export/index.php">Finance overview</a>
  <div id="export-swagger" data-spec="{$base_path|escape}/export/index.php/spec/export/openapi.yaml">
    <p role="status">Loading Export API documentation…</p>
  </div>
  <noscript>Enable JavaScript to explore the Export API.</noscript>
{/block}
{block name='scripts'}
  <script defer src="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.34.1/swagger-ui-bundle.js"></script>
  <script defer src="{$base_path|escape}/assets/export/swagger.js"></script>
{/block}
