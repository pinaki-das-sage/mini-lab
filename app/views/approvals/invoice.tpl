{*
Purpose: Approval invoice page: styled invoice detail, readable by every employee with invoices read, and the approver's decision form at the bottom.
@author    Pinaki Das <pinaki.das@sage.com>
@copyright 2026 Sage Intacct Corporation, All Rights Reserved
*}
{extends file='layout.tpl'}
{block name='content'}
{literal}
<style>
.rv { --rv-ink:#16203a; --rv-muted:#667085; --rv-line:#e4e7ee; --rv-soft:#f6f8fc; --rv-accent:#2f4bb8; --rv-ok:#117a4a; --rv-ok-bg:#e3f5ec; --rv-warn:#9a5b00; --rv-warn-bg:#fff1d6; --rv-bad:#b42318; --rv-bad-bg:#fde8e6; --rv-info-bg:#e6ecfb; color:var(--rv-ink); }
.rv *, .rv *::before, .rv *::after { box-sizing:border-box; }
.rv-back { display:inline-block; margin:0 0 14px; color:var(--rv-accent); text-decoration:none; font-weight:600; }
.rv-back:hover { text-decoration:underline; }
.rv-head { display:flex; flex-wrap:wrap; gap:16px; justify-content:space-between; align-items:flex-start; background:#fff; border:1px solid var(--rv-line); border-radius:14px; padding:22px 26px; margin-bottom:16px; }
.rv-head h1 { margin:0 0 6px; font-size:1.7rem; }
.rv-sub { margin:0; color:var(--rv-muted); }
.rv-total { text-align:right; }
.rv-total small { display:block; color:var(--rv-muted); font-size:.8rem; text-transform:uppercase; letter-spacing:.06em; }
.rv-total strong { font-size:2rem; line-height:1.2; }
.rv-total span { color:var(--rv-muted); font-weight:600; margin-left:4px; }
.rv-badge { display:inline-block; padding:3px 11px; border-radius:999px; font-size:.82rem; font-weight:700; background:var(--rv-info-bg); color:var(--rv-accent); vertical-align:middle; }
.rv-badge--approved { background:var(--rv-ok-bg); color:var(--rv-ok); }
.rv-badge--partially-approved { background:var(--rv-warn-bg); color:var(--rv-warn); }
.rv-badge--rejected { background:var(--rv-bad-bg); color:var(--rv-bad); }
.rv-steps { list-style:none; display:flex; flex-wrap:wrap; gap:10px; margin:14px 0 0; padding:0; }
.rv-steps li { display:flex; align-items:center; gap:8px; padding:6px 14px; border-radius:999px; background:var(--rv-soft); color:var(--rv-muted); font-size:.9rem; font-weight:600; }
.rv-steps li::before { content:"\25CB"; }
.rv-steps li.is-done { background:var(--rv-ok-bg); color:var(--rv-ok); }
.rv-steps li.is-done::before { content:"\2713"; }
.rv-steps li.is-current { background:var(--rv-info-bg); color:var(--rv-accent); }
.rv-steps li.is-current::before { content:"\25CF"; }
.rv-notice { background:var(--rv-warn-bg); color:var(--rv-warn); border-radius:10px; padding:10px 14px; margin-bottom:16px; font-weight:600; }
.rv-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(270px, 1fr)); gap:16px; margin-bottom:16px; }
.rv-card { background:#fff; border:1px solid var(--rv-line); border-radius:14px; padding:18px 22px; }
.rv-card > h2, .rv-card > h3 { margin:0 0 12px; font-size:.82rem; text-transform:uppercase; letter-spacing:.07em; color:var(--rv-muted); }
.rv-fields { margin:0; }
.rv-fields > div { display:flex; justify-content:space-between; gap:16px; padding:9px 0; border-top:1px solid var(--rv-line); }
.rv-fields > div:first-child { border-top:0; padding-top:0; }
.rv-fields dt { margin:0; color:var(--rv-muted); }
.rv-fields dd { margin:0; font-weight:600; text-align:right; overflow-wrap:anywhere; }
.rv-fields dd.is-empty { color:#98a2b3; font-weight:400; }
.rv-fields .rv-strong dt, .rv-fields .rv-strong dd { color:var(--rv-ink); font-weight:700; }
.rv-table-wrap { overflow-x:auto; }
.rv-table { width:100%; border-collapse:collapse; }
.rv-table th { text-align:left; font-size:.78rem; text-transform:uppercase; letter-spacing:.05em; color:var(--rv-muted); padding:8px 10px; border-bottom:2px solid var(--rv-line); }
.rv-table td { padding:11px 10px; border-bottom:1px solid var(--rv-line); vertical-align:top; }
.rv-table .num { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
.rv-table tfoot td { font-weight:700; border-bottom:0; }
.rv-gl { display:inline-block; padding:2px 10px; border-radius:8px; font-size:.85rem; font-weight:600; background:var(--rv-ok-bg); color:var(--rv-ok); }
.rv-gl--warn { background:var(--rv-warn-bg); color:var(--rv-warn); }
.rv-gl--bad { background:var(--rv-bad-bg); color:var(--rv-bad); }
.rv details { border:1px solid var(--rv-line); border-radius:10px; margin-top:10px; }
.rv summary { cursor:pointer; padding:10px 14px; font-weight:600; }
.rv details .rv-table-wrap { padding:0 10px 10px; }
.rv-decision { border:2px solid var(--rv-accent); }
.rv-decision-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(280px, 1fr)); gap:16px; }
.rv-panel { border-radius:12px; padding:16px 18px; }
.rv-panel h4 { margin:0 0 6px; font-size:1.05rem; }
.rv-panel p { margin:0 0 12px; color:var(--rv-muted); font-size:.92rem; }
.rv-panel--approve { background:var(--rv-ok-bg); }
.rv-panel--reject { background:var(--rv-bad-bg); }
.rv-panel textarea { width:100%; min-height:84px; padding:9px 11px; border:1px solid #c9ced8; border-radius:8px; font:inherit; resize:vertical; background:#fff; }
.rv-panel label { display:block; font-weight:600; margin-bottom:6px; }
.rv-btn { display:inline-block; border:0; border-radius:9px; padding:10px 22px; font:inherit; font-weight:700; color:#fff; cursor:pointer; margin-top:10px; }
.rv-btn--approve { background:var(--rv-ok); margin-top:0; }
.rv-btn--reject { background:var(--rv-bad); }
.rv-btn:hover { filter:brightness(1.08); }
.rv-decision-actions { display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-top:12px; }
.rv-decision-actions .rv-btn { margin-top:0; width:100%; }
.rv-btn--outline { background:#fff; color:var(--rv-ink, #1f2937); border:1px solid #c9ced8; }
.rv-decision-hint { margin:8px 0 0; color:var(--rv-muted); font-size:.85rem; }
.rv-decision label { display:block; font-weight:600; margin-top:12px; }
.rv-decision textarea { width:100%; min-height:84px; padding:9px 11px; border:1px solid #c9ced8; border-radius:8px; font:inherit; resize:vertical; background:#fff; }
@media (max-width:640px) { .rv-total { text-align:left; } .rv-head { padding:18px; } }
</style>
{/literal}
<div class="rv">
{if !empty($decide_level)}
<a class="rv-back" href="{$base_path|escape}/approvals/index.php?view=level{$decide_level|escape}">&larr; Level {$decide_level|escape} approvals</a>
{elseif $user.role != 'admin' && !empty($approval_levels)}
<a class="rv-back" href="{$base_path|escape}/approvals/index.php?view=level{$approval_levels[0]|escape}">&larr; Awaiting level {$approval_levels[0]|escape}</a>
{else}
<a class="rv-back" href="{$base_path|escape}/approvals/index.php?view=all">&larr; All bills</a>
{/if}
{include file='approvals/flash.tpl'}
{include file='approvals/master_data_notice.tpl' master_data_error=$detail.invoice.master_data_error}
{include file='approvals/invoice_detail.tpl' detail=$detail buttons=$buttons|default:''}
{if !empty($decide_level)}{include file='approvals/decision.tpl' level=$decide_level detail=$detail}{/if}
</div>
{/block}
