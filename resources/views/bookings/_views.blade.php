{{-- Spec 446: the Day, List and Needs attention views, the Available slots panel and the card dialog (the 444 card
     opened from any view). Everything in them is drawn by _views_script from /bookings/data/*, as text only. --}}
<style>
  .bkv-bar { display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap; margin:-6px 0 14px; }
  .bkv-tabs { display:flex; gap:2px; flex-wrap:wrap; border:1px solid var(--bk-line); background:var(--bk-paper); border-radius:10px; padding:3px; }
  .bkv-tab { display:inline-flex; align-items:center; gap:6px; height:30px; padding:0 13px; border:0; border-radius:7px; background:transparent; color:var(--bk-muted); font-size:13px; font-weight:500;
             cursor:pointer; text-decoration:none; white-space:nowrap; }
  .bkv-tab:hover { color:var(--bk-ink); background:#f6f5f1; }
  .bkv-tab[aria-selected=true] { background:var(--bk-green); color:#fff; }
  .bkv-badge { min-width:18px; height:18px; padding:0 5px; border-radius:999px; background:var(--bk-rose); color:#fff; font-size:10.5px; font-weight:700; display:inline-flex; align-items:center; justify-content:center; }
  .bkv-badge[hidden] { display:none; }
  .bkv-bar-btns { display:flex; gap:6px; flex-wrap:wrap; }
  .bkv-back { display:none; }
  .bk[data-view=calendar] .bkv-act, .bk:not([data-view]) .bkv-act { display:none; }
  .bk[data-view]:not([data-view=calendar]) .bk-main { display:none; }
  .bkv-panel { padding:16px 16px 14px; margin-bottom:16px; }
  .bkv-head { display:flex; align-items:center; gap:10px; flex-wrap:wrap; margin-bottom:12px; }
  .bkv-head h3 { margin:0; font-size:18px; font-weight:600; flex:1 1 180px; }
  .bkv-head .bk-in, .bkv-filters .bk-in { width:auto; height:32px; padding:4px 8px; }
  .bkv-check { display:inline-flex; align-items:center; gap:6px; font-size:12.5px; color:var(--bk-muted); }
  .bkv-counts { display:flex; gap:6px; flex-wrap:wrap; }
  .bkv-pill { font-size:11.5px; font-weight:600; padding:2px 9px; border-radius:999px; background:var(--bk-green-bg); color:var(--bk-green); white-space:nowrap; }
  .bkv-pill-block { background:#f1efe9; color:var(--bk-ink); }
  .bkv-pill-off { background:#f1f1f1; color:#6b7280; }
  .bkv-sub { font-size:11.5px; color:var(--bk-soft); }
  .bkv-none { font-size:12px; color:var(--bk-soft); }

  /* month cells: the first entry, "+N more", the count and the blocks (the 412 chips give way) */
  .bkv-on .bk-cell .bk-chip, .bkv-on .bk-cell .bk-more { display:none; }
  .bkv-count { position:absolute; top:8px; right:8px; font-size:10.5px; font-weight:600; color:var(--bk-muted); }
  .bk-cell-clash ~ .bkv-count { right:26px; }
  .bkv-first { display:inline-flex; align-items:center; gap:5px; max-width:100%; padding:1px 7px 1px 6px; border-radius:5px; font-size:11px; line-height:1.5;
               background:color-mix(in srgb, var(--c) 12%, transparent); color:color-mix(in srgb, var(--c) 82%, #1f2a24); }
  .bkv-first { align-items:flex-start; }
  .bkv-first .bk-dot { margin-top:5px; }
  .bkv-first span { overflow:hidden; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; word-break:break-word; }
  .bkv-more { font-size:10.5px; color:var(--bk-soft); padding-left:6px; }
  .bkv-blocks { font-size:10.5px; padding:0 6px; border-radius:4px; color:var(--bk-ink); background:repeating-linear-gradient(135deg, #f3f2ed 0 5px, #e9e7e0 5px 10px); }

  /* day view */
  .bkv-grid-wrap { overflow-x:auto; border:1px solid var(--bk-line); border-radius:10px; }
  .bkv-grid { --row:26px; display:grid; grid-template-columns:64px repeat(var(--cols), minmax(150px, 1fr)); min-width:min-content; }
  .bkv-corner, .bkv-colhead { position:sticky; top:0; z-index:2; background:#fbfaf7; border-bottom:1px solid var(--bk-line); padding:8px 10px; min-height:48px; }
  .bkv-colhead { border-left:1px solid var(--bk-line); display:flex; flex-direction:column; gap:2px; }
  .bkv-colhead b { font-size:13px; font-weight:600; }
  .bkv-colhead small { font-size:11px; color:var(--bk-soft); }
  .bkv-axis { height:var(--h); }
  .bkv-tick:first-child { transform:none; padding-top:3px; }
  .bkv-tick { height:var(--row); font-size:10.5px; color:var(--bk-soft); text-align:right; padding:0 8px 0 0; line-height:1; transform:translateY(-5px); }
  .bkv-col { position:relative; height:var(--h); border-left:1px solid var(--bk-line); background-color:#f4f3ee;
             background-image:repeating-linear-gradient(to bottom, transparent 0 calc(var(--row) * 4 - 1px), #e4e1d9 calc(var(--row) * 4 - 1px) calc(var(--row) * 4)),
                              repeating-linear-gradient(to bottom, transparent 0 calc(var(--row) - 1px), #efede7 calc(var(--row) - 1px) var(--row)); }
  .bkv-open { position:absolute; left:0; right:0; background:rgba(255,255,255,.82); }
  .bkv-ev { position:absolute; z-index:1; overflow:hidden; text-align:left; border:1px solid color-mix(in srgb, var(--c, #475569) 35%, #fff); border-left:3px solid var(--c, #475569);
            border-radius:6px; padding:3px 6px; font:inherit; font-size:11.5px; line-height:1.3; cursor:pointer; display:flex; flex-direction:column; gap:1px;
            background:color-mix(in srgb, var(--c, #475569) 10%, #fff); color:var(--bk-ink); }
  .bkv-ev:hover, .bkv-ev:focus-visible { box-shadow:0 2px 8px rgba(0,0,0,.12); z-index:3; outline:none; }
  .bkv-ev b { font-size:11px; font-weight:600; }
  .bkv-ev-name { font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .bkv-ev-sub { font-size:10.5px; color:var(--bk-muted); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  .bkv-st-pending { background:#fff7ed; border-color:#fed7aa; }
  .bkv-st-arrived { background:#ecfeff; border-color:#a5f3fc; }
  .bkv-st-done { background:#eef2ff; border-color:#c7d2fe; }
  .bkv-st-no_show { background:#fff1f3; border-color:#fecdd3; }
  .bkv-st-cancelled { background:#f5f5f4; border-color:#e7e5e4; color:#78716c; text-decoration:line-through; opacity:.8; }
  .bkv-ev-block { border-left-color:#78716c; border-color:#d6d3d1; background:repeating-linear-gradient(135deg, #fafaf7 0 8px, #f0eee8 8px 16px); }
  .bkv-ev-clash { box-shadow:inset 0 0 0 1px var(--bk-rose); }

  /* list */
  .bkv-filters { display:flex; flex-wrap:wrap; gap:8px; align-items:center; margin-bottom:10px; }
  .bkv-filters .bkv-q { flex:1 1 220px; }
  .bkv-filters label { display:inline-flex; align-items:center; gap:5px; font-size:12px; color:var(--bk-muted); }
  .bkv-count-line { font-size:12.5px; color:var(--bk-muted); margin:0 0 8px; }
  .bkv-table-wrap { overflow-x:auto; }
  .bkv-table tbody tr { cursor:pointer; }
  .bkv-table tbody tr:hover, .bkv-table tbody tr:focus-visible { background:#faf9f6; outline:none; }
  .bkv-table .bkv-off td { color:var(--bk-soft); }
  .bkv-sorthead { border:0; background:none; padding:0; font:inherit; color:inherit; letter-spacing:inherit; text-transform:inherit; cursor:pointer; }

  /* needs attention */
  .bkv-tiles { display:grid; grid-template-columns:repeat(auto-fill, minmax(170px, 1fr)); gap:8px; margin-bottom:14px; }
  .bkv-tile { display:flex; flex-direction:column; align-items:flex-start; gap:2px; text-align:left; padding:10px 12px; border:1px solid var(--bk-line); border-radius:10px; background:#fff;
              font:inherit; cursor:pointer; color:var(--bk-ink); }
  .bkv-tile b { font-size:22px; font-weight:600; line-height:1.1; color:var(--bk-soft); }
  .bkv-tile-on b { color:var(--bk-rose); }
  .bkv-tile span { font-size:13px; font-weight:600; }
  .bkv-tile small { font-size:11px; color:var(--bk-soft); }
  .bkv-tile[aria-pressed=true] { border-color:var(--bk-green-2); box-shadow:inset 0 0 0 1px var(--bk-green-2); background:var(--bk-green-bg); }
  .bkv-att-list h4 { margin:0 0 6px; font-size:14px; }
  .bkv-att-row { display:grid; grid-template-columns:150px minmax(0, 1fr); gap:2px 12px; width:100%; text-align:left; padding:9px 4px; border:0; border-top:1px solid var(--bk-line);
                 background:none; font:inherit; font-size:13px; color:var(--bk-ink); cursor:pointer; }
  .bkv-att-row:hover { background:#faf9f6; }
  .bkv-att-when { grid-row:span 3; font-size:12px; color:var(--bk-muted); }
  .bkv-why { font-size:12px; color:var(--bk-rose); }

  /* slots */
  .bkv-s-cols { display:grid; grid-template-columns:1fr 1fr; gap:14px; }
  .bkv-s-cols h4 { margin:0 0 6px; font-size:11px; letter-spacing:.06em; text-transform:uppercase; color:var(--bk-muted); }
  .bkv-times { display:flex; flex-wrap:wrap; gap:6px; }
  .bkv-time { height:30px; padding:0 10px; border:1px solid var(--bk-line); border-radius:7px; background:#fff; font-size:12.5px; color:var(--bk-ink); cursor:pointer; }
  .bkv-time:hover { border-color:var(--bk-green-2); color:var(--bk-green); }
  .bkv-s-msg { margin:0 0 10px; }

  .bkv-card-dlg { width:min(440px, calc(100vw - 24px)); }
  .bkv-card-dlg .bkv-card-head { display:flex; justify-content:flex-end; padding:10px 12px 0; }
  .bkv-card-dlg .bk-cards { max-height:75vh; }

  @media (max-width: 900px) {
    .bkv-m-day .bk-cal { display:none; }
    .bkv-m-day .bkv-back { display:inline-flex; }
  }
  @media (max-width: 640px) {
    .bkv-first, .bkv-more, .bkv-blocks span { display:none; }
    .bkv-blocks { font-size:0; width:10px; height:6px; padding:0; }
    .bkv-count { top:4px; right:4px; font-size:9.5px; }
    .bk-cell-clash ~ .bkv-count { top:auto; bottom:3px; right:4px; }
    .bkv-tabs { width:100%; }
    .bkv-tab { flex:1 1 auto; justify-content:center; padding:0 8px; }
    .bkv-bar-btns { width:100%; }
    .bkv-bar-btns > * { flex:1 1 auto; }
    .bkv-s-cols { grid-template-columns:1fr; }
    .bkv-grid { grid-template-columns:52px repeat(var(--cols), minmax(132px, 1fr)); }
    .bkv-att-row { grid-template-columns:1fr; }
    .bkv-att-when { grid-row:auto; }
  }
</style>

<section class="bk-card-box bkv-panel" id="bkv-day" hidden aria-label="Day view">
  <div class="bkv-head">
    <div class="bk-nav">
      <button type="button" id="bkv-d-prev" aria-label="Previous day">&#8249;</button>
      <button type="button" id="bkv-d-today">Today</button>
      <button type="button" id="bkv-d-next" aria-label="Next day">&#8250;</button>
    </div>
    <h3 id="bkv-d-title">&nbsp;</h3>
    <input type="date" class="bk-in" id="bkv-d-date" aria-label="Date">
    <label class="bkv-check"><input type="checkbox" id="bkv-show-cancelled"> Show cancelled</label>
    <div class="bkv-counts" id="bkv-day-counts"></div>
  </div>
  <div class="bkv-grid-wrap"><div class="bkv-grid" id="bkv-grid"></div></div>
</section>

<section class="bk-card-box bkv-panel" id="bkv-list" hidden aria-label="List view">
  <form class="bkv-filters" id="bkv-l-form" autocomplete="off">
    <input type="search" class="bk-in bkv-q" id="bkv-l-q" maxlength="100" placeholder="Search patient, contact, ID or a field value" aria-label="Search">
    <label>From <input type="date" class="bk-in" id="bkv-l-from"></label>
    <label>To <input type="date" class="bk-in" id="bkv-l-to"></label>
    <select class="bk-in" id="bkv-l-staff" aria-label="Staff"><option value="">All staff</option></select>
    <select class="bk-in" id="bkv-l-service" aria-label="Service"><option value="">All services</option></select>
    <select class="bk-in" id="bkv-l-status" aria-label="Status">
      <option value="">All statuses</option>
      @foreach (\App\Models\Appointment::STATUSES as $v => $l)<option value="{{ $v }}">{{ $l }}</option>@endforeach
    </select>
    <select class="bk-in" id="bkv-l-source" aria-label="Source">
      <option value="">All sources</option>
      @foreach (\App\Models\Appointment::SOURCES as $v => $l)<option value="{{ $v }}">{{ $l }}</option>@endforeach
    </select>
    <select class="bk-in" id="bkv-l-sort" aria-label="Sort">
      <option value="asc">Start time: earliest first</option>
      <option value="desc">Start time: latest first</option>
    </select>
    <button type="button" class="bk-btn-ghost" id="bkv-l-clear">Clear</button>
  </form>
  <p class="bkv-count-line" id="bkv-l-count">&nbsp;</p>
  <div class="bkv-table-wrap">
    <table class="bk-table bkv-table">
      <thead><tr><th><button type="button" class="bkv-sorthead" id="bkv-l-sorthead">Start &#8593;</button></th><th>Patient</th><th>Service</th><th>Staff</th><th>Status</th><th>Source</th><th>ID</th></tr></thead>
      <tbody id="bkv-l-rows"></tbody>
    </table>
  </div>
</section>

<section class="bk-card-box bkv-panel" id="bkv-attention" hidden aria-label="Needs attention">
  <div class="bkv-head"><h3>Needs attention</h3><span class="bkv-sub" id="bkv-att-sum"></span></div>
  <div class="bkv-tiles" id="bkv-att-tiles"></div>
  <div class="bkv-att-list" id="bkv-att-list"></div>
</section>

<section class="bk-card-box bkv-panel" id="bkv-slots" aria-label="Available slots">
  <div class="bkv-head">
    <h3>Available slots <span class="bkv-sub" id="bkv-s-when"></span></h3>
    <select class="bk-in" id="bkv-s-service" aria-label="Service"></select>
    <select class="bk-in" id="bkv-s-staff" aria-label="Staff"><option value="">Any staff member</option></select>
    <input type="date" class="bk-in" id="bkv-s-date" aria-label="Date">
  </div>
  <p class="bk-hint bkv-s-msg" id="bkv-s-msg">&nbsp;</p>
  <div class="bkv-s-cols">
    <div><h4>Morning</h4><div class="bkv-times" id="bkv-s-morning"></div></div>
    <div><h4>Afternoon</h4><div class="bkv-times" id="bkv-s-afternoon"></div></div>
  </div>
</section>

<dialog class="bk-dlg bkv-card-dlg" id="bkv-card" aria-label="Booking">
  <div class="bkv-card-head"><button type="button" class="bk-btn-ghost" id="bkv-card-close">Close</button></div>
  <div class="bk-cards" id="bkv-card-body"></div>
</dialog>
