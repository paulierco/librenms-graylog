{{-- Shared Graylog plugin stylesheet. Included once by the device tab and by every plugin page. --}}
<style>
/* ---- Design tokens ---------------------------------------------------
   One place for colour and radius, matching the Semaphore plugin.
   Status colours follow LibreNMS / Bootstrap (success, info, warning, danger). */
.gl-wrap {
    --gl-border:#e3e8ef; --gl-card:#fff; --gl-muted:#667280; --gl-ink:#1f2d3d; --gl-stripe:#f7f9fb;
    --gl-hover:#eef4fb; --gl-rule:#edf0f4; --gl-chip-bg:#eef3f9; --gl-chip-ink:#2c4a6b;
    --gl-accent:#337ab7; --gl-accent-soft:rgba(51,122,183,.12);
    --gl-ok:#3c873c; --gl-info:#276da8; --gl-warn:#8f5200; --gl-err:#b82522; --gl-idle:#5f6b77;
    --gl-ok-bg:#e9f5ea; --gl-ok-ink:#245924; --gl-info-bg:#e5f0fb; --gl-info-ink:#195387;
    --gl-warn-bg:#fdf1df; --gl-warn-ink:#7a4500; --gl-err-bg:#fbe9e8; --gl-err-ink:#941d19;
    --gl-code-bg:#f1f4f8; --gl-code-ink:#34495e;
    --gl-radius:8px; --gl-radius-sm:6px;
    margin-top:12px; color:var(--gl-ink);
}
.dark .gl-wrap {
    --gl-border:#3e444c; --gl-card:#2e3338; --gl-muted:#a0a8b0; --gl-ink:#d0d3d6; --gl-stripe:#33383e;
    --gl-hover:#3a414a; --gl-rule:#3e444c; --gl-chip-bg:#3a4048; --gl-chip-ink:#cfd6dd;
    --gl-accent:#5fa2dd; --gl-accent-soft:rgba(95,162,221,.16);
    --gl-ok:#62c462; --gl-info:#5fa2dd; --gl-warn:#f0b35a; --gl-err:#f07c78; --gl-idle:#6f7780;
    --gl-ok-bg:#243c2b; --gl-ok-ink:#62c462; --gl-info-bg:#23384d; --gl-info-ink:#7cc0ff;
    --gl-warn-bg:#42341e; --gl-warn-ink:#f6c478; --gl-err-bg:#452325; --gl-err-ink:#f98e8b;
    --gl-code-bg:#262a2f; --gl-code-ink:#d0d3d6;
}
.gl-wrap [hidden] { display:none !important; }
.gl-wrap code { color:var(--gl-code-ink); background:var(--gl-code-bg); border:1px solid var(--gl-border); border-radius:4px; padding:0 5px; font-size:.92em; }
.gl-wrap .text-muted, .gl-wrap .help-block { color:var(--gl-muted); }
.gl-wrap .alert { border-radius:var(--gl-radius-sm); padding:9px 13px; margin-bottom:14px; font-size:13px; border-color:transparent; }
.gl-wrap .alert-success { background:var(--gl-ok-bg); color:var(--gl-ok-ink); }
.gl-wrap .alert-info { background:var(--gl-info-bg); color:var(--gl-info-ink); }
.gl-wrap .alert-warning { background:var(--gl-warn-bg); color:var(--gl-warn-ink); }
.gl-wrap .alert-danger { background:var(--gl-err-bg); color:var(--gl-err-ink); }
.gl-wrap .alert .alert-link { color:inherit; text-decoration:underline; }
.gl-wrap .btn:focus-visible, .gl-wrap button:focus-visible { outline:2px solid var(--gl-accent); outline-offset:2px; }
.dark .gl-wrap .form-control, .dark .gl-wrap .input-group-addon { background:var(--gl-code-bg); color:var(--gl-ink); border-color:var(--gl-border); }

/* ---- Page header ------------------------------------------------------ */
.gl-head { display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px; }
.gl-head h3 { margin:0; font-size:18px; font-weight:600; display:flex; align-items:center; flex-wrap:wrap; gap:8px; }
.gl-head-icon { color:var(--gl-accent); }
.gl-head-actions { display:flex; align-items:center; gap:6px; flex-wrap:wrap; }

