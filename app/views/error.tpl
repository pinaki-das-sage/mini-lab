{*
Purpose: Displays a shared application error page.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}<div class="notice notice--error" role="alert">{$message|escape}</div>{/block}
