{extends file='layout.tpl'}
{block name='head'}
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.34.1/swagger-ui.css">
{/block}
{block name='content'}
  <h1>API documentation</h1>
  <label for="swagger-specification">API specification</label>
  <select id="swagger-specification">
    {foreach $specifications as $id => $spec}
      <option value="{$base_path|escape}/docs/index.php/spec/{$spec.file|escape}" {if $id === $selected}selected{/if}>{$spec.label|escape}</option>
    {/foreach}
  </select>
  <p id="swagger-status" role="status"></p>
  <a id="swagger-source" href="{$base_path|escape}/docs/index.php/spec/{$specifications[$selected].file|escape}">OpenAPI source</a>
  <div id="swagger-ui" data-spec-prefix="{$base_path|escape}/docs/index.php/spec/"></div>
  <noscript>Enable JavaScript to explore the API documentation.</noscript>
{/block}
{block name='scripts'}
  <script defer src="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.34.1/swagger-ui-bundle.js"></script>
  <script defer src="{$base_path|escape}/assets/js/swagger-docs.js"></script>
{/block}
