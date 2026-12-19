<style>
  /* Spec 412: the booking screens (calendar and setup), after the reference: a calm paper look, a serif title, green accents. */
  .bk { --bk-ink:#1f2a24; --bk-muted:#6b7570; --bk-soft:#8a948f; --bk-line:#e7e5df; --bk-paper:#ffffff; --bk-bg:#f6f5f1; --bk-green:#1f6a43; --bk-green-2:#2f8a59;
        --bk-green-bg:#eef6f0; --bk-amber:#b45309; --bk-rose:#be123c; max-width:1180px; margin:0 auto; padding:18px 16px 40px; color:var(--bk-ink); }
  .bk * { box-sizing:border-box; }
  .bk svg { width:15px; height:15px; flex:none; }
  .bk-top { display:flex; align-items:flex-end; justify-content:space-between; gap:16px; flex-wrap:wrap; margin-bottom:22px; }
  .bk-h { font-family:Georgia, 'Iowan Old Style', 'Times New Roman', serif; font-size:44px; line-height:1.05; font-weight:500; letter-spacing:-.02em; margin:0; color:var(--bk-ink); }
  .bk-h-dot { color:var(--bk-green-2); }
  .bk-sub { margin-top:8px; font-size:13px; color:var(--bk-muted); }
  .bk-tools { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
  .bk-pick { display:inline-flex; align-items:center; gap:6px; border:1px solid var(--bk-line); background:var(--bk-paper); border-radius:8px; padding:0 4px 0 10px; height:34px; font-size:13px; color:var(--bk-ink); }
  .bk-pick select { border:0; background:transparent; font-size:13px; padding:0 22px 0 2px; height:32px; color:var(--bk-ink); max-width:220px; }
  .bk-pick select:focus { outline:none; box-shadow:none; }
  .bk-pick-one { padding-right:12px; }
  .bk-btn { display:inline-flex; align-items:center; justify-content:center; gap:6px; height:34px; padding:0 14px; border-radius:8px; border:1px solid var(--bk-green); background:var(--bk-green);
            color:#fff; font-size:13px; font-weight:600; cursor:pointer; text-decoration:none; white-space:nowrap; }
  .bk-btn:hover { background:#185736; }
  .bk-btn:disabled { opacity:.55; cursor:default; }
  .bk-btn-ghost { display:inline-flex; align-items:center; justify-content:center; height:34px; padding:0 14px; border-radius:8px; border:1px solid var(--bk-line); background:var(--bk-paper);
            color:var(--bk-ink); font-size:13px; font-weight:500; cursor:pointer; text-decoration:none; white-space:nowrap; }
  .bk-btn-ghost:hover { border-color:#cfcbc2; }
  .bk-btn-danger { border-color:#f3c2cd; color:var(--bk-rose); }
  .bk-clash-pill { height:30px; padding:0 12px; border-radius:999px; border:1px solid #f3c2cd; background:#fff1f3; color:var(--bk-rose); font-size:12px; font-weight:600; cursor:pointer; }
  .bk-card-box { background:var(--bk-paper); border:1px solid var(--bk-line); border-radius:14px; }
  .bk-main { display:grid; grid-template-columns:minmax(0, 1fr) 380px; gap:20px; align-items:start; }

  /* month */
  .bk-cal { padding:18px 18px 14px; }
  .bk-cal-head { display:flex; align-items:center; gap:10px; margin-bottom:14px; }
  .bk-cal-head h3 { margin:0; font-size:19px; font-weight:600; flex:1; }
  .bk-ico { color:var(--bk-soft); width:18px !important; height:18px !important; }
  .bk-nav { display:flex; align-items:center; gap:2px; }
  .bk-nav button { border:0; background:transparent; color:var(--bk-ink); font-size:13px; height:30px; min-width:30px; padding:0 8px; border-radius:6px; cursor:pointer; }
  .bk-nav button:hover { background:#f1efe9; }
  .bk-nav button:first-child, .bk-nav button:last-child { font-size:20px; line-height:1; }
  .bk-week { display:grid; grid-template-columns:repeat(7, minmax(0, 1fr)); font-size:10.5px; font-weight:600; letter-spacing:.08em; text-transform:uppercase; color:var(--bk-muted);
             padding:0 0 8px; border-bottom:1px solid var(--bk-line); }
  .bk-week span { padding-left:8px; }
  .bk-grid { display:grid; grid-template-columns:repeat(7, minmax(0, 1fr)); }
  .bk-cell { position:relative; min-height:84px; padding:7px 6px 6px 8px; border:0; border-right:1px solid #f0eee8; border-bottom:1px solid #f0eee8; background:transparent; text-align:left;
             display:flex; flex-direction:column; align-items:flex-start; gap:3px; cursor:pointer; font:inherit; color:inherit; min-width:0; }
  .bk-cell:nth-child(7n) { border-right:0; }
  .bk-cell:hover { background:#faf9f6; }
  .bk-cell:focus-visible { outline:2px solid var(--bk-green-2); outline-offset:-2px; }
  .bk-out { color:#b9bdb8; background:#fbfbf9; }
  .bk-num { font-size:12.5px; font-weight:500; width:22px; height:22px; display:inline-flex; align-items:center; justify-content:center; border-radius:999px; margin:-2px 0 2px -4px; }
  .bk-is-today .bk-num { border:1px solid var(--bk-ink); }
  .bk-sel { background:var(--bk-green-bg) !important; box-shadow:inset 0 0 0 2px var(--bk-green-2); border-radius:4px; }
  .bk-sel .bk-num { background:var(--bk-green); color:#fff; border:0; }
  .bk-chip { display:inline-flex; align-items:center; gap:5px; max-width:100%; padding:1px 7px 1px 6px; border-radius:5px; font-size:11px; line-height:1.5;
             background:color-mix(in srgb, var(--c) 12%, transparent); color:color-mix(in srgb, var(--c) 82%, #1f2a24); }
  .bk-chip-name { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
  .bk-dot { display:inline-block; width:6px; height:6px; border-radius:999px; background:var(--c, #475569); flex:none; }
  .bk-more { font-size:10.5px; color:var(--bk-soft); padding-left:6px; }
  .bk-dots { display:none; gap:3px; align-items:center; }
  .bk-dots small { font-size:9.5px; color:var(--bk-soft); }
  .bk-cell-clash { position:absolute; top:6px; right:6px; width:16px; height:16px; border-radius:999px; background:var(--bk-rose); color:#fff; font-size:10px; font-weight:700;
                   display:inline-flex; align-items:center; justify-content:center; }
  .bk-legend { display:flex; flex-wrap:wrap; gap:6px 16px; padding:14px 4px 2px; font-size:11.5px; color:var(--bk-muted); }
  .bk-leg { display:inline-flex; align-items:center; gap:6px; }
  .bk-tz { display:flex; align-items:center; gap:6px; margin-top:22px; font-size:11.5px; color:var(--bk-soft); }

  /* day */
  .bk-day { background:var(--bk-paper); border:1px solid var(--bk-line); border-radius:14px; overflow:hidden; position:sticky; top:76px; max-height:calc(100vh - 96px); display:flex; flex-direction:column; }
  .bk-day-head { display:flex; align-items:center; gap:12px; padding:16px 16px 14px; background:linear-gradient(180deg, #f1f8f2, #ffffff); border-bottom:1px solid var(--bk-line); flex-wrap:wrap; }
  .bk-datebox { width:44px; height:50px; border:1px solid var(--bk-line); border-radius:8px; background:#fff; display:flex; flex-direction:column; align-items:center; justify-content:center; }
  .bk-datebox span { font-size:9.5px; font-weight:700; letter-spacing:.08em; color:var(--bk-green); }
  .bk-datebox b { font-size:19px; font-weight:600; line-height:1.1; }
  .bk-day-titles { flex:1; min-width:150px; }
  .bk-day-titles h3 { margin:0; font-size:19px; font-weight:600; }
  .bk-day-sum { display:flex; align-items:center; gap:5px; font-size:12px; color:var(--bk-muted); margin-top:3px; }
  .bk-day-sum svg { color:var(--bk-green); width:13px; height:13px; }
  .bk-cards { overflow-y:auto; padding:6px 16px 16px; }
  .bk-none { color:var(--bk-soft); font-size:13px; padding:18px 0; }
  .bk-bcard { padding:16px 0; border-bottom:1px solid var(--bk-line); }
  .bk-bcard:last-child { border-bottom:0; }
  .bk-bcard-off { opacity:.6; }
  .bk-bcard-clash { box-shadow:inset 3px 0 0 var(--bk-rose); padding-left:10px; }
  .bk-bcard-top { display:flex; justify-content:space-between; align-items:center; gap:8px; }
  .bk-time { display:flex; align-items:baseline; gap:6px; font-size:13px; }
  .bk-time span { font-size:11px; color:var(--bk-soft); }
  .bk-time span::before { content:'\00b7  '; }
  .bk-badges { display:flex; gap:6px; flex-wrap:wrap; justify-content:flex-end; }
  .bk-badge { font-size:11px; font-weight:600; padding:1px 8px; border-radius:999px; background:#f1efe9; color:var(--bk-muted); white-space:nowrap; }
  .bk-st-confirmed { background:transparent; color:var(--bk-green-2); padding:1px 0; }
  .bk-st-pending { background:#fff7ed; color:var(--bk-amber); }
  .bk-st-cancelled { background:#f1f1f1; color:#6b7280; }
  .bk-st-no_show { background:#fff1f3; color:var(--bk-rose); }
  .bk-st-done { background:#eef2ff; color:#4338ca; }
  .bk-st-arrived { background:#ecfeff; color:#0e7490; }
  .bk-st-blocked { background:#f1efe9; color:var(--bk-ink); }
  .bk-bcard-block { background:repeating-linear-gradient(135deg, #fafaf7 0 8px, #f3f2ed 8px 16px); padding-left:10px; padding-right:10px; border-radius:8px; }
  .bk-day-btns { display:flex; gap:6px; margin-left:auto; flex-wrap:wrap; }
  .bk-status { height:28px; border:1px solid var(--bk-line); border-radius:7px; background:#fff; font-size:12px; color:var(--bk-ink); padding:0 6px; }
  .bk-contact { font-style:italic; }
  .bk-hist { margin-top:0; }
  .bk-hist-row { padding:6px 0; border-top:1px solid var(--bk-line); }
  .bk-hist-row:first-of-type { border-top:0; }
  .bk-hist-ch { font-size:11.5px; color:var(--bk-muted); padding-left:8px; word-break:break-word; }
  .bk-hist-ch s { color:var(--bk-soft); }
  .bk-hist-ch b { font-weight:500; color:var(--bk-ink); }
  .bk-lbl.bk-check { flex-direction:row; align-items:center; gap:8px; color:var(--bk-ink); }
  .bk-lbl.bk-check input { width:auto; margin:0; }
  .bk-end { color:var(--bk-green); font-weight:500; }
  .bk-badge-clash { background:#fff1f3; color:var(--bk-rose); }
  .bk-name { font-family:Georgia, 'Iowan Old Style', 'Times New Roman', serif; font-size:19px; font-weight:600; margin:8px 0 4px; word-break:break-word; }
  .bk-svc { display:flex; align-items:center; gap:6px; font-size:13px; color:color-mix(in srgb, var(--c) 85%, #1f2a24); margin-bottom:4px; }
  .bk-line { display:flex; align-items:center; gap:6px; font-size:12px; color:var(--bk-muted); margin-top:3px; word-break:break-word; }
  .bk-line svg { width:13px; height:13px; color:var(--bk-soft); }
  .bk-notes { font-size:12px; color:var(--bk-muted); margin:6px 0 0; white-space:pre-wrap; word-break:break-word; }
  .bk-fields { margin-top:12px; padding:10px 12px; background:#fafaf7; border-radius:8px; font-size:12px; }
  .bk-fields summary { cursor:pointer; color:var(--bk-muted); font-size:11.5px; margin-bottom:4px; }
  .bk-field { display:flex; justify-content:space-between; gap:12px; padding:3px 0; }
  .bk-field span { color:var(--bk-soft); }
  .bk-field b { font-weight:500; text-align:right; word-break:break-word; }
  .bk-rem { margin-top:10px; padding:10px 12px; border-radius:8px; background:var(--bk-green-bg); font-size:12px; }
  .bk-rem-failed { background:#fff1f3; }
  .bk-rem-off { background:#f5f5f3; }
  .bk-rem-src { font-size:11px; color:var(--bk-green); font-weight:600; margin-bottom:2px; }
  .bk-rem-head { display:flex; justify-content:space-between; gap:8px; align-items:baseline; }
  .bk-rem-head b { font-size:13px; }
  .bk-rem-st { font-size:11px; color:var(--bk-green-2); font-weight:600; }
  .bk-rem-failed .bk-rem-st { color:var(--bk-rose); }
  .bk-rem-off .bk-rem-st { color:var(--bk-muted); }
  .bk-rem .bk-line { color:var(--bk-ink); font-weight:500; }
  .bk-rem-lead, .bk-rem-to { font-size:11px; color:var(--bk-soft); margin-top:2px; padding-left:19px; }
  .bk-rem-to { padding-left:0; }
  .bk-rem-note { font-size:11px; color:var(--bk-muted); margin-top:3px; }
  .bk-rem-none { margin-top:10px; font-size:11.5px; color:var(--bk-soft); }
  .bk-link { border:0; background:none; padding:0; margin-top:5px; color:var(--bk-green); font-size:12px; text-decoration:underline; cursor:pointer; }
  .bk-foot { display:flex; flex-direction:column; gap:10px; margin-top:12px; }
  .bk-conv { align-self:flex-start; display:inline-flex; align-items:center; gap:6px; height:30px; padding:0 12px; border:1px solid var(--bk-line); border-radius:7px; font-size:12px; color:var(--bk-ink); text-decoration:none; }
  .bk-conv::before { content:''; width:8px; height:8px; border-radius:999px; background:var(--bk-green); }
  .bk-acts { display:flex; gap:6px; flex-wrap:wrap; }
  .bk-act { height:28px; padding:0 10px; border:1px solid var(--bk-line); border-radius:7px; background:#fff; font-size:12px; color:var(--bk-ink); cursor:pointer; }
  .bk-act:hover { border-color:#cfcbc2; }
  .bk-act-confirm { border-color:var(--bk-green-2); color:var(--bk-green); }
  .bk-act-cancel, .bk-act-no_show { color:var(--bk-rose); }

  /* dialog, toast */
  .bk-dlg { border:0; border-radius:14px; padding:0; width:min(460px, calc(100vw - 24px)); box-shadow:0 20px 60px rgba(0,0,0,.25); color:var(--bk-ink); }
  .bk-dlg::backdrop { background:rgba(20,24,22,.35); }
  .bk-form { padding:20px; display:flex; flex-direction:column; gap:12px; }
  .bk-form h3 { margin:0; font-family:Georgia, 'Times New Roman', serif; font-size:21px; font-weight:600; word-break:break-word; }
  .bk-form-body { display:flex; flex-direction:column; gap:10px; max-height:60vh; overflow-y:auto; }
  .bk-lbl { display:flex; flex-direction:column; gap:4px; font-size:12px; color:var(--bk-muted); }
  .bk-lbl input, .bk-lbl select, .bk-lbl textarea, .bk-in { border:1px solid var(--bk-line); border-radius:8px; padding:7px 9px; font-size:13px; color:var(--bk-ink); background:#fff; width:100%; }
  .bk-hint { font-size:12px; color:var(--bk-muted); margin:0; }
  .bk-err { color:var(--bk-rose); font-size:12.5px; margin:0; min-height:1em; white-space:pre-wrap; }
  .bk-form-acts { display:flex; justify-content:flex-end; gap:8px; flex-wrap:wrap; }
  .bk-toast { position:fixed; left:50%; bottom:22px; transform:translateX(-50%); background:#1f2a24; color:#fff; padding:9px 16px; border-radius:999px; font-size:13px; z-index:60; max-width:calc(100vw - 32px); }
  .bk-empty { padding:28px; text-align:center; color:var(--bk-muted); }
  .bk-empty-title { font-weight:600; color:var(--bk-ink); margin-bottom:6px; }

  /* setup */
  .bk-sec { padding:18px 18px 16px; margin-bottom:16px; }
  .bk-sec-head { display:flex; align-items:flex-start; justify-content:space-between; gap:12px; flex-wrap:wrap; margin-bottom:12px; }
  .bk-sec-head h3 { margin:0; font-size:16px; font-weight:600; }
  .bk-sec-head p { margin:3px 0 0; font-size:12px; color:var(--bk-muted); max-width:640px; }
  .bk-table { width:100%; border-collapse:collapse; font-size:13px; }
  .bk-table th { text-align:left; font-size:10.5px; letter-spacing:.06em; text-transform:uppercase; color:var(--bk-muted); font-weight:600; padding:6px 6px; border-bottom:1px solid var(--bk-line); }
  .bk-table td { padding:6px; border-bottom:1px solid #f2f0ea; vertical-align:top; }
  .bk-table input[type=text], .bk-table input[type=number], .bk-table select { border:1px solid var(--bk-line); border-radius:7px; padding:6px 8px; font-size:13px; width:100%; background:#fff; }
  .bk-row-acts { display:flex; gap:8px; margin-top:12px; flex-wrap:wrap; align-items:center; }
  .bk-x { border:0; background:none; color:var(--bk-soft); cursor:pointer; font-size:16px; line-height:1; padding:4px; }
  .bk-x:hover { color:var(--bk-rose); }
  .bk-sub-fields { background:#fafaf7; border-radius:8px; padding:8px 10px; margin-top:6px; }
  .bk-grid2 { display:grid; grid-template-columns:repeat(auto-fill, minmax(200px, 1fr)); gap:12px; }
  .bk-hours { display:grid; grid-template-columns:110px 1fr; gap:6px 12px; align-items:start; font-size:13px; }
  .bk-hours .bk-day-name { padding-top:7px; font-weight:500; }
  .bk-ranges { display:flex; flex-wrap:wrap; gap:6px; align-items:center; }
  .bk-range { display:inline-flex; align-items:center; gap:4px; border:1px solid var(--bk-line); border-radius:8px; padding:2px 4px 2px 6px; background:#fff; }
  .bk-range input { border:0; font-size:12.5px; padding:4px 2px; width:96px; }
  .bk-off { font-size:12px; color:var(--bk-soft); padding:6px 0; }
  .bk-small { height:28px; padding:0 10px; font-size:12px; }
  .bk-tag { display:inline-flex; align-items:center; gap:5px; font-size:11.5px; padding:2px 8px; border-radius:999px; background:#f1efe9; color:var(--bk-muted); }
  .bk-tag-on { background:var(--bk-green-bg); color:var(--bk-green); }
  .bk-key { font-family:ui-monospace, Menlo, Consolas, monospace; font-size:12px; }
  .bk-clashes { background:#fff1f3; border-radius:8px; padding:10px 12px; font-size:12.5px; color:#7f1d1d; margin-top:10px; }
  .bk-tabs { display:flex; gap:6px; flex-wrap:wrap; margin-bottom:12px; }
  .bk-tab { height:30px; padding:0 12px; border:1px solid var(--bk-line); border-radius:999px; background:#fff; font-size:12.5px; cursor:pointer; }
  .bk-tab[aria-pressed=true] { background:var(--bk-green); border-color:var(--bk-green); color:#fff; }

  /* phone */
  @media (max-width: 900px) {
    .bk-main { grid-template-columns:minmax(0, 1fr); }
    .bk-day { position:static; max-height:none; }
    .bk-cards { overflow:visible; }
  }
  @media (max-width: 640px) {
    .bk { padding:12px 10px 32px; }
    .bk-h { font-size:32px; }
    .bk-top { margin-bottom:14px; }
    .bk-tools { width:100%; }
    .bk-pick { flex:1 1 140px; }
    .bk-pick select { max-width:none; width:100%; }
    .bk-cal { padding:12px 8px 10px; }
    .bk-cal-head h3 { font-size:17px; }
    .bk-week span { padding-left:0; text-align:center; font-size:9.5px; letter-spacing:.04em; }
    .bk-cell { min-height:52px; padding:5px 2px; align-items:center; }
    .bk-num { margin:0 0 2px; }
    .bk-chip, .bk-more { display:none; }
    .bk-dots { display:flex; }
    .bk-cell-clash { top:3px; right:3px; width:13px; height:13px; font-size:9px; }
    .bk-legend { font-size:11px; gap:4px 12px; }
    .bk-day-head { padding:14px 12px; }
    .bk-day-head .bk-btn { width:100%; }
    .bk-cards { padding:4px 12px 12px; }
    .bk-hours { grid-template-columns:1fr; }
    .bk-table thead { display:none; }
    .bk-table tr { display:grid; grid-template-columns:1fr 1fr; gap:6px; padding:10px 0; border-bottom:1px solid var(--bk-line); }
    .bk-table td { border:0; padding:0; }
    .bk-table td.bk-wide { grid-column:1 / -1; }
  }
</style>
