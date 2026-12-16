<x-layout>
  <x-slot name="title">Org Chart</x-slot>
  <x-slot name="heading">Org Chart</x-slot>

  {{--
    Spec 413: the org chart as boxes on a canvas, the same screen as the bot's spec 104 (its org-canvas, box-panel,
    team-editor and levels-panel), built the way this site's flow editor is (chatbot/editor.blade.php: plain script,
    SVG lines, pan, zoom, minimap). Every change is one call to this page's routes, which write through the same
    OrgChartStore and ChartEditor as the identity API; the answer (or its refusal) is shown as the server gave it.
    Names, titles and page names are set as text only.
  --}}
  <style>
    .oc { display: grid; gap: 16px; min-width: 0; color: #111827; font-size: 14px; line-height: 20px; }
    .oc [hidden] { display: none !important; }
    .oc-intro { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; }
    .oc-intro p { max-width: 48rem; margin: 0; font-size: 14px; line-height: 20px; color: #4b5563; }
    .oc-links { display: flex; gap: 12px; font-size: 14px; font-weight: 600; }
    .oc-links a { color: #4338ca; text-decoration: none; }
    .oc-links a:hover { text-decoration: underline; }
    .oc-note { margin: 0; border-radius: 6px; padding: 8px 12px; font-size: 14px; line-height: 20px; }
    .oc-note.err { border: 1px solid #fecaca; background: #fef2f2; color: #991b1b; }
    .oc-note.warn { border: 1px solid #fcd34d; background: #fffbeb; color: #78350f; display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
    .oc-muted { margin: 0; font-size: 14px; color: #4b5563; }

    /* The canvas (the flow builder's look): grey dotted ground, the boxes and their lines move together. */
    .oc-canvas { position: relative; height: calc(100svh - 12rem); min-height: 420px; overflow: hidden; border: 1px solid #d1d5db;
      border-radius: 8px; background-color: #f3f4f6; box-shadow: 0 1px 2px rgb(0 0 0 / .05); touch-action: none; user-select: none; -webkit-user-select: none; }
    .oc-canvas.moving, .oc-canvas.moving * { cursor: grabbing !important; }
    .oc-world { position: absolute; left: 0; top: 0; transform-origin: 0 0; }
    .oc-lines { position: absolute; left: 0; top: 0; overflow: visible; pointer-events: none; }
    .oc-lines path { fill: none; stroke: #4b5563; stroke-width: 2; }
    .oc-lines path.temp { stroke-dasharray: 5 4; }

    .oc-node { position: absolute; left: 0; top: 0; width: 264px; outline: none; border-radius: 12px; cursor: pointer; }
    .oc-node.movable { cursor: grab; }
    .oc-node:focus-visible { outline: 3px solid #4338ca; outline-offset: 2px; }
    .oc-node.dragging { z-index: 5; }
    .oc-node.dragging .oc-card { box-shadow: 0 10px 24px rgb(0 0 0 / .18); }
    .oc-card { display: grid; gap: 4px; min-height: 112px; box-sizing: border-box; padding: 10px 12px; text-align: left;
      background: #fff; border: 1px solid #9ca3af; border-radius: 12px; box-shadow: 0 1px 2px rgb(0 0 0 / .05); }
    /* Spec 417: a team's boxes (its Team Leader boxes and every box under them) share the team's colour. */
    .oc-node.inteam .oc-card { border-left: 4px solid var(--team-line); background: var(--team-tint); }
    .oc-node.sel .oc-card { border-color: #0f766e; box-shadow: 0 0 0 2px rgb(15 118 110 / .3); }
    .oc-node.sel.inteam .oc-card { border-left-color: #0f766e; }
    .oc-node.inteam .oc-team { background: #fff; color: var(--team-text); box-shadow: inset 0 0 0 1px var(--team-line); }
    /* Spec 417 amendment 1: a team is one card (L.cardHeight gives its height; these sizes add up to it). */
    .oc-node.oc-teamcard { width: 300px; }
    .oc-tc { box-sizing: border-box; height: 100%; overflow: hidden; border: 1px solid #d1d5db; border-radius: 12px; background: #fff; text-align: left; }
    .oc-node.sel .oc-tc { border-color: #0f766e; box-shadow: 0 0 0 2px rgb(15 118 110 / .3); }
    .oc-node.dragging .oc-tc { box-shadow: 0 10px 24px rgb(0 0 0 / .18); }
    .oc-tc-head { box-sizing: border-box; height: 48px; margin: -1px -1px 0; padding: 12px 16px; border-radius: 12px 12px 0 0; background: var(--team-line);
      overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font-size: 18px; line-height: 24px; font-weight: 700; color: #fff; }
    .oc-tc-body { padding: 12px 16px; }
    .oc-tc-body p { margin: 0; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
    .oc-tc-label { margin-bottom: 2px !important; font-size: 14px; line-height: 20px; font-weight: 600; color: #4b5563; }
    .oc-tc-oics { margin-bottom: 10px !important; font-size: 16px; line-height: 22px; font-weight: 700; color: #111827; }
    .oc-tc-row { font-size: 14px; line-height: 20px; color: #1f2937; }
    .oc-tc-row:last-of-type { margin-bottom: 12px !important; }
    .oc-tc-pages { box-sizing: border-box; padding: 10px 12px; border-radius: 8px; background: var(--team-tint); }
    .oc-tc-ptitle { margin-bottom: 4px !important; font-size: 14px; line-height: 20px; font-weight: 600; color: var(--team-text); }
    .oc-tc-page { font-size: 14px; line-height: 20px; font-weight: 600; color: #111827; }
    .oc-make { display: inline-flex; min-height: 32px; justify-self: start; box-sizing: border-box; align-items: center; justify-content: center; border: 1px solid #4f46e5;
      border-radius: 6px; background: #fff; padding: 0 8px; font: inherit; font-size: 14px; line-height: 20px; font-weight: 600; color: #4338ca; cursor: pointer; }
    .oc-make:hover { background: #eef2ff; }
    .oc-make:focus-visible { outline: 2px solid #6366f1; outline-offset: 2px; }
    .oc-radio { display: grid; gap: 8px; }
    .oc-radio label { display: flex; align-items: center; gap: 8px; font-size: 14px; color: #1f2937; }
    .oc-radio input { width: 16px; height: 16px; margin: 0; }
    .oc-lines-list { display: grid; gap: 4px; margin: 0; padding: 0; list-style: none; font-size: 14px; line-height: 20px; color: #374151; }
    .oc-foot { display: grid; gap: 8px; padding: 12px 16px; border-top: 1px solid #e5e7eb; }
    .oc-head { display: flex; min-width: 0; align-items: flex-start; justify-content: space-between; gap: 8px; }
    .oc-title { min-width: 0; margin: 0; font-size: 16px; line-height: 24px; font-weight: 600; color: #111827; overflow-wrap: anywhere; }
    .oc-level { flex: none; border-radius: 4px; background: #eef2ff; padding: 2px 6px; font-size: 14px; line-height: 20px; font-weight: 600; color: #4338ca; }
    .oc-who { margin: 0; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font-size: 16px; line-height: 24px; color: #374151; }
    .oc-who.vacant { color: #6b7280; font-style: italic; }
    .oc-team { margin: 0; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; border-radius: 4px; background: #eef2ff; padding: 2px 6px;
      font-size: 14px; line-height: 20px; font-weight: 600; color: #3730a3; }
    .oc-noteam { margin: 0; font-size: 14px; line-height: 20px; color: #6b7280; }
    .oc-handle { position: absolute; left: 50%; width: 12px; height: 12px; box-sizing: border-box; margin-left: -6px; border: 2px solid #4b5563;
      border-radius: 999px; background: #fff; pointer-events: none; }
    .oc-handle.top { top: -6px; }
    .oc-handle.bottom { bottom: -6px; }
    .oc-plus { position: absolute; bottom: -14px; left: 50%; display: inline-flex; width: 28px; height: 28px; box-sizing: border-box; margin-left: -14px;
      align-items: center; justify-content: center; padding: 0; border: 1px solid #4f46e5; border-radius: 999px; background: #fff; color: #4338ca;
      box-shadow: 0 1px 2px rgb(0 0 0 / .05); cursor: crosshair; }
    .oc-plus:hover { background: #eef2ff; }
    .oc-plus:focus-visible { outline: 2px solid #6366f1; outline-offset: 2px; }

    /* The controls over the canvas (top left, bottom left) and the overview (bottom right). */
    .oc-bar { position: absolute; z-index: 4; display: flex; flex-wrap: wrap; gap: 8px; }
    .oc-bar.top { left: 15px; top: 15px; }
    .oc-bar.bottom { left: 15px; bottom: 15px; max-width: calc(100vw - 4rem); }
    .oc-ctl, .oc-btn { display: inline-flex; min-height: 40px; flex: none; box-sizing: border-box; align-items: center; justify-content: center; gap: 6px; border-radius: 6px;
      padding: 0 12px; font: inherit; font-size: 14px; line-height: 20px; font-weight: 600; cursor: pointer; box-shadow: 0 1px 2px rgb(0 0 0 / .05); }
    .oc-ctl, .oc-btn.secondary { border: 1px solid #d1d5db; background: #fff; color: #1f2937; }
    .oc-ctl:hover, .oc-btn.secondary:hover { background: #f9fafb; }
    .oc-btn.primary { border: 0; background: #4f46e5; color: #fff; }
    .oc-btn.primary:hover { background: #4338ca; }
    .oc-btn.danger { border: 0; background: #dc2626; color: #fff; }
    .oc-btn.danger:hover { background: #b91c1c; }
    .oc-btn.small { min-height: 32px; padding: 0 8px; font-size: 12px; line-height: 16px; }
    .oc-ctl:disabled, .oc-btn:disabled { cursor: not-allowed; opacity: .6; }
    .oc-btn.small:disabled { opacity: .5; }
    .oc-ctl:focus-visible, .oc-btn:focus-visible { outline: 2px solid #6366f1; outline-offset: 2px; }
    .oc-ctl svg, .oc-btn svg { width: 16px; height: 16px; flex: none; }
    .oc-minimap { position: absolute; right: 15px; bottom: 15px; z-index: 4; width: 200px; height: 150px; background: #fff; cursor: pointer; touch-action: none; }
    .oc-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
    @media (max-width: 639px) { .oc-bar.bottom .oc-ctl span { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; } }
    @media (max-width: 767px) { .oc-minimap { display: none; } }

    /* The panel of a box, the levels, or a new box: beside the canvas from 768 px; a bottom sheet on a phone. */
    .oc-sheet { position: fixed; left: 0; right: 0; bottom: 0; z-index: 60; max-height: 75svh; overflow-y: auto; box-sizing: border-box; background: #fff;
      border-top: 1px solid #d1d5db; border-radius: 16px 16px 0 0; box-shadow: 0 25px 50px -12px rgb(0 0 0 / .25); user-select: text; -webkit-user-select: text; cursor: auto; }
    @media (min-width: 768px) {
      .oc-sheet { position: absolute; left: auto; top: 0; right: 0; bottom: 0; z-index: 10; width: 380px; max-height: none; border-top: 0; border-left: 1px solid #d1d5db;
        border-radius: 0; box-shadow: none; }
    }
    .oc-sheet[hidden] { display: none; }
    .oc-ph { position: sticky; top: 0; z-index: 2; display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; padding: 12px 16px;
      border-bottom: 1px solid #e5e7eb; background: #fff; }
    .oc-ph h2 { margin: 0; font-size: 16px; line-height: 24px; font-weight: 600; color: #111827; overflow-wrap: anywhere; }
    .oc-ph p { margin: 0; font-size: 14px; line-height: 20px; color: #4b5563; }
    .oc-sec { display: grid; gap: 8px; padding: 12px 16px; border-top: 1px solid #e5e7eb; }
    .oc-ph + .oc-sec, .oc-ph + .oc-err + .oc-sec { border-top: 0; }
    .oc-sec h3 { margin: 0; font-size: 12px; line-height: 16px; font-weight: 600; letter-spacing: .025em; text-transform: uppercase; color: #6b7280; }
    .oc-err { padding: 12px 16px 0; }
    .oc-row { display: flex; gap: 8px; }
    .oc-in { display: block; width: 100%; min-width: 0; min-height: 40px; box-sizing: border-box; border: 1px solid #d1d5db; border-radius: 6px; background: #fff;
      padding: 0 12px; font: inherit; font-size: 14px; color: #111827; box-shadow: 0 1px 2px rgb(0 0 0 / .05); }
    .oc-in:focus { border-color: #6366f1; outline: none; box-shadow: 0 0 0 2px rgb(99 102 241 / .3); }
    .oc-in:disabled { background: #f9fafb; color: #4b5563; }
    .oc-hint { margin: 0; font-size: 12px; line-height: 16px; color: #6b7280; }
    .oc-label { display: grid; gap: 4px; font-size: 14px; color: #374151; }
    .oc-check { display: flex; align-items: center; gap: 8px; font-size: 14px; color: #1f2937; }
    .oc-check input { width: 16px; height: 16px; margin: 0; }
    .oc-pages { max-height: 18rem; margin: 0; padding: 0; overflow-y: auto; list-style: none; border: 1px solid #e5e7eb; border-radius: 6px; }
    .oc-pages li { border-bottom: 1px solid #f3f4f6; }
    .oc-pages li:last-child { border-bottom: 0; }
    .oc-pages label { display: flex; align-items: flex-start; gap: 8px; padding: 8px 12px; font-size: 14px; color: #111827; }
    .oc-pages input { flex: none; width: 16px; height: 16px; margin: 2px 0 0; }
    .oc-pages .none { padding: 8px 12px; color: #4b5563; }
    .oc-held { margin-left: 4px; font-size: 12px; line-height: 16px; color: #b45309; }
    .oc-nofb { margin-left: 4px; font-size: 12px; line-height: 16px; color: #6b7280; }
    .oc-warn { margin: 0; font-size: 12px; line-height: 16px; color: #92400e; }
    .oc-levels { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; }
    .oc-levels li { display: grid; gap: 6px; border: 1px solid #e5e7eb; border-radius: 6px; padding: 8px; }
    .oc-lv-name { display: flex; align-items: center; gap: 8px; }
    .oc-lv-name span { width: 20px; flex: none; font-size: 14px; color: #6b7280; }
    .oc-lv-ctl { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px 8px; padding-left: 28px; }
    .oc-lv-ctl label { display: flex; align-items: center; gap: 6px; font-size: 14px; color: #374151; }
    .oc-lv-ctl > div { display: flex; gap: 4px; }
    .oc-roles { display: grid; gap: 8px; }
    @media (min-width: 640px) { .oc-roles { grid-template-columns: 1fr 1fr; } }

    /* "Not in a box" under the canvas. */
    .oc-unplaced h2 { margin: 0 0 4px; font-size: 16px; line-height: 24px; font-weight: 600; }
    .oc-unplaced ul { display: flex; flex-wrap: wrap; gap: 8px; margin: 8px 0 0; padding: 0; list-style: none; }
    .oc-unplaced li { border: 1px solid #e5e7eb; border-radius: 6px; background: #fff; padding: 6px 12px; font-size: 14px; box-shadow: 0 1px 2px rgb(0 0 0 / .05); overflow-wrap: anywhere; }

    /* The confirmation (as the bot's ConfirmDialog): "Keep it" first. */
    .oc-dialog { position: fixed; inset: 0; z-index: 80; display: flex; align-items: center; justify-content: center; padding: 16px; background: rgb(0 0 0 / .5); }
    .oc-dialog[hidden] { display: none; }
    .oc-dialog > div { display: grid; gap: 20px; width: 100%; max-width: 32rem; box-sizing: border-box; border-radius: 12px; background: #fff; padding: 24px;
      box-shadow: 0 25px 50px -12px rgb(0 0 0 / .25); }
    .oc-dialog h2 { margin: 0; font-size: 18px; line-height: 28px; font-weight: 600; overflow-wrap: anywhere; }
    .oc-dialog p { margin: 0; font-size: 16px; line-height: 24px; color: #111827; overflow-wrap: anywhere; }
    .oc-dialog .oc-row { flex-direction: column-reverse; gap: 12px; }
    @media (min-width: 640px) { .oc-dialog .oc-row { flex-direction: row; justify-content: flex-end; } }
    /* Spec 411 amendment 3: the company's page access switch, in the Levels and roles panel (CEO and Owner). */
    .oc-access-switch { display: flex; align-items: center; gap: 8px; min-height: 36px; font-size: 14px; font-weight: 600; color: #111827; cursor: pointer; }
    .oc-access-switch input { flex: none; width: 18px; height: 18px; margin: 0; accent-color: #4f46e5; }
    .oc-access-state { margin-left: auto; border-radius: 999px; background: #f3f4f6; padding: 2px 8px; font-size: 12px; line-height: 16px; color: #374151; }
    .oc-access-state.on { background: #e0e7ff; color: #3730a3; }
  </style>

  @php
    $viewerRole = Auth::user()?->employeeProfile?->role;
  @endphp
  <div class="oc" id="oc">
    <div class="oc-intro">
      <p>Boxes from the top down. A team's pages are the pages it handles, the pages its people see, and the pages counted for its incentive. Drag a box onto another box to move it there; click a box to change it.</p>
      <nav aria-label="Users" class="oc-links">
        @if(\App\Support\AccountRoles::managesUsersList($viewerRole))<a href="{{ route('owner.users') }}">People</a>@endif
        @if(\App\Support\AccountRoles::isCeoOrOwner($viewerRole))<a href="{{ url('/roles/index') }}">Roles</a>@endif
      </nav>
    </div>

    @if($unreadable)
      <p class="oc-note err" role="alert" data-unreadable>The chart can't be read. Nothing can be changed until it is fixed.</p>
    @else
      <div id="oc-old" class="oc-note warn" role="alert" hidden></div>
      <div id="oc-conflict" class="oc-note warn" role="alert" hidden>
        <span>Someone else changed the chart. Reload.</span>
        <button type="button" class="oc-btn secondary small" id="oc-reload">Reload</button>
      </div>
      <p id="oc-error" class="oc-note err" role="alert" hidden></p>

      @if(($rights['levels'] ?? false) === true)
        {{-- Spec 411 amendment 3: "Page access follows the org chart", the company's switch. Rendered for the CEO and the
             Owner only (the server checks every change too); the Levels and roles panel shows it at its top. --}}
        <template id="oc-access-tpl">
          <div class="oc-sec" data-page-access>
            <h3>Page access</h3>
            <label class="oc-access-switch"><input type="checkbox" data-access-on> <span>Page access follows the org chart</span> <span class="oc-access-state" data-access-state>Off</span></label>
            <p class="oc-hint">When on, only the chart gives access to pages: the CEO, the Owner and people on the top level see every page, a team member sees their team's pages, a Manager sees the teams under them, and anyone not placed in a team sees no pages. When off, people not in a team see every page.</p>
            <p class="oc-note err" role="alert" data-access-error hidden></p>
          </div>
        </template>
      @endif

      <div class="oc-canvas" id="oc-canvas" data-org-canvas>
        <div class="oc-world" id="oc-world">
          <svg class="oc-lines" id="oc-lines" width="1" height="1" aria-hidden="true"></svg>
        </div>

        <div class="oc-bar top">
          <button type="button" class="oc-ctl" id="oc-add" hidden>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="M12 5v14"/></svg>
            Add a box
          </button>
          <button type="button" class="oc-ctl" id="oc-levels-open" data-levels-button>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12.83 2.18a2 2 0 0 0-1.66 0L2.6 6.08a1 1 0 0 0 0 1.83l8.58 3.91a2 2 0 0 0 1.66 0l8.58-3.9a1 1 0 0 0 0-1.83Z"/><path d="m22 17.65-9.17 4.16a2 2 0 0 1-1.66 0L2 17.65"/><path d="m22 12.65-9.17 4.16a2 2 0 0 1-1.66 0L2 12.65"/></svg>
            Levels and roles
          </button>
        </div>

        <div class="oc-bar bottom" role="toolbar" aria-label="Chart controls">
          <button type="button" class="oc-ctl" id="oc-zoom-in">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/><path d="M11 8v6"/><path d="M8 11h6"/></svg>
            <span>Zoom in</span>
          </button>
          <button type="button" class="oc-ctl" id="oc-zoom-out">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/><path d="M8 11h6"/></svg>
            <span>Zoom out</span>
          </button>
          <button type="button" class="oc-ctl" id="oc-fit">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3H5a2 2 0 0 0-2 2v3"/><path d="M21 8V5a2 2 0 0 0-2-2h-3"/><path d="M3 16v3a2 2 0 0 0 2 2h3"/><path d="M16 21h3a2 2 0 0 0 2-2v-3"/></svg>
            <span>Fit to screen</span>
          </button>
        </div>

        <canvas class="oc-minimap" id="oc-minimap" role="img" aria-label="Overview of the chart"></canvas>

        <aside class="oc-sheet" id="oc-panel" role="region" aria-label="Box details" hidden data-sheet></aside>
      </div>

      <p class="oc-muted" id="oc-empty" hidden>No boxes yet. Start with the box at the top, for example the owner's.</p>

      <section class="oc-unplaced" id="oc-unplaced" aria-labelledby="oc-unplaced-h" hidden>
        <h2 id="oc-unplaced-h">Not in a box</h2>
        <p class="oc-muted">Active people of the company who are in no box yet. Put them in a box from the box's panel.</p>
        <ul id="oc-unplaced-list"></ul>
      </section>

      <div class="oc-dialog" id="oc-dialog" role="dialog" aria-modal="true" aria-labelledby="oc-dialog-title" aria-describedby="oc-dialog-text" hidden>
        <div>
          <div style="display:grid;gap:8px;">
            <h2 id="oc-dialog-title"></h2>
            <p id="oc-dialog-text"></p>
          </div>
          <div class="oc-row">
            <button type="button" class="oc-btn secondary" id="oc-dialog-keep">Keep it</button>
            <button type="button" class="oc-btn primary" id="oc-dialog-go"></button>
          </div>
        </div>
      </div>

      @php($payload = ['chart' => $chart, 'org' => $org, 'pages' => $pages, 'people' => (object) $people, 'rights' => $rights])
      <script type="application/json" id="org-chart-data">@json($payload)</script>
      <script charset="utf-8" src="{{ asset('js/org-chart-lib.js') }}?v={{ substr(md5_file(public_path('js/org-chart-lib.js')), 0, 10) }}"></script>
      <script>
// org-chart:begin
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    // A page from before an update with a newer library (or none): nothing can be changed until it is reloaded.
    if (typeof window.OrgChartLib === 'undefined' || !window.OrgChartLib.layoutChart) {
        $('oc-old').hidden = false;
        $('oc-old').textContent = 'The chart was updated. Reload this page to continue.';
        return;
    }
    const L = window.OrgChartLib;
    const data = JSON.parse($('org-chart-data').textContent);
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const NS = 'http://www.w3.org/2000/svg';
    const cv = $('oc-canvas'), world = $('oc-world'), lines = $('oc-lines'), sheet = $('oc-panel');
    const STALE = 'Someone else changed the chart. Reload.';

    let chart = data.chart, org = data.org, pages = data.pages, people = data.people;
    const rights = data.rights;
    let places = {}, heights = {}, panel = null, busy = false;
    let view = {x: 0, y: 0, z: 1};
    const MIN_Z = 0.15, MAX_Z = 1.5, SLOP = 4;

    // ---- small builders: every text from the chart goes in as text ----
    function el(tag, attrs, children) {
        const e = document.createElement(tag);
        for (const [k, v] of Object.entries(attrs || {})) {
            if (v === null || v === undefined || v === false) continue;
            if (k === 'class') e.className = v;
            else if (k === 'text') e.textContent = v;
            else if (k.startsWith('on')) e.addEventListener(k.slice(2), v);
            else if (k === 'value') e.value = v;
            else if (k === 'checked' || k === 'disabled' || k === 'selected') e[k] = !!v;
            else e.setAttribute(k, v === true ? '' : v);
        }
        for (const c of [].concat(children || [])) if (c !== null && c !== undefined && c !== false) e.append(c);
        return e;
    }
    function svg(tag, attrs) {
        const e = document.createElementNS(NS, tag);
        for (const [k, v] of Object.entries(attrs || {})) e.setAttribute(k, v);
        return e;
    }
    const ICONS = {plus: ['M5 12h14', 'M12 5v14'], x: ['M18 6 6 18', 'm6 6 12 12']};
    function icon(name, size) {
        const s = svg('svg', {viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': '2', 'stroke-linecap': 'round',
            'stroke-linejoin': 'round', width: size || 16, height: size || 16, 'aria-hidden': 'true'});
        for (const d of ICONS[name]) s.append(svg('path', {d}));
        return s;
    }
    const button = (kind, text, onclick, attrs) => el('button', Object.assign({type: 'button', class: 'oc-btn ' + kind, onclick}, attrs || {}), text);
    const section = (title, children) => el('section', {class: 'oc-sec'}, [el('h3', {text: title}), ...children]);
    const refusal = (text) => text ? el('p', {class: 'oc-note err', role: 'alert', text}) : null;

    const boxes = () => chart.boxes;
    const byId = (id) => chart.boxes.find((b) => b.id === id) || null;
    const holder = (box) => L.holderOf(box, people);
    const who = (box) => { const h = holder(box); return h === null ? null : h.left ? null : h.name; };
    const whoText = (box) => { const h = holder(box); return h === null ? 'Vacant' : h.left ? 'Vacant (left)' : h.name; };
    const canBox = (id) => L.inScope(rights.boxes, rights.below, boxes(), id);
    const canOrg = (id) => org !== null && L.inScope(rights.org, rights.below, boxes(), id);
    const canAdd = (parent) => L.canAddUnder(rights, boxes(), parent);

    // ---- the boxes and their lines ----
    function applyView() {
        world.style.transform = `translate(${view.x}px, ${view.y}px) scale(${view.z})`;
        // The dotted ground moves and scales with the boxes (16 px apart, as the flow builder's).
        const gap = 16 * view.z, r = 0.75 * view.z;
        // Zoomed far out the dots would run into a grey mesh, so they go until the chart is larger again.
        cv.style.backgroundImage = gap < 6 ? 'none' : `radial-gradient(circle, #d1d5db ${r}px, transparent ${r + 0.5}px)`;
        cv.style.backgroundSize = `${gap}px ${gap}px`;
        cv.style.backgroundPosition = `${view.x}px ${view.y}px`;
        drawMap();
    }

    // Spec 417 amendment 1: a team's first box is drawn as the team's card (its OICs, its staff, its pages); the team's
    // other boxes are not drawn. Click it to open the team.
    function cardEl(box) {
        const card = L.teamCard(org, boxes(), box.id, who), c = card.color || L.TEAM_COLORS[0];
        const movable = canBox(box.id) && rights.boxes !== 'none';
        const node = el('div', {class: 'oc-node oc-teamcard' + (movable ? ' movable' : '') + (panel && (panel.kind === 'box' || panel.kind === 'team') && panel.id === box.id ? ' sel' : ''),
            'data-id': box.id, 'data-team-card': '', tabindex: '0', role: 'button', 'aria-label': 'Team ' + card.name + '. Press Enter to open the team.'}, [
            el('span', {class: 'oc-handle top'}),
            el('div', {class: 'oc-tc'}, [
                el('div', {class: 'oc-tc-head', text: card.name}),
                el('div', {class: 'oc-tc-body'}, [
                    el('p', {class: 'oc-tc-label', text: 'Marketing OICs'}),
                    el('p', {class: 'oc-tc-oics', text: card.text.oics}),
                    el('p', {class: 'oc-tc-label', text: 'Marketing staff'}),
                    ...card.text.staff.map((row) => el('p', {class: 'oc-tc-row', text: row})),
                    el('div', {class: 'oc-tc-pages'}, [el('p', {class: 'oc-tc-ptitle', text: card.text.pagesTitle}),
                        ...card.text.pages.map((name) => el('p', {class: 'oc-tc-page', text: name}))]),
                ]),
            ]),
        ]);
        node.setAttribute('style', 'height:' + L.cardHeight(card) + 'px;--team-line:' + c.line + ';--team-tint:' + c.tint + ';--team-text:' + c.text);
        return node;
    }

    function nodeEl(box) {
        if (org !== null && L.leadOf(org, box.id) === box.id) return cardEl(box);
        const meta = L.metaOf(org, box.id), level = L.levelName(org, meta.level), team = L.teamSummary(meta.team);
        const movable = canBox(box.id) && rights.boxes !== 'none';
        const h = holder(box);
        // Spec 417: the team's colour on every box of the team; "Make team" on a Team Leader box with no team yet.
        const color = L.teamColor(org, boxes(), L.teamOf(org, boxes(), box.id)), leader = L.isLeaderBox(org, box.id);
        const makeTeam = leader && canOrg(box.id) && L.canMakeTeam(org, boxes(), box.id);
        const card = el('div', {class: 'oc-card'}, [
            el('div', {class: 'oc-head'}, [el('p', {class: 'oc-title', text: box.title}), level ? el('span', {class: 'oc-level', 'data-level': '', text: level}) : null]),
            el('p', {class: 'oc-who' + (h === null || h.left ? ' vacant' : ''), text: whoText(box)}),
            team ? el('p', {class: 'oc-team', 'data-team': '', text: team}) : null,
            makeTeam ? el('button', {type: 'button', class: 'oc-make', 'data-make-team': box.id, onclick: () => openTeam(box.id)}, 'Make team') : null,
            leader && !team && !makeTeam && !color ? el('p', {class: 'oc-noteam', text: 'No team yet'}) : null,
        ]);
        const node = el('div', {class: 'oc-node' + (color ? ' inteam' : '') + (movable ? ' movable' : '') + (panel && (panel.kind === 'box' || panel.kind === 'team') && panel.id === box.id ? ' sel' : ''),
            'data-id': box.id, tabindex: '0', role: 'button', 'aria-label': box.title + ', ' + (who(box) || 'vacant') + '. Press Enter to open this box.'}, [
            el('span', {class: 'oc-handle top'}), card, el('span', {class: 'oc-handle bottom'}),
        ]);
        if (color) node.setAttribute('style', '--team-line:' + color.line + ';--team-tint:' + color.tint + ';--team-text:' + color.text);
        if (canAdd(box.id)) {
            const plus = el('button', {type: 'button', class: 'oc-plus', 'data-plus': box.id, 'aria-label': 'Add a box under ' + box.title,
                title: 'Add a box under this one. Or drag from here to another box to move that box under this one.'}, icon('plus'));
            node.append(plus);
        }
        return node;
    }

    function render() {
        places = L.layoutChart(L.canvasBoxes(org, boxes()), org === null ? {} : L.cardSizes(org, boxes(), who));
        world.querySelectorAll('.oc-node').forEach((n) => n.remove());
        for (const box of boxes()) {
            const p = places[box.id];
            if (!p) continue;
            const node = nodeEl(box);
            node.style.transform = `translate(${p.x}px, ${p.y}px)`;
            world.append(node);
        }
        heights = {};
        world.querySelectorAll('.oc-node').forEach((n) => { heights[n.dataset.id] = n.offsetHeight || L.NODE_H - 8; });
        drawLines();
        $('oc-add').hidden = !canAdd(null);
        $('oc-levels-open').hidden = org === null;
        $('oc-empty').hidden = boxes().length > 0;
        drawUnplaced();
        drawMap();
    }

    const at = (id) => (drag && drag.kind === 'move' && drag.moved && drag.id === id ? {x: drag.x, y: drag.y} : places[id]);
    const hOf = (id) => heights[id] || L.NODE_H - 8;
    const wOf = (id) => (places[id] && places[id].w) || L.NODE_W; // a team card is wider
    // Lines from a box's bottom to the top of each box under it (a stacked column: from its left, into each box's side),
    // with small rounded corners, as the flow builder's smooth-step lines.
    function stepPath(sx, sy, tx, ty) {
        if (Math.abs(sx - tx) < 1) return `M${sx},${sy} L${tx},${ty}`;
        const mid = (sy + ty) / 2, r = Math.min(5, Math.abs(tx - sx) / 2, Math.abs(ty - sy) / 2), dir = tx > sx ? 1 : -1;
        return `M${sx},${sy} L${sx},${mid - r} Q${sx},${mid} ${sx + dir * r},${mid} L${tx - dir * r},${mid} Q${tx},${mid} ${tx},${mid + r} L${tx},${ty}`;
    }
    function sidePath(sx, sy, tx, ty) {
        const r = Math.min(5, Math.abs(ty - sy), Math.abs(tx - sx));
        return `M${sx},${sy} L${sx},${ty - r} Q${sx},${ty} ${sx + r},${ty} L${tx},${ty}`;
    }
    function drawLines(temp) {
        lines.replaceChildren();
        for (const box of boxes()) {
            if (box.parent_id === null || !places[box.parent_id] || !places[box.id]) continue;
            const p = at(box.parent_id), c = at(box.id);
            const d = places[box.id].stacked
                ? sidePath(p.x + 20, p.y + hOf(box.parent_id), c.x, c.y + hOf(box.id) / 2)
                : stepPath(p.x + wOf(box.parent_id) / 2, p.y + hOf(box.parent_id), c.x + wOf(box.id) / 2, c.y);
            lines.append(svg('path', {d}));
        }
        if (temp) lines.append(svg('path', {d: `M${temp.a.x},${temp.a.y} L${temp.b.x},${temp.b.y}`, class: 'temp'}));
    }

    // ---- pan, zoom, drag a box onto another, draw a line from a box's "+" ----
    const clampZ = (z) => Math.min(MAX_Z, Math.max(MIN_Z, z));
    const toWorld = (cx, cy) => { const r = cv.getBoundingClientRect(); return {x: (cx - r.left - view.x) / view.z, y: (cy - r.top - view.y) / view.z}; };
    const pts = new Map();
    let drag = null;

    cv.addEventListener('pointerdown', (ev) => {
        if (ev.target.closest('.oc-bar, .oc-sheet, .oc-minimap, .oc-make')) return;
        if (ev.pointerType === 'mouse' && ev.button !== 0) return;
        cv.setPointerCapture(ev.pointerId);
        viewMove++;
        pts.set(ev.pointerId, {x: ev.clientX, y: ev.clientY});
        if (pts.size === 2) { cancelDrag(); drag = pinch(); return; }
        if (pts.size > 2 || drag) return;
        const plus = ev.target.closest('.oc-plus'), node = ev.target.closest('.oc-node');
        if (plus) {
            drag = {kind: 'line', pid: ev.pointerId, from: plus.dataset.plus, sx: ev.clientX, sy: ev.clientY, moved: false};
        } else if (node) {
            const id = node.dataset.id, w = toWorld(ev.clientX, ev.clientY), p = places[id];
            drag = {kind: 'move', pid: ev.pointerId, id, node, sx: ev.clientX, sy: ev.clientY, dx: w.x - p.x, dy: w.y - p.y, x: p.x, y: p.y, moved: false,
                movable: node.classList.contains('movable')};
        } else {
            drag = {kind: 'pan', pid: ev.pointerId, sx: ev.clientX - view.x, sy: ev.clientY - view.y, ox: ev.clientX, oy: ev.clientY, moved: false};
        }
    });
    cv.addEventListener('pointermove', (ev) => {
        if (pts.has(ev.pointerId)) pts.set(ev.pointerId, {x: ev.clientX, y: ev.clientY});
        if (!drag) return;
        if (drag.kind === 'pinch') return pinchMove();
        if (ev.pointerId !== drag.pid) return;
        if (drag.kind === 'pan') {
            if (!drag.moved && Math.hypot(ev.clientX - drag.ox, ev.clientY - drag.oy) < SLOP) return;
            drag.moved = true; cv.classList.add('moving');
            view.x = ev.clientX - drag.sx; view.y = ev.clientY - drag.sy; applyView();
        } else if (drag.kind === 'move') {
            if (!drag.movable) return;
            if (!drag.moved) {
                if (Math.hypot(ev.clientX - drag.sx, ev.clientY - drag.sy) < SLOP) return;
                drag.moved = true; cv.classList.add('moving'); drag.node.classList.add('dragging');
            }
            const w = toWorld(ev.clientX, ev.clientY);
            drag.x = w.x - drag.dx; drag.y = w.y - drag.dy;
            drag.node.style.transform = `translate(${drag.x}px, ${drag.y}px)`;
            drawLines();
        } else if (drag.kind === 'line') {
            if (!drag.moved && Math.hypot(ev.clientX - drag.sx, ev.clientY - drag.sy) < SLOP) return;
            drag.moved = true; cv.classList.add('moving');
            const p = places[drag.from];
            drawLines({a: {x: p.x + wOf(drag.from) / 2, y: p.y + hOf(drag.from)}, b: toWorld(ev.clientX, ev.clientY)});
        }
    });
    function cancelDrag() {
        const d = drag; drag = null; cv.classList.remove('moving');
        if (d && d.kind === 'move') { d.node.classList.remove('dragging'); d.node.style.transform = `translate(${places[d.id].x}px, ${places[d.id].y}px)`; }
        drawLines();
    }
    function release(ev) {
        pts.delete(ev.pointerId);
        const d = drag;
        if (!d) return;
        if (d.kind === 'pinch') {
            if (pts.size === 1) { const [[pid, q]] = pts; drag = {kind: 'pan', pid, sx: q.x - view.x, sy: q.y - view.y, ox: q.x, oy: q.y, moved: true}; }
            else if (!pts.size) { drag = null; cv.classList.remove('moving'); }
            return;
        }
        if (ev.pointerId !== d.pid) return;
        if (ev.type === 'pointercancel') return cancelDrag();
        drag = null; cv.classList.remove('moving');
        if (d.kind === 'pan') { if (!d.moved) closePanel(); return; }
        if (d.kind === 'move') {
            d.node.classList.remove('dragging');
            if (!d.moved) return openBox(d.id);
            // Dropped on another box: ask to move it there. Anywhere else, or a drop that changes nothing: back to its place.
            const rects = boxes().filter((b) => places[b.id]).map((b) => ({id: b.id, x: places[b.id].x, y: places[b.id].y, w: wOf(b.id), h: hOf(b.id)}));
            const target = L.boxAt({x: d.x + wOf(d.id) / 2, y: d.y + hOf(d.id) / 2}, rects, d.id);
            d.node.style.transform = `translate(${places[d.id].x}px, ${places[d.id].y}px)`;
            drawLines();
            if (target !== null && L.canMoveUnder(boxes(), d.id, target) && canAdd(target)) askMove(d.id, target);
            return;
        }
        if (d.kind === 'line') {
            drawLines();
            if (!d.moved) return openAdd(d.from);
            // A line from a box's "+" to another box: that box moves under this one.
            const hit = document.elementFromPoint(ev.clientX, ev.clientY), node = hit && hit.closest('.oc-node');
            const target = node ? node.dataset.id : null;
            if (target !== null && L.canMoveUnder(boxes(), target, d.from) && canBox(target) && canAdd(d.from)) askMove(target, d.from);
        }
    }
    cv.addEventListener('pointerup', release);
    cv.addEventListener('pointercancel', release);
    const two = () => { const [p, q] = [...pts.values()]; return {d: Math.hypot(p.x - q.x, p.y - q.y) || 1, x: (p.x + q.x) / 2, y: (p.y + q.y) / 2}; };
    function pinch() { const t = two(); cv.classList.add('moving'); return {kind: 'pinch', d0: t.d, z0: view.z, w: toWorld(t.x, t.y)}; }
    function pinchMove() {
        const t = two(), r = cv.getBoundingClientRect(), z = clampZ(drag.z0 * t.d / drag.d0);
        view.z = z; view.x = t.x - r.left - drag.w.x * z; view.y = t.y - r.top - drag.w.y * z; applyView();
    }
    // Spec 413b: as the bot's canvas, Zoom in, Zoom out, Fit to screen and a chosen box move the view over L.VIEW_MS
    // (none with reduced motion); the opening view, the wheel, a pinch and a pan are immediate and stop a move under way.
    const reduced = () => !!window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let viewMove = 0;
    function moveView(to) {
        const from = {x: view.x, y: view.y, z: view.z}, ms = reduced() ? 0 : L.VIEW_MS, id = ++viewMove;
        if (!ms) { view = {x: to.x, y: to.y, z: to.z}; return applyView(); }
        let start = null;
        const step = (now) => {
            if (id !== viewMove) return;
            if (start === null) start = now;
            const t = Math.min(1, (now - start) / ms);
            view = L.viewAt(from, to, cv.clientWidth, cv.clientHeight, t);
            applyView();
            if (t < 1) requestAnimationFrame(step);
        };
        requestAnimationFrame(step);
    }
    const zoomed = (mx, my, f) => { const z = clampZ(view.z * f); return {x: mx - (mx - view.x) * z / view.z, y: my - (my - view.y) * z / view.z, z}; };
    const zoomAt = (mx, my, f) => { viewMove++; view = zoomed(mx, my, f); applyView(); };
    cv.addEventListener('wheel', (ev) => {
        if (ev.target.closest('.oc-sheet')) return;
        ev.preventDefault();
        const r = cv.getBoundingClientRect(), dy = ev.deltaY * (ev.deltaMode === 1 ? 33 : ev.deltaMode === 2 ? 400 : 1);
        zoomAt(ev.clientX - r.left, ev.clientY - r.top, Math.exp(-Math.max(-100, Math.min(100, dy)) * (ev.ctrlKey ? 0.01 : 0.002)));
    }, {passive: false});
    const zoomBy = (f) => moveView(zoomed(cv.clientWidth / 2, cv.clientHeight / 2, f));
    $('oc-zoom-in').addEventListener('click', () => zoomBy(1.2));
    $('oc-zoom-out').addEventListener('click', () => zoomBy(1 / 1.2));
    function bounds() {
        const list = boxes().filter((b) => places[b.id]);
        if (!list.length) return null;
        const x0 = Math.min(...list.map((b) => places[b.id].x)), y0 = Math.min(...list.map((b) => places[b.id].y));
        const x1 = Math.max(...list.map((b) => places[b.id].x + wOf(b.id))), y1 = Math.max(...list.map((b) => places[b.id].y + hOf(b.id)));
        return {x0, y0, x1, y1};
    }
    // The whole chart in view with 15% to spare (the flow builder's fit), never above 100%.
    function fit() {
        const b = bounds(), w = cv.clientWidth, h = cv.clientHeight;
        if (!b || !w || !h) return moveView({x: 30, y: 30, z: 1});
        const bw = b.x1 - b.x0, bh = b.y1 - b.y0, z = clampZ(Math.min(1, w / (bw * 1.15), h / (bh * 1.15)));
        moveView({x: (w - bw * z) / 2 - b.x0 * z, y: (h - bh * z) / 2 - b.y0 * z, z});
    }
    $('oc-fit').addEventListener('click', fit);
    // On opening: the fit while box text stays 12 px or more on screen, else the top box centred at that zoom
    // (L.openingView; the bot's canvas opens the same way). "Fit to screen" still shows the whole chart.
    function openView() {
        const v = L.openingView(places, cv.clientWidth, cv.clientHeight);
        viewMove++;
        view = {x: v.x, y: v.y, z: clampZ(v.z)};
        applyView();
    }
    function centerOn(id) {
        const p = places[id];
        if (!p) return;
        // As the bot's: never under the zoom where box text reads at 12 px (L.focusZoom).
        const z = clampZ(L.focusZoom(view.z));
        moveView({x: cv.clientWidth / 2 - (p.x + wOf(id) / 2) * z, y: cv.clientHeight / 2 - (p.y + hOf(id) / 2) * z, z});
    }

    // With a box in focus, Enter or Space opens its panel; "+" in focus adds a box under it.
    world.addEventListener('keydown', (ev) => {
        const node = ev.target.closest && ev.target.classList.contains('oc-node') ? ev.target : null;
        if (node && (ev.key === 'Enter' || ev.key === ' ')) { ev.preventDefault(); openBox(node.dataset.id); }
    });
    world.addEventListener('click', (ev) => {
        // Keyboard "click" on "+" (a pointer click is handled on release).
        const plus = ev.target.closest('.oc-plus');
        if (plus && ev.detail === 0) openAdd(plus.dataset.plus);
    });

    // ---- the overview: the whole chart and the part in view; click or drag there to move ----
    const map = $('oc-minimap');
    let mapQueued = false, mapDrag = null;
    function drawMap() { if (mapQueued) return; mapQueued = true; requestAnimationFrame(() => { mapQueued = false; paintMap(); }); }
    function mapFrame() {
        const vw = {x: -view.x / view.z, y: -view.y / view.z, w: cv.clientWidth / view.z, h: cv.clientHeight / view.z};
        const b = bounds() || {x0: vw.x, y0: vw.y, x1: vw.x + vw.w, y1: vw.y + vw.h};
        const x0 = Math.min(b.x0, vw.x), y0 = Math.min(b.y0, vw.y), x1 = Math.max(b.x1, vw.x + vw.w), y1 = Math.max(b.y1, vw.y + vw.h);
        const mw = map.clientWidth, mh = map.clientHeight, s = Math.min(mw / (x1 - x0), mh / (y1 - y0)) * 0.9;
        return {vw, mw, mh, s, ox: (mw - (x1 - x0) * s) / 2 - x0 * s, oy: (mh - (y1 - y0) * s) / 2 - y0 * s};
    }
    function paintMap() {
        if (!map.clientWidth) return;
        const f = mapFrame(), dpr = window.devicePixelRatio || 1, g = map.getContext('2d');
        map.width = f.mw * dpr; map.height = f.mh * dpr; g.setTransform(dpr, 0, 0, dpr, 0, 0);
        g.fillStyle = '#fff'; g.fillRect(0, 0, f.mw, f.mh);
        g.fillStyle = '#c7d2fe'; g.strokeStyle = '#4f46e5'; g.lineWidth = 0.5;
        for (const b of boxes()) {
            const p = places[b.id];
            if (!p) continue;
            g.fillRect(f.ox + p.x * f.s, f.oy + p.y * f.s, Math.max(2, wOf(b.id) * f.s), Math.max(2, hOf(b.id) * f.s));
        }
        // Outside the part in view: a light veil, as the flow builder's overview.
        g.fillStyle = 'rgb(240 240 240 / .6)';
        g.beginPath(); g.rect(0, 0, f.mw, f.mh);
        g.rect(f.ox + f.vw.x * f.s, f.oy + f.vw.y * f.s, f.vw.w * f.s, f.vw.h * f.s);
        g.fill('evenodd');
    }
    const mapGo = (ev) => {
        const r = map.getBoundingClientRect(), f = mapDrag, wx = (ev.clientX - r.left - f.ox) / f.s, wy = (ev.clientY - r.top - f.oy) / f.s;
        view.x = cv.clientWidth / 2 - wx * view.z; view.y = cv.clientHeight / 2 - wy * view.z; applyView();
    };
    map.addEventListener('pointerdown', (ev) => { ev.stopPropagation(); viewMove++; map.setPointerCapture(ev.pointerId); mapDrag = mapFrame(); mapGo(ev); });
    map.addEventListener('pointermove', (ev) => { if (mapDrag) mapGo(ev); });
    map.addEventListener('pointerup', () => { mapDrag = null; });
    map.addEventListener('pointercancel', () => { mapDrag = null; });
    window.addEventListener('resize', drawMap);

    // ---- "Not in a box" ----
    function drawUnplaced() {
        const list = L.unplaced(people, boxes());
        $('oc-unplaced').hidden = list.length === 0 || boxes().length === 0;
        $('oc-unplaced-list').replaceChildren(...list.map((p) => el('li', {text: p.name})));
    }

    // ---- writes: one at a time; the server's answer replaces the chart, its refusal is shown as it said it ----
    let lastFocus = null;
    function showError(text) {
        // A refusal after a confirmation: the confirmation closes, so the sentence is seen.
        if (text && !$('oc-dialog').hidden) { $('oc-dialog').hidden = true; confirmGo = null; }
        const where = panel && sheet.querySelector('[data-panel-error]');
        if (where) { where.replaceChildren(...(text ? [refusal(text)] : [])); where.hidden = !text; }
        else { $('oc-error').textContent = text || ''; $('oc-error').hidden = !text; }
    }
    async function send(method, url, body, opts) {
        opts = opts || {};
        if (busy) return;
        busy = true;
        const btn = opts.button, label = btn ? btn.textContent : '';
        if (btn) { btn.disabled = true; btn.textContent = opts.busyText || 'Saving…'; }
        showError('');
        $('oc-error').hidden = true;
        try {
            const r = await fetch(url, {
                method,
                headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest'},
                body: JSON.stringify(Object.assign({}, body, {version: chart.version})),
            });
            const j = await r.json().catch(() => ({}));
            if (r.status === 409) {
                // Stale: nothing typed is cleared; the person reloads when ready.
                $('oc-conflict').hidden = false;
                showError(j.message || STALE);
                return;
            }
            if (r.status === 422 && j.error === 'pages_held' && opts.onHeld) return opts.onHeld(j.message || '');
            if (!r.ok) return showError(j.message || ('The change was not saved (HTTP ' + r.status + ').'));
            chart = j.chart;
            if (j.org) { org = j.org; pages = L.withHolders(pages, org); }
            render();
            if (opts.done) opts.done(); else reopen();
        } catch (e) {
            showError('The change was not saved. Check the connection and try again.');
        } finally {
            busy = false;
            if (btn && btn.isConnected) { btn.disabled = false; btn.textContent = label; }
        }
    }

    // ---- spec 411 amendment 3: the page access switch (a company setting, not part of the chart: no version) ----
    // Its template is on the page for the CEO and the Owner only; the Levels and roles panel shows it at its top.
    function accessSection() {
        const tpl = $('oc-access-tpl');
        if (!tpl || org === null) return null;
        const node = document.importNode(tpl.content, true).firstElementChild;
        const box = node.querySelector('[data-access-on]'), state = node.querySelector('[data-access-state]'), err = node.querySelector('[data-access-error]');
        const show = (on) => { box.checked = on === true; state.textContent = on === true ? 'On' : 'Off'; state.classList.toggle('on', on === true); };
        show(org.page_access_by_chart);
        box.addEventListener('change', async () => {
            const want = box.checked;
            box.disabled = true;
            err.hidden = true;
            try {
                const r = await fetch('/org-chart/page-access', {
                    method: 'PUT',
                    headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest'},
                    body: JSON.stringify({on: want}),
                });
                const j = await r.json().catch(() => ({}));
                if (!r.ok) {
                    show(org.page_access_by_chart);
                    err.textContent = j.message || ('The change was not saved (HTTP ' + r.status + ').');
                    err.hidden = false;
                    return;
                }
                org.page_access_by_chart = j.page_access_by_chart;
                show(j.page_access_by_chart);
            } catch (e) {
                show(org.page_access_by_chart);
                err.textContent = 'The change was not saved. Check the connection and try again.';
                err.hidden = false;
            } finally {
                box.disabled = false;
            }
        });

        return node;
    }
    // ---- the confirmation ----
    let confirmGo = null;
    function ask(title, text, go, label, tone) {
        lastFocus = document.activeElement;
        $('oc-dialog-title').textContent = title;
        $('oc-dialog-text').textContent = text;
        $('oc-dialog-go').textContent = label;
        $('oc-dialog-go').className = 'oc-btn ' + (tone || 'danger');
        confirmGo = go;
        $('oc-dialog').hidden = false;
        $('oc-dialog-keep').focus();
    }
    function closeDialog() {
        if (busy) return;
        $('oc-dialog').hidden = true; confirmGo = null;
        if (lastFocus && lastFocus.isConnected) lastFocus.focus();
    }
    $('oc-dialog-keep').addEventListener('click', closeDialog);
    $('oc-dialog').addEventListener('click', (ev) => { if (ev.target === $('oc-dialog')) closeDialog(); });
    $('oc-dialog-go').addEventListener('click', () => { if (confirmGo) confirmGo($('oc-dialog-go')); });
    const done = (then) => () => { $('oc-dialog').hidden = true; confirmGo = null; if (then) then(); else reopen(); };

    function askMove(id, parent) {
        const box = byId(id), target = parent === null ? null : byId(parent);
        ask('Move ' + (box ? box.title : 'the box') + ' under ' + (target ? target.title : 'the company (top)') + '?',
            ['The box and every box under it move together. Who sees which pages follows the new place.', L.moveTeamNote(org, boxes(), id, parent)].filter(Boolean).join(' '),
            (b) => send('PATCH', '/org-chart/boxes/' + id, {parent_id: parent}, {button: b, busyText: 'Moving...', done: done(),
                onHeld: null}), 'Move the box', 'primary');
    }

    // ---- the panel: a box, the levels and roles, or a new box ----
    function header(title, sub, closeLabel) {
        return el('div', {class: 'oc-ph'}, [
            el('div', {style: 'min-width:0'}, [el('h2', {text: title}), sub ? el('p', {text: sub}) : null]),
            el('button', {type: 'button', class: 'oc-btn secondary', 'aria-label': closeLabel, onclick: closePanel}, icon('x')),
        ]);
    }
    const errorSlot = () => el('div', {class: 'oc-err', 'data-panel-error': '', hidden: true});
    function showPanel(kind, content) {
        sheet.replaceChildren(...content);
        sheet.hidden = false;
        sheet.setAttribute('aria-label', kind === 'levels' ? 'Levels and roles' : kind === 'add' ? 'Add a box' : kind === 'team' ? 'Team' : 'Box details');
        sheet.scrollTop = 0;
    }
    function closePanel() {
        const was = panel;
        panel = null;
        sheet.hidden = true;
        sheet.replaceChildren();
        if (was && (was.kind === 'box' || was.kind === 'team')) world.querySelectorAll('.oc-node.sel').forEach((n) => n.classList.remove('sel'));
        if (history.replaceState && location.hash) history.replaceState(null, '', location.pathname + location.search);
    }
    function reopen() {
        if (!panel) return;
        if (panel.kind === 'box') return byId(panel.id) ? openBox(panel.id, true) : closePanel();
        if (panel.kind === 'team') return byId(panel.id) ? openBox(panel.id, true) : closePanel(); // saved: back to the box
        if (panel.kind === 'levels') return openLevels();
        closePanel();
    }
    function select(id) {
        world.querySelectorAll('.oc-node').forEach((n) => n.classList.toggle('sel', n.dataset.id === id));
    }

    function openBox(id, keepView) {
        const box = byId(id);
        if (!box) return;
        if (org !== null && L.leadOf(org, id) !== null) return openTeam(L.leadOf(org, id), keepView); // a team card
        panel = {kind: 'box', id};
        select(id);
        if (!keepView) centerOn(id);
        const meta = L.metaOf(org, id), h = holder(box), mine = canBox(id), organize = canOrg(id);
        const parts = [header(box.title, [L.levelName(org, meta.level), h === null ? 'Vacant' : h.left ? 'Vacant (left)' : h.name].filter(Boolean).join(' · '), 'Close the box panel'), errorSlot()];

        // Title.
        const title = el('input', {class: 'oc-in', 'aria-label': 'Title', value: box.title, maxlength: '80', disabled: !mine});
        const rename = mine ? button('secondary', 'Rename', () => send('PATCH', '/org-chart/boxes/' + id, {title: title.value}, {button: rename}), {disabled: true}) : null;
        title.addEventListener('input', () => { if (rename) rename.disabled = title.value.trim() === '' || title.value.trim() === box.title; });
        parts.push(section('Title', [el('div', {class: 'oc-row'}, [title, rename])]));

        // Under (also by dragging the box onto another).
        const choices = L.parentChoices(boxes(), id, people).filter((c) => c.id === box.parent_id || (L.canMoveUnder(boxes(), id, c.id) && canAdd(c.id)));
        const under = el('select', {class: 'oc-in', 'aria-label': 'Under', disabled: !mine},
            choices.map((c) => el('option', {value: c.id === null ? '' : c.id, text: c.label, selected: c.id === box.parent_id})));
        const moveBtn = mine ? button('secondary', 'Move under', () => askMove(id, under.value === '' ? null : under.value), {disabled: true}) : null;
        under.addEventListener('change', () => { if (moveBtn) moveBtn.disabled = under.value === (box.parent_id || ''); });
        parts.push(section('Under', [el('div', {class: 'oc-row'}, [under, moveBtn]), mine ? el('p', {class: 'oc-hint', text: 'Or drag the box onto another box on the chart.'}) : null]));

        // Level.
        if (org !== null) {
            const levels = organize ? L.levelChoices(org, rights) : org.levels;
            const opts = [el('option', {value: '', text: 'No level'}), ...levels.map((l) => el('option', {value: l.id, text: l.name, selected: l.id === meta.level}))];
            if (meta.level && !levels.some((l) => l.id === meta.level)) opts.push(el('option', {value: meta.level, text: L.levelName(org, meta.level) || meta.level, selected: true}));
            const level = el('select', {class: 'oc-in', 'aria-label': 'Level', disabled: !organize}, opts);
            const setLevel = organize ? button('secondary', 'Set level', () => send('PATCH', '/org-chart/boxes/' + id, {level: level.value === '' ? null : level.value}, {button: setLevel}), {disabled: true}) : null;
            level.addEventListener('change', () => { if (setLevel) setLevel.disabled = level.value === (meta.level || ''); });
            parts.push(section('Level', [el('div', {class: 'oc-row'}, [level, setLevel])]));
        }

        // Person: fill a vacant box (or one whose person left), move the person to another vacant box, empty the box.
        const person = [el('p', {style: 'margin:0;font-size:14px;color:#111827'}, h === null ? el('span', {style: 'color:#6b7280;font-style:italic', text: 'Vacant'})
            : h.left ? [el('span', {style: 'color:#6b7280;font-style:italic', text: 'Vacant'}), el('span', {style: 'color:#6b7280', text: ' (left the company)'})]
            : h.name)];
        if (mine && (h === null || h.left)) {
            const pick = el('select', {class: 'oc-in', 'aria-label': 'Person to put in'},
                [el('option', {value: '', text: 'Choose a person'}), ...L.unplaced(people, boxes()).map((p) => el('option', {value: String(p.id), text: p.name}))]);
            const fill = button('primary', 'Fill', () => send('PATCH', '/org-chart/boxes/' + id, {user_id: Number(pick.value)}, {button: fill}), {disabled: true});
            pick.addEventListener('change', () => { fill.disabled = pick.value === ''; });
            person.push(el('div', {class: 'oc-row'}, [pick, fill]));
        }
        if (mine && h !== null) {
            const rows = [];
            if (!h.left) {
                const vacant = boxes().filter((o) => o.id !== id && (o.user_id === null || holder(o).left) && canBox(o.id));
                const to = el('select', {class: 'oc-in', 'aria-label': 'Move this person to'},
                    [el('option', {value: '', text: 'Move this person to…'}), ...vacant.map((o) => el('option', {value: o.id, text: o.title}))]);
                const move = button('secondary', 'Move person', () => send('POST', '/org-chart/moves', {user_id: box.user_id, box_id: to.value}, {button: move, busyText: 'Moving…'}), {disabled: true});
                to.addEventListener('change', () => { move.disabled = to.value === ''; });
                rows.push(el('div', {class: 'oc-row'}, [to, move]));
            }
            rows.push(el('div', {}, button('secondary', 'Empty the box', () => ask('Take ' + (h.left ? 'them' : h.name) + ' out of ' + box.title + '?',
                'The box stays, vacant. They stop seeing the pages of the boxes below.',
                (b) => send('PATCH', '/org-chart/boxes/' + id, {user_id: null}, {button: b, busyText: 'Emptying...', done: done()}), 'Empty the box'))));
            person.push(el('div', {style: 'display:grid;gap:8px'}, rows));
        }
        parts.push(section('Person', person));

        // Spec 417 amendment 1: the team this box is in, or Make team: on an old Team Leader box, the box itself becomes the
        // team's card; on any other box, a new team under it.
        if (org !== null) {
            const inTeam = L.teamOf(org, boxes(), id), rows = [];
            if (inTeam !== null) {
                rows.push(el('p', {style: 'margin:0;font-size:14px;color:#111827'}, ['In the team ', el('span', {style: 'font-weight:600',
                    text: (L.teamList(org, boxes()).find((t) => t.box_id === inTeam) || {name: ''}).name}), '.']));
            } else if (organize && L.isLeaderBox(org, id) && L.canMakeTeam(org, boxes(), id)) {
                rows.push(el('p', {style: 'margin:0;font-size:14px;color:#374151', text: 'Make this box a team: its person is the Marketing OIC, the people in the boxes under it the marketing staff.'}),
                    el('div', {}, button('primary', 'Make team', () => openTeam(id, false, 'here'), {'data-make-team': id})));
            } else if (organize) {
                rows.push(el('p', {style: 'margin:0;font-size:14px;color:#374151', text: 'A new team under this box: its name, Marketing OICs, staff and pages.'}),
                    el('div', {}, button('primary', 'Make team', () => openTeam(id, false, 'under'), {'data-make-team': id})));
            }
            if (rows.length) parts.push(section('Team', rows));
        }

        // A box under this one.
        if (canAdd(id)) {
            let key = L.newAddKey((a) => crypto.getRandomValues(a));
            const child = el('input', {class: 'oc-in', 'aria-label': 'New box title', placeholder: 'New box title', maxlength: '80'});
            const add = button('primary', 'Add box', () => send('POST', '/org-chart/boxes', {title: child.value, parent_id: id, add_key: key},
                {button: add, busyText: 'Adding…', done: () => { key = L.newAddKey((a) => crypto.getRandomValues(a)); openBox(id, true); }}), {disabled: true});
            child.addEventListener('input', () => { add.disabled = child.value.trim() === ''; });
            parts.push(section('Add a box under this one', [el('div', {class: 'oc-row'}, [child, add])]));
        }

        if (mine) {
            parts.push(section('Remove', [el('div', {}, button('danger', 'Remove the box', () => ask('Remove the box ' + box.title + '?',
                'The box goes from the chart. Nobody loses their own pages.',
                (b) => send('DELETE', '/org-chart/boxes/' + id, {}, {button: b, busyText: 'Removing...', done: done(closePanel)}), 'Remove the box')))]));
        }
        showPanel('box', parts);
    }

    // Spec 417: Make team on a Team Leader box, one form and one save: the team's name and pages, or "Join an existing
    // team"; the boxes under it are its members; the commission rule shows read-only (it is off). On a box with a team:
    // the team's form (a joined box changes the team it joined), Save team and Remove team.
    // Spec 417 amendment 1: the team's one form ("Make team" / "Edit team"): its name and pages, its Marketing OICs (1 or
    // 2 people), its marketing staff (up to 6 people) and the commission rule, read-only (it is off). One save draws the
    // card. `id`: the team's first box; with `mode` 'under' a new team under box `id`, with 'here' box `id` becomes the team.
    function openTeam(id, keepView, mode) {
        const box = byId(id);
        if (!box || org === null) return;
        const lead = L.leadOf(org, id);
        panel = {kind: 'team', id};
        select(id);
        if (!keepView && lead !== null) centerOn(id);
        const card = lead === null ? null : L.teamCard(org, boxes(), lead, who);
        const team = lead === null ? null : L.metaOf(org, lead).team;
        const editable = lead !== null ? canOrg(lead) : canOrg(id);
        const form = teamEditor(box, lead === null ? (mode === 'here' ? id : null) : lead, team, editable);
        const offered = L.rosterPeople(org, boxes(), people, lead !== null ? lead : mode === 'here' ? id : null);
        const label = (p) => p.name + (p.where ? ' (' + p.where + ')' : '');
        const below = mode === 'here' ? [...L.descendantsOf(boxes(), id)].map((b) => byId(b).user_id).filter((u) => u !== null && people[String(u)] !== undefined) : [];
        const startOics = card ? card.oics.map((p) => p.user_id) : mode === 'here' && box.user_id !== null ? [box.user_id] : [];
        const staff = new Set(card ? card.staff.map((p) => p.user_id) : below);
        const oicSelect = (aria, value, optional) => el('select', {class: 'oc-in', 'aria-label': aria, 'data-oic': '', disabled: !editable},
            [el('option', {value: '', text: optional ? 'No second OIC' : 'Choose a person'}),
                ...offered.map((p) => el('option', {value: String(p.id), text: label(p), selected: p.id === value}))]);
        const oic1 = oicSelect('Marketing OIC', startOics[0], false), oic2 = oicSelect('Second Marketing OIC', startOics[1], true);
        const oics = () => [oic1.value, oic2.value].filter((v) => v !== '').map(Number);
        const query = el('input', {type: 'search', class: 'oc-in', placeholder: 'Search people', 'aria-label': 'Search people'});
        const staffCount = el('span', {style: 'font-size:14px;color:#4b5563', 'aria-live': 'polite'});
        const staffList = el('ul', {class: 'oc-pages', 'aria-label': 'Marketing staff', 'data-staff-list': ''});
        const problem = el('p', {class: 'oc-warn', role: 'status'});
        const commission = el('ul', {class: 'oc-lines-list', 'data-commission': ''});
        const save = editable ? button('primary', team ? 'Save team' : 'Make team', () => saveTeam(box, L.rosterBody(form.name(), form.all(), form.picked(), oics(), [...staff], mode === 'under'), false, save, form.name())) : null;
        const remove = editable && team ? button('danger', 'Remove team', () => askRemoveTeam(lead)) : null;
        function drawStaff() {
            const q = query.value.trim().toLowerCase(), taken = new Set(oics());
            const rows = offered.filter((p) => !taken.has(p.id) && (q === '' || p.name.toLowerCase().includes(q)));
            staffCount.textContent = staff.size + ' of ' + L.MAX_STAFF + ' chosen';
            staffList.replaceChildren(...rows.map((p) => {
                const cb = el('input', {type: 'checkbox', checked: staff.has(p.id), disabled: !editable || (!staff.has(p.id) && staff.size >= L.MAX_STAFF)});
                cb.addEventListener('change', () => { if (cb.checked) staff.add(p.id); else staff.delete(p.id); draw(); });
                return el('li', {}, el('label', {}, [cb, el('span', {style: 'min-width:0;overflow-wrap:anywhere'}, [p.name, p.where ? el('span', {class: 'oc-held', text: p.where}) : null])]));
            }));
            if (!rows.length) staffList.append(el('li', {class: 'none', text: q ? 'No one matches.' : 'No people.'}));
        }
        function draw() {
            for (const id of oics()) staff.delete(id);
            drawStaff();
            commission.replaceChildren(...L.commissionLines(card && card.commission ? card.commission.rules : null, Math.max(1, oics().length)).map((line) => el('li', {text: line})));
            const why = L.rosterProblem(form.name(), oics(), [...staff]);
            problem.textContent = why === null ? '' : why;
            problem.hidden = why === null;
            if (save) save.disabled = why !== null;
        }
        form.onchange = draw;
        oic1.addEventListener('change', draw);
        oic2.addEventListener('change', draw);
        query.addEventListener('input', drawStaff);
        const sub = team ? 'Team ' + team.name : mode === 'under' ? 'Under ' + box.title : 'On ' + box.title;
        const parts = [el('div', {class: 'oc-ph'}, [
            el('div', {style: 'min-width:0'}, [el('h2', {text: team ? 'Edit team' : 'Make team'}), el('p', {text: sub})]),
            el('button', {type: 'button', class: 'oc-btn secondary', 'aria-label': 'Close the team form', onclick: closePanel}, icon('x')),
        ]), errorSlot()];
        parts.push(section('Team name and Facebook Pages', [form.node, el('p', {class: 'oc-hint', text: "The pages belong to the team: changing its people keeps them."})]),
            section('Marketing OICs', [oic1, oic2, el('p', {class: 'oc-hint', text: '1 or 2. Two OICs lead the same staff and share the same pages.'})]),
            section('Marketing staff', [el('div', {style: 'display:flex;flex-wrap:wrap;align-items:center;gap:8px'}, [query, staffCount]), staffList,
                el('p', {class: 'oc-hint', text: 'Up to 6. Someone taken out of the team is back in "Not in a box".'})]),
            section('Commission (off)', [commission, el('p', {class: 'oc-hint', text: 'Kept with the team for later. Nothing is computed or paid.'})]),
            el('div', {class: 'oc-foot'}, [problem, editable ? el('div', {style: 'display:flex;flex-wrap:wrap;gap:8px'}, [save, remove]) : null]));
        draw();
        showPanel('team', parts);
    }

    function askRemoveTeam(lead) {
        const entry = L.teamList(org, boxes()).find((t) => t.box_id === lead) || {name: ''};
        ask('Remove the team ' + entry.name + '?',
            "Its card goes from the chart and its people are back in \"Not in a box\". Its pages are in no team until another team takes them; the team's commission rule goes with it.",
            (b) => send('PATCH', '/org-chart/boxes/' + lead, {team: null, release: true}, {button: b, busyText: 'Removing...', done: done(closePanel)}), 'Remove team');
    }

    // The team pages picker: every page of the company (spec 411: with and without a Facebook id), who holds each,
    // search, select or clear the pages shown; "All pages" only for the top level and the Owner. `holderId`: the team's
    // first box (a page it holds is not "in another team"). Answer {node, body(), valid(), onchange}.
    function teamEditor(box, holderId, team, editable) {
        const api = {node: null, body: null, valid: null, onchange: null};
        const names = L.teamNames(org);
        const picked = L.teamKeys(team, pages);
        const name = el('input', {class: 'oc-in', value: team ? team.name : '', maxlength: '80', disabled: !editable});
        const all = el('input', {type: 'checkbox', checked: !!team && team.pages === 'all', disabled: !editable || rights.org !== 'all'});
        const query = el('input', {type: 'search', class: 'oc-in', placeholder: 'Search pages', 'aria-label': 'Search pages', style: 'flex:1;min-width:10rem'});
        const count = el('span', {style: 'font-size:14px;color:#4b5563', 'aria-live': 'polite'});
        const list = el('ul', {class: 'oc-pages', 'aria-label': 'Pages of the company', 'data-page-list': ''});
        const moving = el('p', {class: 'oc-warn'});
        const shown = () => L.pageRows(pages, query.value, holderId, picked, names);
        const pickBlock = el('div', {style: 'display:grid;gap:8px'}, [
            el('div', {style: 'display:flex;flex-wrap:wrap;align-items:center;gap:8px'}, [query, count]),
            editable ? el('div', {style: 'display:flex;flex-wrap:wrap;gap:8px'}, [
                button('secondary', 'Select shown', () => { shown().forEach((r) => picked.add(r.page.key)); draw(); }),
                button('secondary', 'Clear shown', () => { shown().forEach((r) => picked.delete(r.page.key)); draw(); }),
            ]) : null,
            list, moving,
        ]);
        function draw() {
            const rows = shown();
            count.textContent = picked.size + ' selected of ' + pages.length;
            list.replaceChildren(...rows.map((row) => {
                const cb = el('input', {type: 'checkbox', checked: row.selected, disabled: !editable});
                cb.addEventListener('change', () => { if (cb.checked) picked.add(row.page.key); else picked.delete(row.page.key); draw(); });
                return el('li', {}, el('label', {}, [cb, el('span', {style: 'min-width:0;overflow-wrap:anywhere'}, [
                    row.page.name,
                    row.heldBy !== null ? el('span', {class: 'oc-held', text: 'in team ' + row.heldBy}) : null,
                    row.page.facebook_page_id === null ? el('span', {class: 'oc-nofb', text: 'no Facebook id'}) : null,
                ])]));
            }));
            if (!rows.length) list.append(el('li', {class: 'none', text: query.value.trim() ? 'No page matches.' : 'No pages.'}));
            const held = L.heldElsewhere(pages, picked, holderId).length;
            moving.textContent = held === 0 ? '' : (held === 1 ? '1 page is' : held + ' pages are') + ' in another team: saving asks to move ' + (held === 1 ? 'it.' : 'them.');
            moving.hidden = held === 0;
            pickBlock.hidden = all.checked;
            if (api.onchange) api.onchange();
        }
        query.addEventListener('input', draw);
        name.addEventListener('input', draw);
        all.addEventListener('change', draw);
        draw();
        api.node = el('div', {style: 'display:grid;gap:12px', 'data-team-editor': ''}, [
            el('label', {class: 'oc-label'}, ['Team name', name]),
            el('label', {class: 'oc-check'}, [all, 'All pages (includes pages added later)']),
            pickBlock,
        ]);
        api.body = () => L.teamBody(name.value, all.checked, picked);
        api.valid = () => name.value.trim() !== '';
        api.name = () => name.value;
        api.all = () => all.checked;
        api.picked = () => picked;
        return api;
    }
    // Pages another team holds come back as pages_held: the server's sentence, then "Move them" sends confirm_move. Saved:
    // the team's card is opened again (a new team: found by its name under the box).
    function saveTeam(box, body, confirm, btn, name) {
        const after = () => {
            const team = L.teamList(org, boxes()).find((t) => t.box_id === box.id || (t.name === String(name || '').trim() && (byId(t.box_id) || {}).parent_id === box.id));
            return team ? openTeam(team.box_id, true) : closePanel();
        };
        send('PATCH', '/org-chart/boxes/' + box.id, Object.assign({team: body}, confirm ? {confirm_move: true} : {}), {
            button: btn,
            done: confirm ? done(after) : after,
            onHeld: (message) => ask('Move the pages to this team?', message, (b) => saveTeam(box, body, true, b, name), 'Move them', 'primary'),
        });
    }

    // The levels (highest first) and the role map; read-only for anyone but the CEO and the Owner.
    function openLevels() {
        if (org === null) return;
        panel = {kind: 'levels'};
        select(null);
        const editable = rights.levels, used = L.usedLevels(org);
        let rows = L.levelRows(org);
        const roles = Object.assign({}, org.roles);
        const list = el('ol', {class: 'oc-levels'});
        const saveLevels = editable ? button('primary', 'Save levels', () => send('PUT', '/org-chart/levels', {levels: L.levelsBody(rows)}, {button: saveLevels})) : null;
        function draw() {
            list.replaceChildren(...rows.map((row, i) => {
                const name = el('input', {class: 'oc-in', 'aria-label': 'Level ' + (i + 1) + ' name', value: row.name, maxlength: '40', disabled: !editable});
                name.addEventListener('input', () => { row.name = name.value; if (saveLevels) saveLevels.disabled = rows.some((r) => r.name.trim() === ''); });
                const radio = el('input', {type: 'radio', name: 'oc-team-level', checked: row.team, disabled: !editable || i === 0});
                radio.addEventListener('change', () => { rows = rows.map((r, j) => Object.assign({}, r, {team: j === i})); draw(); });
                const small = (text, label, off, go, title) => button('secondary small', text, go, {'aria-label': label, disabled: off, title});
                return el('li', {'data-level-row': ''}, [
                    el('div', {class: 'oc-lv-name'}, [el('span', {text: String(i + 1)}), name]),
                    el('div', {class: 'oc-lv-ctl'}, [
                        el('label', {}, [radio, 'Team level']),
                        editable ? el('div', {}, [
                            small('Up', 'Move level ' + (i + 1) + ' up', i === 0, () => { rows = L.moveRow(rows, i, -1); draw(); }),
                            small('Down', 'Move level ' + (i + 1) + ' down', i === rows.length - 1, () => { rows = L.moveRow(rows, i, 1); draw(); }),
                            small('Remove', 'Remove level ' + (i + 1), row.team || (row.id !== null && used.has(row.id)), () => { rows = rows.filter((_, j) => j !== i); draw(); },
                                row.id !== null && used.has(row.id) ? 'A box or a role has this level' : null),
                        ]) : null,
                    ]),
                ]);
            }));
            if (saveLevels) saveLevels.disabled = rows.some((r) => r.name.trim() === '');
        }
        draw();
        const levelParts = [list];
        if (editable) {
            const added = el('input', {class: 'oc-in', placeholder: 'New level name', 'aria-label': 'New level name', maxlength: '40'});
            const addBtn = button('secondary', 'Add level', () => { rows = [...rows, {id: null, name: added.value.trim(), team: false}]; added.value = ''; addBtn.disabled = true; draw(); }, {disabled: true});
            added.addEventListener('input', () => { addBtn.disabled = added.value.trim() === ''; });
            levelParts.push(el('div', {class: 'oc-row'}, [added, addBtn]), el('div', {}, saveLevels));
        }
        // The role map offers the levels as saved: a level added here has no id until "Save levels".
        const roleParts = [el('p', {class: 'oc-hint', text: 'A role with no level keeps seeing every page. The Owner sits above every level.'}),
            el('div', {class: 'oc-roles'}, Object.keys(roles).map((role) => {
                const pick = el('select', {class: 'oc-in', disabled: !editable},
                    [el('option', {value: '', text: 'No level'}), ...org.levels.map((l) => el('option', {value: l.id, text: l.name, selected: l.id === roles[role]}))]);
                pick.addEventListener('change', () => { roles[role] = pick.value === '' ? null : pick.value; });
                return el('label', {class: 'oc-label'}, [role, pick]);
            }))];
        if (editable) {
            const saveRoles = button('primary', 'Save roles', () => send('PUT', '/org-chart/roles', {roles}, {button: saveRoles}));
            roleParts.push(el('div', {}, saveRoles));
        }
        const parts = [header('Levels and roles', 'Highest first. The top level sees every page; levels between it and the team level are managers.', 'Close levels and roles'),
            errorSlot(), section('Levels', levelParts), section('Roles and levels', roleParts)];
        const access = editable ? accessSection() : null;
        if (access) parts.splice(2, 0, access);
        if (!editable) parts.push(el('p', {style: 'margin:0;padding:12px 16px;border-top:1px solid #e5e7eb;font-size:14px;color:#4b5563', text: 'Only the CEO and the Owner change levels and roles.'}));
        showPanel('levels', parts);
    }

    // A new box: at the top ("Add a box") or under a box ("+").
    function openAdd(parent) {
        panel = {kind: 'add', parent};
        select(null);
        let key = L.newAddKey((a) => crypto.getRandomValues(a));
        const under = parent === null ? null : byId(parent);
        const title = el('input', {class: 'oc-in', 'aria-label': 'New box title', placeholder: 'For example: Sales Lead, or Team 2', maxlength: '80'});
        const add = button('primary', 'Add box', () => send('POST', '/org-chart/boxes', {title: title.value, parent_id: parent, add_key: key},
            {button: add, busyText: 'Adding…', done: () => { key = L.newAddKey((a) => crypto.getRandomValues(a)); if (parent) openBox(parent, true); else closePanel(); }}), {disabled: true});
        title.addEventListener('input', () => { add.disabled = title.value.trim() === ''; });
        title.addEventListener('keydown', (ev) => { if (ev.key === 'Enter' && !add.disabled) add.click(); });
        showPanel('add', [header('Add a box', 'Under ' + (under ? under.title : 'the company (top)'), 'Close'), errorSlot(),
            section('Title', [title, el('div', {}, add)])]);
        title.focus();
    }

    $('oc-add').addEventListener('click', () => openAdd(null));
    $('oc-levels-open').addEventListener('click', openLevels);
    $('oc-reload').addEventListener('click', () => location.reload());
    document.addEventListener('keydown', (ev) => {
        if (ev.key !== 'Escape') return;
        if (!$('oc-dialog').hidden) closeDialog();
        else if (panel) closePanel();
    });

    render();
    openView();
    // Spec 413b: until the view is moved, the opening view follows the canvas's size (as the bot's, measured first).
    let opened = viewMove;
    if (window.ResizeObserver) new ResizeObserver(() => { if (viewMove === opened) { openView(); opened = viewMove; } else if (!panel) drawMap(); }).observe(cv);
    // Spec 391: /org-chart#box-<id> (from the accounts screen) opens that box.
    const asked = (location.hash.match(/^#box-([0-9a-f]{12})$/) || [])[1];
    if (asked && byId(asked)) openBox(asked);
    window.addEventListener('resize', () => { if (!panel) drawMap(); });
})();
// org-chart:end
      </script>
    @endif
  </div>
</x-layout>
