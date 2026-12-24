{*
Purpose: Provides the Smarty login page for the local learning application.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}
<section class="login-card">
  <p class="eyebrow">Welcome to IntelliFlow Hub</p>
  <h1>Sign in</h1>
  <p>Use your local lab account to continue.</p>
  {if $error}<div class="notice notice--error" role="alert">{$error|escape}</div>{/if}
  <form method="post" class="form-stack">
    <input type="hidden" name="csrf" value="{$csrf|escape}">
    <input type="hidden" name="return_to" value="{$return_to|escape}">
    <label>Username<input name="username" autocomplete="username" required value="{$username|escape}"></label>
    <label>Password<input type="password" name="password" autocomplete="current-password" required></label>
    <button class="button" type="submit">Sign in</button>
  </form>
</section>
{/block}