/* ---- Cards (Bootstrap panels inside the plugin) ------------------------ */
.gl-card { border:1px solid var(--gl-border); background:var(--gl-card); border-radius:var(--gl-radius); padding:12px 14px; margin-bottom:14px; }
.gl-wrap .panel { border:1px solid var(--gl-border); background:var(--gl-card); border-radius:var(--gl-radius); box-shadow:none; margin-bottom:14px; overflow:hidden; }
.gl-wrap .panel > .panel-heading { background:transparent; color:var(--gl-ink); border-color:var(--gl-rule); padding:10px 14px; font-size:13px; }
.gl-wrap .panel > .panel-heading::after { content:""; display:table; clear:both; }
.gl-wrap .panel > .panel-heading strong > .fa { color:var(--gl-accent); }
.gl-wrap .panel > .panel-footer { background:var(--gl-stripe); border-color:var(--gl-rule); padding:9px 14px; }
.gl-wrap .panel .badge, .dark .gl-wrap .panel .badge { background:var(--gl-chip-bg); color:var(--gl-chip-ink); font-weight:600; }
.gl-wrap .progress { background:var(--gl-rule); box-shadow:none; border-radius:999px; }
.gl-wrap .progress-bar { box-shadow:none; }

/* ---- Tables ----------------------------------------------------------- */
.gl-wrap .table { font-size:12px; background:transparent; margin-bottom:0; }
.gl-wrap .table > thead > tr > th { padding:8px 10px; border-bottom:1px solid var(--gl-border); color:var(--gl-muted); font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:.4px; }
.gl-wrap .table > tbody > tr > td { padding:7px 10px; border-top:0; border-bottom:1px solid var(--gl-rule); vertical-align:middle; }
.gl-wrap .table > tbody > tr:last-child > td { border-bottom:0; }
.gl-wrap .table-hover > tbody > tr:hover, .gl-wrap .table-hover > tbody > tr:hover > td { background:var(--gl-hover); }
.gl-wrap .table td.text-right { font-variant-numeric:tabular-nums; }
.gl-hint { font-weight:400; text-transform:none; letter-spacing:0; }

/* Coloured left edge: log rows by severity, status tables by their status */
.gl-wrap tr[data-sev="err"] > td:first-child, .gl-stripes tbody tr:has(.label-danger) > td:first-child { box-shadow:inset 3px 0 0 var(--gl-err); }
.gl-wrap tr[data-sev="warn"] > td:first-child, .gl-stripes tbody tr:not(:has(.label-danger)):has(.label-warning) > td:first-child { box-shadow:inset 3px 0 0 var(--gl-warn); }
.gl-wrap tr[data-sev="info"] > td:first-child { box-shadow:inset 3px 0 0 var(--gl-info); }
.gl-wrap tr[data-sev="debug"] > td:first-child, .gl-wrap tr[data-sev="unknown"] > td:first-child { box-shadow:inset 3px 0 0 var(--gl-idle); }
.gl-stripes tbody tr:not(:has(.label-danger, .label-warning)):has(.label-success) > td:first-child { box-shadow:inset 3px 0 0 var(--gl-ok); }

/* ---- Pills and badges --------------------------------------------------- */
.gl-wrap .label, .gl-sev-badge { display:inline-block; padding:2px 8px; border-radius:999px; font-size:11px; font-weight:600; line-height:1.5; white-space:nowrap; }
.gl-wrap .label-default, .gl-sev-debug, .gl-sev-unk { background:var(--gl-chip-bg); color:var(--gl-chip-ink); }
.gl-wrap .label-success { background:var(--gl-ok-bg); color:var(--gl-ok-ink); }
.gl-wrap .label-info, .gl-wrap .label-primary, .gl-sev-info { background:var(--gl-info-bg); color:var(--gl-info-ink); }
.gl-wrap .label-warning, .gl-sev-warn { background:var(--gl-warn-bg); color:var(--gl-warn-ink); }
.gl-wrap .label-danger, .gl-sev-err { background:var(--gl-err-bg); color:var(--gl-err-ink); }
.gl-dot { width:7px; height:7px; border-radius:50%; background:currentColor; display:inline-block; margin-right:5px; vertical-align:1px; }
.gl-sub-badge, .gl-ev-tag, .gl-if-badge { display:inline-block; font-size:11px; font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace; padding:0 6px; border-radius:4px; border:1px solid var(--gl-border); background:var(--gl-code-bg); color:var(--gl-code-ink); white-space:nowrap; }
.gl-ev-tag { font-size:10px; margin-top:2px; border-color:transparent; background:var(--gl-info-bg); color:var(--gl-info-ink); }
.gl-cnt-badge { display:inline-block; min-width:30px; text-align:center; font-size:11px; font-weight:700; padding:1px 7px; border-radius:999px; background:var(--gl-accent-soft); color:var(--gl-info-ink); }

