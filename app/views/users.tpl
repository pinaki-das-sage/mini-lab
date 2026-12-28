{*
Purpose: Provides the administrator user list and per-object permission editor.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}
<section id="user-app" data-api="{$base_path|escape}/api/index.php" data-csrf="{$csrf|escape}">
  <div class="page-heading"><div><p class="eyebrow">Administration</p><h1>Users</h1><p>Create accounts and manage access to registered objects.</p></div><button id="new-user" class="button" type="button">New user</button></div>
  <div id="user-message" class="notice" role="status" hidden></div>
  <div class="card table-wrap"><table><thead><tr><th>Username</th><th>Name</th><th>Role</th><th>Status</th><th>Actions</th></tr></thead><tbody id="user-rows"><tr><td colspan="5">Loading users…</td></tr></tbody></table></div>
  <section id="user-editor" class="card editor" hidden>
    <h2 id="editor-title">New user</h2>
    <form id="user-form" class="form-stack">
      <input type="hidden" name="id">
      <div class="form-grid"><label>Username<input name="username" required maxlength="100" autocomplete="off"></label>
      <label>Display name<input name="display_name" required maxlength="200"></label>
      <label>Password <span class="hint">Leave blank to keep the current password when editing.</span><input name="password" type="password" maxlength="72" autocomplete="new-password"></label>
      <label>Role<select name="role"><option value="non-admin">Non-admin</option><option value="admin">Admin</option></select></label></div>
      <label class="check-label"><input name="active" type="checkbox" checked> Active</label>
      <div id="permission-editor"><h3>Object permissions</h3><p>Permissions are granted to non-admin users. Admins have every other object automatically and can approve at either level. Approval levels must be given explicitly to non-admin users. User management is admin-only.</p>
      <div class="form-actions" id="preset-buttons"><span class="hint">Presets:</span><button type="button" class="button button--small button--secondary" data-preset="normal">Normal user</button><button type="button" class="button button--small button--secondary" data-preset="approver1">Approver 1</button><button type="button" class="button button--small button--secondary" data-preset="approver2">Approver 2</button></div>
      <div class="table-wrap"><table><thead><tr><th>Object</th>{foreach $actions as $action}<th>{$action|capitalize|escape}</th>{/foreach}</tr></thead>
      <tbody>{foreach $objects as $key => $label}<tr{if isset($approval_objects[$key])} data-admin-grantable{/if}><th scope="row">{$label|escape}</th>{foreach $actions as $action}<td>{if !isset($approval_objects[$key]) || $action === $approval_action}<label class="permission-check"><input type="checkbox" data-object="{$key|escape}" data-action="{$action|escape}"{if empty($object_actions[$key][$action])} disabled{/if}><span class="sr-only">{$action|escape} {$label|escape}</span></label>{/if}</td>{/foreach}</tr>{/foreach}</tbody></table></div></div>
      <div class="form-actions"><button class="button" type="submit">Save user</button><button id="cancel-user" class="button button--secondary" type="button">Cancel</button></div>
    </form>
  </section>
</section>
{/block}
{block name='scripts'}<script src="{$base_path|escape}/assets/js/users.js?v=2" defer></script>{/block}
