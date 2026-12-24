{*
Purpose: Defines the reusable Smarty page layout and navigation.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$title|escape} | IntelliFlow Hub</title>
  <link rel="stylesheet" href="{$base_path|escape}/assets/css/app.css">
  {block name="head"}{/block}
</head>
<body>
<header class="site-header">
  <div class="site-header__inner">
    <a class="brand" href="{$base_path|escape}/index.php">IntelliFlow Hub</a>
    {if !empty($user)}
    <nav aria-label="Primary navigation">
      <a href="{$base_path|escape}/index.php">Home</a>
      {if $can_access_master_data}<a href="{$base_path|escape}/master_data/index.php">Master Data</a>{/if}
      <a href="{$base_path|escape}/ingestion/index.php">Ingestion</a>
      <a href="{$base_path|escape}/approvals/index.php">Approvals</a>
      <a href="{$base_path|escape}/dashboard/index.php" data-dashboard-link {if isset($export_page) && $export_page === 'dashboard'}aria-current="page"{/if}>Dashboard</a>
      <a href="{$base_path|escape}/export/index.php" data-export-link {if isset($export_page) && $export_page === 'export'}aria-current="page"{/if}>Export</a>
      {if $user.role === 'admin'}<a href="{$base_path|escape}/users/index.php">Users</a>{/if}
    </nav>
    <div class="user-menu"><span>{$user.display_name|escape}</span>
      <form action="{$base_path|escape}/logout/index.php" method="post"><input type="hidden" name="csrf" value="{$csrf|escape}"><button class="link-button" type="submit">Sign out</button></form>
    </div>
    {/if}
  </div>
</header>
<main class="page-shell">{block name="content"}{/block}</main>
<footer class="site-footer">IntelliFlow Hub &middot; Graduate onboarding mini-project &middot; Local development only</footer>
{block name="scripts"}{/block}
</body>
</html>