/* ---- KPI strip ---------------------------------------------------------- */
.gl-kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(140px,1fr)); gap:10px; margin-bottom:14px; }
.gl-kpi { border:1px solid var(--gl-border); border-radius:var(--gl-radius-sm); padding:9px 12px; background:var(--gl-card); position:relative; overflow:hidden; }
.gl-kpi::before { content:""; position:absolute; left:0; top:0; bottom:0; width:3px; background:transparent; }
.gl-kpi.is-ok::before { background:var(--gl-ok); }
.gl-kpi.is-warn::before { background:var(--gl-warn); }
.gl-kpi.is-err::before { background:var(--gl-err); }
.gl-kpi-label { color:var(--gl-muted); font-size:11px; text-transform:uppercase; letter-spacing:.4px; font-weight:600; }
.gl-kpi-value { font-size:20px; font-weight:650; line-height:1.3; font-variant-numeric:tabular-nums; }
.gl-kpi.is-warn .gl-kpi-value { color:var(--gl-warn); }
.gl-kpi.is-err .gl-kpi-value { color:var(--gl-err); }
.gl-kpi-unit { color:var(--gl-muted); font-size:12px; font-weight:500; }

/* ---- Empty states --------------------------------------------------------- */
.gl-empty { display:flex; gap:14px; align-items:flex-start; padding:18px; border:1px dashed var(--gl-border); border-radius:var(--gl-radius); background:var(--gl-stripe); text-align:left; }
.gl-empty-icon { width:36px; height:36px; border-radius:50%; background:var(--gl-accent-soft); color:var(--gl-accent); display:flex; align-items:center; justify-content:center; font-size:16px; flex:0 0 auto; }
.gl-empty-title { font-weight:650; font-size:13px; margin-bottom:3px; }
.gl-empty-body { color:var(--gl-muted); font-size:12px; line-height:1.5; }
.gl-empty-action { margin-top:8px; }

/* ---- Device tab: toolbar, More menu, filter pills --------------------------- */
.gl-primary-bar { display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin-bottom:8px; }
.gl-search-box { flex:1 1 240px; min-width:200px; max-width:440px; }
.gl-more-wrap { position:relative; display:inline-block; }
.gl-more-menu { position:absolute; right:0; top:calc(100% + 4px); z-index:1040; width:340px; max-width:calc(100vw - 32px); background:var(--gl-card); color:inherit; border:1px solid var(--gl-border); border-radius:var(--gl-radius); box-shadow:0 6px 20px rgba(0,0,0,.18); padding:10px 12px; font-size:12px; }
.gl-more-sec { margin-bottom:10px; padding-bottom:8px; border-bottom:1px solid var(--gl-rule); }
.gl-more-sec:last-child { margin-bottom:0; padding-bottom:0; border-bottom:none; }
.gl-more-title { font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:.4px; color:var(--gl-muted); margin-bottom:6px; }
.gl-more-grid { display:grid; grid-template-columns:1fr 1fr; gap:6px; }
.gl-more-actions { display:flex; flex-wrap:wrap; gap:5px; }
.gl-pills { display:flex; flex-wrap:wrap; gap:6px; margin-bottom:10px; align-items:center; }
.gl-pill { cursor:pointer; font-size:12px; font-weight:600; padding:3px 11px; border-radius:999px; border:1px solid var(--gl-border); background:var(--gl-card); color:inherit; }
.gl-pill:hover { background:var(--gl-hover); }
.gl-pill.active { background:var(--gl-accent-soft); color:var(--gl-info-ink); border-color:var(--gl-accent); }
.gl-sub-bar { display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin-bottom:10px; font-size:12px; }
.gl-sub-chip { display:inline-flex; align-items:center; border-radius:999px; border:1px solid var(--gl-border); background:var(--gl-card); overflow:hidden; font-size:11px; }
.gl-sub-chip-btn { border:none; background:transparent; color:inherit; padding:2px 8px; cursor:pointer; }
.gl-sub-chip-btn:hover { background:var(--gl-hover); }
.gl-sub-chip-x { border:none; border-left:1px solid var(--gl-border); background:transparent; color:var(--gl-err); padding:2px 7px; cursor:pointer; font-weight:700; }
.gl-sub-chip-x:hover { background:var(--gl-err-bg); }

