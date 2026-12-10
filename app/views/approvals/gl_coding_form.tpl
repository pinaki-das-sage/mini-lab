{*
Purpose: GL coding form for the invoice creator, shown on the invoice detail page while the invoice is EXTRACTED or REJECTED.
Variables: $detail (from approvalInvoiceDetail), $gl_accounts (active accounts), $csrf.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
<section class="card editor">
  <h2>GL coding</h2>
  <form method="post" action="{$base_path|escape}/approvals/index.php" class="form-stack">
    <input type="hidden" name="csrf" value="{$csrf|escape}">
    <input type="hidden" name="action" value="save_gl">
    <input type="hidden" name="invoice_id" value="{$detail.invoice.id|escape}">
    <div class="table-wrap"><table>
      <thead><tr><th>Line</th><th>Description</th><th>Amount</th><th>GL account</th></tr></thead>
      <tbody>
      {foreach $detail.lines as $line}
        <tr>
          <td>{$line.line_number|escape}</td>
          <td>{$line.description|escape}</td>
          <td>{$line.amount|escape}</td>
          <td><select name="gl[{$line.item_id|escape}]" aria-label="GL account for line {$line.line_number|escape}">
            <option value="">Not coded</option>
            {if $line.gl_active === false}<option value="{$line.gl_account_id|escape}" selected>{$line.gl_account_number|escape} {$line.gl_account_name|escape} (inactive)</option>{/if}
            {foreach $gl_accounts as $account}<option value="{$account.id|escape}"{if $line.gl_account_id === $account.id} selected{/if}>{$account.number|escape} {$account.name|escape}</option>{/foreach}
          </select></td>
        </tr>
      {/foreach}
      </tbody>
    </table></div>
    <div class="form-actions"><button class="button" type="submit">Save GL coding</button></div>
  </form>
</section>
