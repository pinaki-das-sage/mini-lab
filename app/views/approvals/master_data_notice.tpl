{*
Purpose: Red notice shown when vendor and GL account status could not be read from Sage Intacct. Variable: $master_data_error.
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{if !empty($master_data_error)}
<div class="notice notice--error" role="alert">{$master_data_error|escape}</div>
{/if}