/* ---- Device tab: histogram, log rows, timeline ------------------------------- */
.gl-histo-box { padding:10px 14px; border:1px solid var(--gl-border); background:var(--gl-card); border-radius:var(--gl-radius); margin-bottom:14px; }
.gl-key-err { color:var(--gl-err); }
.gl-key-warn { color:var(--gl-warn); }
.gl-key-info { color:var(--gl-info); }
.gl-key-unk { color:var(--gl-muted); }
.gl-row { cursor:pointer; }
.gl-row:focus { outline:2px solid var(--gl-accent); outline-offset:-2px; }
.gl-wrap .gl-fields-row > td, .gl-wrap .table-hover > tbody > tr.gl-fields-row:hover > td { background:var(--gl-stripe); }
.gl-fields-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(280px,1fr)); gap:8px 12px; padding:8px 4px; font-size:12px; }
.gl-field-item { display:flex; flex-direction:column; gap:2px; border:1px solid var(--gl-border); border-radius:var(--gl-radius-sm); padding:5px 8px; background:var(--gl-card); min-width:0; }
.gl-field-head { display:flex; align-items:center; justify-content:space-between; gap:8px; min-width:0; }
.gl-field-key { font-weight:600; font-size:11px; color:var(--gl-muted); overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.gl-field-val { font-family:monospace; font-size:12px; overflow-wrap:anywhere; word-break:normal; }
.gl-field-actions { display:inline-flex; gap:4px; flex-shrink:0; white-space:nowrap; }
.gl-field-btn { border:none; background:transparent; cursor:pointer; padding:0 3px; font-size:11px; }
.gl-field-btn:hover { text-decoration:underline; }
.gl-msg-cell { font-family:monospace; font-size:12px; word-break:break-word; }
.gl-group-list { margin:6px 0 0; padding-left:18px; font-family:monospace; font-size:11px; max-height:200px; overflow-y:auto; }
.gl-tl-item { border:1px solid var(--gl-border); border-left:4px solid var(--gl-info); padding:7px 12px; margin-bottom:8px; background:var(--gl-card); border-radius:var(--gl-radius-sm); }
.gl-tl-danger { border-left-color:var(--gl-err); }
.gl-tl-warning { border-left-color:var(--gl-warn); }
.gl-tl-success { border-left-color:var(--gl-ok); }

/* ---- Shared plugin navigation (D1) & Fleet Overview layout (D2) ------------- */
.gl-nav { display:flex; flex-wrap:wrap; align-items:center; gap:8px 14px; border-bottom:1px solid var(--gl-border); padding-bottom:10px; margin-bottom:16px; }
.gl-nav-brand { font-size:15px; font-weight:700; color:var(--gl-ink); display:inline-flex; align-items:center; gap:6px; white-space:nowrap; }
.gl-nav-brand .fa { color:var(--gl-accent); }
.gl-nav-links { display:flex; flex-wrap:wrap; align-items:center; gap:4px; flex:1 1 auto; min-width:0; }
.gl-nav-link { display:inline-block; padding:4px 10px; border-radius:var(--gl-radius-sm); font-size:13px; font-weight:500; color:var(--gl-ink); text-decoration:none; border:1px solid transparent; }
.gl-nav-link:hover { background:var(--gl-hover); color:var(--gl-ink); text-decoration:none; }
.gl-nav-link.is-active { background:var(--gl-accent-soft); color:var(--gl-info-ink); border-color:var(--gl-accent); font-weight:600; }
.gl-nav-link:focus-visible, .gl-more-panel > summary:focus-visible { outline:2px solid var(--gl-accent); outline-offset:2px; }
.gl-nav-ext { font-size:12px; color:var(--gl-info-ink); white-space:nowrap; }
.gl-status-hero { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:flex-start; gap:12px; margin-bottom:12px; }
.gl-status-title { margin:0; font-size:22px; font-weight:700; line-height:1.25; color:var(--gl-ink); }
.gl-status-sub { margin:3px 0 0; font-size:13px; color:var(--gl-muted); }
.gl-range-bar { display:flex; flex-wrap:wrap; align-items:center; gap:6px; }
.gl-comp-bar { display:flex; height:12px; border-radius:999px; overflow:hidden; background:var(--gl-rule); gap:1px; margin-bottom:8px; }
.gl-comp-seg { height:100%; min-width:4px; }
.gl-comp-seg.is-log { background:var(--gl-ok); }
.gl-comp-seg.is-silent { background:var(--gl-err); }
.gl-comp-seg.is-name { background:var(--gl-warn); }
.gl-comp-seg.is-down { background:var(--gl-idle); }
.gl-comp-seg.is-unk { background:var(--gl-info); }
.gl-comp-legend { display:flex; flex-wrap:wrap; align-items:center; gap:8px 16px; font-size:13px; color:var(--gl-ink); margin-bottom:16px; }
.gl-leg-item { display:inline-flex; align-items:center; gap:5px; }
.gl-leg-swatch { width:10px; height:10px; border-radius:2px; display:inline-block; flex:0 0 auto; }
.gl-leg-swatch.is-log { background:var(--gl-ok); }
.gl-leg-swatch.is-silent { background:var(--gl-err); }
.gl-leg-swatch.is-name { background:var(--gl-warn); border-radius:50%; }
.gl-leg-swatch.is-down { background:var(--gl-idle); transform:rotate(45deg); width:8px; height:8px; }
.gl-leg-swatch.is-unk { background:var(--gl-info); border-radius:50%; }
.gl-setup-box { margin-top:6px; padding:8px 10px; border:1px solid var(--gl-border); border-radius:var(--gl-radius-sm); background:var(--gl-code-bg); display:flex; flex-wrap:wrap; align-items:flex-start; justify-content:space-between; gap:8px; }
.gl-setup-box code { border:0; padding:0; background:transparent; white-space:pre-wrap; word-break:break-word; flex:1 1 200px; min-width:0; }
.gl-pager { display:flex; flex-wrap:wrap; justify-content:space-between; align-items:center; gap:8px; font-size:12px; color:var(--gl-muted); }
.gl-more-links { display:flex; flex-direction:column; gap:10px; margin-top:6px; }
.gl-more-panel { border:1px solid var(--gl-border); border-radius:var(--gl-radius); background:var(--gl-card); overflow:hidden; }
.gl-more-panel > summary { cursor:pointer; padding:10px 14px; font-size:13px; font-weight:600; color:var(--gl-ink); list-style:none; display:flex; justify-content:space-between; align-items:center; }
.gl-more-panel > summary::-webkit-details-marker { display:none; }
.gl-more-panel > summary:hover { background:var(--gl-hover); }
.gl-more-panel[open] > summary { border-bottom:1px solid var(--gl-rule); }
@media (max-width:600px) {
    .gl-status-title { font-size:19px; }
    .gl-wrap { overflow-x:clip; }
    .gl-wrap .btn-group { flex-wrap:wrap; }
    .gl-stack-wrap { overflow-x:visible; border:0; }
    .gl-stack-table, .gl-stack-table tbody, .gl-stack-table tr, .gl-stack-table td { display:block; width:100% !important; min-width:0 !important; box-sizing:border-box; }
    .gl-stack-table thead { position:absolute; width:1px; height:1px; padding:0; margin:-1px; overflow:hidden; clip:rect(0,0,0,0); border:0; }
    .gl-stack-table > tbody > tr { padding:10px 12px; border-bottom:1px solid var(--gl-rule); position:relative; }
    .gl-stack-table > tbody > tr:last-child { border-bottom:0; }
    .gl-stack-table > tbody > tr > td { border-bottom:0 !important; padding:3px 0 !important; text-align:left !important; white-space:normal !important; overflow-wrap:anywhere; word-break:break-word; box-shadow:none !important; }
    .gl-stripes.gl-stack-table tbody tr:has(.label-danger) { box-shadow:inset 3px 0 0 var(--gl-err); }
    .gl-stripes.gl-stack-table tbody tr:not(:has(.label-danger)):has(.label-warning) { box-shadow:inset 3px 0 0 var(--gl-warn); }
    .gl-stripes.gl-stack-table tbody tr:not(:has(.label-danger, .label-warning)):has(.label-success) { box-shadow:inset 3px 0 0 var(--gl-ok); }
}
</style>
