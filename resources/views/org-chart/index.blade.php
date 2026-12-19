<x-layout>
  <x-slot name="title">Org Chart</x-slot>
  <x-slot name="heading">Org Chart</x-slot>

  {{--
    Spec 413: the org chart as boxes on a canvas, the same screen as the bot's (its org-canvas, box-panel, team-editor,
    levels-panel and history-panel), built the way this site's flow editor is (chatbot/editor.blade.php: plain script,
    SVG lines, pan, zoom, minimap). Every change is one call to this page's routes, which write through the same
    OrgChartStore and ChartEditor as the identity API; the answer (or its refusal) is shown as the server gave it.
    Spec 419 (the bot's 108): full width, the canvas fills the screen and the panel lies over it; one Save in the box
    panel; Make team with the Team Leader and pages only (members are the boxes under it); lines that can be deleted;
    "Not connected" boxes; "Sees all pages" per role; the History. Names, titles and page names are set as text only.
  --}}
  <style>
    .oc { display: grid; gap: 12px; min-width: 0; color: #111827; font-size: 14px; line-height: 20px; }
    .oc [hidden] { display: none !important; }
    .oc-intro { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 4px 16px; }
    .oc-intro p { min-width: 0; margin: 0; font-size: 14px; line-height: 20px; color: #4b5563; }
    .oc-links { display: flex; gap: 12px; font-size: 14px; font-weight: 600; }
    .oc-links a { color: #4338ca; text-decoration: none; }
    .oc-links a:hover { text-decoration: underline; }
    .oc-note { margin: 0; border-radius: 6px; padding: 8px 12px; font-size: 14px; line-height: 20px; }
    .oc-note.err { border: 1px solid #fecaca; background: #fef2f2; color: #991b1b; }
    .oc-note.warn { border: 1px solid #fcd34d; background: #fffbeb; color: #78350f; display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
    .oc-muted { margin: 0; font-size: 14px; color: #4b5563; }

    /* The canvas (the flow builder's look): grey dotted ground, the boxes and their lines move together. Spec 419: it
       takes the rest of the screen under the top bar and the line above it. */
    .oc-canvas { position: relative; height: calc(100svh - 7.5rem); min-height: 420px; overflow: hidden; border: 1px solid #d1d5db;
      border-radius: 8px; background-color: #f3f4f6; box-shadow: 0 1px 2px rgb(0 0 0 / .05); touch-action: none; user-select: none; -webkit-user-select: none; }
    .oc-canvas.moving, .oc-canvas.moving * { cursor: grabbing !important; }
    .oc-world { position: absolute; left: 0; top: 0; transform-origin: 0 0; }
    .oc-lines { position: absolute; left: 0; top: 0; overflow: visible; pointer-events: none; }
    .oc-lines path { fill: none; stroke: #94a3b8; stroke-width: 2; }
    .oc-lines path.temp { stroke: #6366f1; stroke-dasharray: 5 4; }
    /* Spec 419: a line is clicked on a wide transparent path over it; the chosen line is thicker, in the accent colour. */
    .oc-lines path.sel { stroke: #4f46e5; stroke-width: 4; }
    .oc-lines path.hit { stroke: transparent; stroke-width: 24; pointer-events: stroke; cursor: pointer; }
    .oc-linebar { position: absolute; left: 0; top: 0; z-index: 6; transform: translate(-50%, -50%); border-radius: 6px; background: #fff; padding: 4px; white-space: nowrap;
      box-shadow: 0 4px 6px -1px rgb(0 0 0 / .1), 0 0 0 1px #d1d5db; }
    .oc-delline { display: inline-flex; min-height: 32px; box-sizing: border-box; align-items: center; border: 1px solid #dc2626; border-radius: 6px; background: #fff;
      padding: 0 8px; font: inherit; font-size: 14px; line-height: 20px; font-weight: 600; color: #b91c1c; cursor: pointer; }
    .oc-delline:hover { background: #fef2f2; }
    .oc-delline:focus-visible { outline: 2px solid #ef4444; outline-offset: 2px; }

    /* Spec 419b (the owner's mockup): a person card: a round avatar (initials on the person's colour), the name, the box's
       title, the level badge and "N under", a chevron that folds the branch and a "+" at the bottom. A Team Leader box
       carries its team's header; a box of the team level with no team, "No team yet". A vacant box is dashed. */
    .oc-node { position: absolute; left: 0; top: 0; width: 216px; box-sizing: border-box; outline: none; border: 1px solid #e2e8f0; border-radius: 12px; background: #fff;
      box-shadow: 0 1px 2px rgb(15 23 42 / .06), 0 3px 10px rgb(15 23 42 / .05); cursor: pointer; }
    .oc-node.movable { cursor: grab; }
    .oc-node:focus-visible { outline: 3px solid #4338ca; outline-offset: 2px; }
    .oc-node.vacant { border: 1.5px dashed #cbd5e1; background: #fcfdfe; box-shadow: none; }
    /* Spec 419: a box with no box above it that is not the top: dashed, with "Not connected". */
    .oc-node.unconnected { border: 2px dashed #6b7280; }
    .oc-node.sel { border-color: #0f766e; box-shadow: 0 0 0 2px rgb(15 118 110 / .3); }
    .oc-node.drop { border-color: #6366f1; box-shadow: 0 0 0 3px #6366f1, 0 8px 24px rgb(79 70 229 / .25); }
    .oc-node.dragging { z-index: 5; border-color: #a5b4fc; box-shadow: 0 18px 40px rgb(15 23 42 / .22), 0 4px 10px rgb(15 23 42 / .1); }
    .oc-band { display: flex; height: 26px; box-sizing: border-box; align-items: center; justify-content: space-between; gap: 8px; padding: 0 8px 0 12px;
      border-radius: 11px 11px 0 0; color: #fff; font-size: 12px; line-height: 16px; font-weight: 600; }
    .oc-band .oc-team-name { min-width: 0; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
    .oc-band-pages { flex: none; border-radius: 999px; background: rgb(255 255 255 / .24); padding: 1px 8px; font-size: 11px; font-weight: 500; }
    .oc-band.none { border-bottom: 1px dashed #cbd5e1; background: #f8fafc; color: #64748b; font-weight: 500; }
    .oc-noteam { margin: 0; font-size: 12px; line-height: 16px; color: #64748b; }
    .oc-make { display: inline-flex; flex: none; align-items: center; border: 1px solid #6366f1; border-radius: 6px; background: #fff; padding: 1px 8px; font: inherit;
      font-size: 11px; line-height: 16px; font-weight: 600; color: #4338ca; cursor: pointer; }
    .oc-make:hover { background: #eef2ff; }
    .oc-make:focus-visible { outline: 2px solid #6366f1; outline-offset: 2px; }
    .oc-body { position: relative; display: flex; gap: 10px; padding: 12px; }
    .oc-av { position: relative; display: flex; width: 40px; height: 40px; flex: none; align-items: center; justify-content: center; border-radius: 999px;
      color: #fff; font-size: 14px; line-height: 1; font-weight: 600; }
    .oc-av.vac { background: #e2e8f0; color: #64748b; }
    .oc-tx { min-width: 0; flex: 1; }
    .oc-who { margin: 0; padding-right: 24px; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font-size: 14px; line-height: 18px; font-weight: 650; color: #0f172a; }
    .oc-who.vacant { color: #64748b; font-style: italic; font-weight: 600; }
    .oc-title { margin: 1px 0 0; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font-size: 12px; line-height: 16px; color: #64748b; }
    .oc-meta { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 7px; }
    .oc-level { border-radius: 999px; background: #eef2ff; padding: 0 7px; font-size: 11px; line-height: 17px; font-weight: 600; color: #4338ca; }
    .oc-under { border-radius: 999px; background: #f1f5f9; padding: 0 7px; font-size: 11px; line-height: 17px; font-weight: 500; color: #475569; }
    .oc-nc { border: 1px dashed #6b7280; border-radius: 999px; background: #f9fafb; padding: 0 7px; font-size: 11px; line-height: 15px; font-weight: 600; color: #374151; }
    .oc-chev { position: absolute; top: 10px; right: 9px; display: flex; width: 22px; height: 22px; box-sizing: border-box; align-items: center; justify-content: center;
      padding: 0; border: 1px solid #e2e8f0; border-radius: 6px; background: #fff; color: #475569; cursor: pointer; }
    .oc-chev:hover { background: #f8fafc; }
    .oc-chev:focus-visible { outline: 2px solid #6366f1; outline-offset: 2px; }
    .oc-handle { position: absolute; top: -4px; left: 50%; width: 8px; height: 8px; box-sizing: border-box; margin-left: -4px; border: 1.5px solid #94a3b8;
      border-radius: 999px; background: #fff; pointer-events: none; }
    /* Spec 419b amendment 1: the top dot drags the box (with a wider grip than the dot). */
    .oc-node.movable .oc-handle { pointer-events: auto; cursor: grab; }
    .oc-node.movable .oc-handle::before { content: ""; position: absolute; inset: -8px; }
    .oc-plus { position: absolute; bottom: -11px; left: 50%; z-index: 2; display: inline-flex; width: 22px; height: 22px; box-sizing: border-box; margin-left: -11px;
      align-items: center; justify-content: center; padding: 0; border: 1.5px solid #6366f1; border-radius: 999px; background: #fff; color: #4f46e5; cursor: crosshair; }
    .oc-plus:hover { background: #eef2ff; }
    .oc-plus:focus-visible { outline: 2px solid #6366f1; outline-offset: 2px; }
    /* Spec 435: a Team box: one card (456 x 310) with the team's header, "Team Leaders · n of 2" and its 2 slots, "Members ·
       n of 6" and its 6 slots in 3 rows; an empty slot says "+ Add leader" / "+ Add member". */
    .oc-node.oc-teambox { width: 456px; }
    .oc-teambox .oc-band { height: 34px; font-size: 13px; }
    .oc-slots { display: grid; gap: 6px; padding: 12px; }
    .oc-slot-head { margin: 0; font-size: 12px; line-height: 18px; font-weight: 600; color: #475569; }
    .oc-slot-grid + .oc-slot-head { margin-top: 6px; }
    .oc-slot-grid { display: grid; grid-template-columns: 210px 210px; column-gap: 12px; row-gap: 8px; }
    .oc-slot { display: flex; height: 44px; box-sizing: border-box; align-items: center; gap: 8px; padding: 0 10px; border: 1px solid #e2e8f0; border-radius: 10px;
      background: #fff; font: inherit; font-size: 13px; line-height: 18px; font-weight: 600; color: #0f172a; text-align: left; cursor: pointer; }
    .oc-slot:hover { background: #f8fafc; }
    .oc-slot:focus-visible { outline: 2px solid #6366f1; outline-offset: 2px; }
    .oc-slot.empty { border: 1.5px dashed #cbd5e1; background: #fcfdfe; color: #4f46e5; }
    .oc-slot.left { color: #64748b; font-style: italic; }
    .oc-slot:disabled { cursor: default; }
    .oc-slot .oc-av { width: 28px; height: 28px; font-size: 11px; }
    .oc-slot .oc-slot-name { min-width: 0; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
    /* A filled slot's second line (the slot's title, else the person's role): the Person box's title line, 12/16 muted.
       Name 18 + 16 fits the 44 px slot, so the card keeps its size. */
    .oc-slot-tx { display: flex; min-width: 0; flex-direction: column; }
    .oc-slot .oc-slot-sub { min-width: 0; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font-size: 12px; line-height: 16px; font-weight: 400; font-style: normal; color: #64748b; }
    /* Spec 419b: a team's area: its members' row on the team's tint, "Team 1 · 4 of 6 staff" and "+ Add member". */
    .oc-areas { position: absolute; left: 0; top: 0; }
    .oc-area { position: absolute; box-sizing: border-box; border: 1px solid var(--team-border); border-radius: 16px; background: var(--team-tint); }
    .oc-area-label { position: absolute; left: 20px; bottom: 18px; display: flex; align-items: center; gap: 7px; margin: 0; white-space: nowrap;
      font-size: 12px; line-height: 16px; font-weight: 600; color: var(--team-text); }
    .oc-area-label::before { content: ""; width: 8px; height: 8px; border-radius: 999px; background: var(--team-line); }
    .oc-addm { position: absolute; right: 20px; bottom: 12px; display: inline-flex; height: 30px; box-sizing: border-box; align-items: center; gap: 5px; padding: 0 14px;
      border: 1.5px dashed var(--team-line); border-radius: 999px; background: #fff; font: inherit; font-size: 12px; line-height: 16px; font-weight: 600; color: var(--team-text); cursor: pointer; }
    .oc-addm:hover { background: var(--team-tint); }
    .oc-addm:focus-visible { outline: 2px solid #6366f1; outline-offset: 2px; }
    /* Spec 419b: while a box is dragged, its old spot and what a drop does. */
    .oc-ghost { position: absolute; display: flex; box-sizing: border-box; align-items: center; justify-content: center; border: 2px dashed #94a3b8; border-radius: 12px;
      background: rgb(241 245 249 / .7); font-size: 12px; font-weight: 500; color: #94a3b8; pointer-events: none; }
    .oc-drophint { position: absolute; z-index: 7; border: 1.5px dashed #6366f1; border-radius: 999px; background: #eef2ff; padding: 6px 12px; white-space: nowrap;
      font-size: 12px; line-height: 16px; font-weight: 600; color: #4338ca; pointer-events: none; }

    /* The toolbar over the canvas (top; "People not on the chart" on its right) and the overview (bottom right). */
    .oc-bar { position: absolute; z-index: 4; left: 14px; top: 14px; right: 14px; display: flex; align-items: center; gap: 8px; pointer-events: none; }
    .oc-bar > * { pointer-events: auto; }
    .oc-spacer { flex: 1; pointer-events: none !important; }
    .oc-ctl, .oc-btn { display: inline-flex; min-height: 40px; flex: none; box-sizing: border-box; align-items: center; justify-content: center; gap: 6px; border-radius: 6px;
      padding: 0 12px; font: inherit; font-size: 14px; line-height: 20px; font-weight: 600; cursor: pointer; box-shadow: 0 1px 2px rgb(0 0 0 / .05); white-space: nowrap; }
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
    .oc-zoom { display: inline-flex; height: 40px; flex: none; box-sizing: border-box; overflow: hidden; border: 1px solid #d1d5db; border-radius: 6px; background: #fff;
      box-shadow: 0 1px 2px rgb(0 0 0 / .05); }
    .oc-zoom button { display: flex; width: 36px; align-items: center; justify-content: center; padding: 0; border: 0; background: #fff; color: #1f2937; cursor: pointer; }
    .oc-zoom button:hover { background: #f9fafb; }
    .oc-zoom button:focus-visible { outline: 2px solid #6366f1; outline-offset: -2px; }
    .oc-zoom svg { width: 16px; height: 16px; }
    .oc-zoom output { display: flex; min-width: 48px; align-items: center; justify-content: center; border-left: 1px solid #e5e7eb; border-right: 1px solid #e5e7eb;
      font-size: 12px; font-weight: 600; color: #475569; }
    .oc-count { border-radius: 999px; background: #eef2ff; padding: 1px 7px; font-size: 12px; line-height: 16px; font-weight: 600; color: #4338ca; }
    .oc-canvas[data-panel="people"] #oc-people-open { display: none; }
    .oc-minimap { position: absolute; right: 15px; bottom: 15px; z-index: 4; width: 200px; height: 150px; border: 1px solid #e2e8f0; border-radius: 10px; background: #fff;
      box-shadow: 0 2px 8px rgb(15 23 42 / .06); cursor: pointer; touch-action: none; }
    .oc-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
    @media (max-width: 639px) {
      .oc-ctl .oc-zl { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
      .oc-bar { left: 8px; right: 8px; top: 8px; flex-wrap: wrap; gap: 6px; }
      .oc-bar .oc-ctl { min-height: 36px; padding: 0 10px; font-size: 13px; }
      .oc-bar .oc-spacer { display: none; }
      .oc-long { display: none; }
      /* As the mockup's phone: zoom out / % / zoom in and Fit to screen float at the bottom right. */
      .oc-zoom { position: fixed; right: 60px; bottom: 16px; }
      #oc-fit { position: fixed; right: 12px; bottom: 16px; width: 44px; min-height: 40px; padding: 0; }
    }
    @media (min-width: 640px) { .oc-short { display: none; } }
    @media (min-width: 768px) {
      .oc-canvas[data-panel] .oc-bar { right: 414px; }
      .oc-canvas[data-panel] .oc-minimap { right: 415px; }
    }
    @media (max-width: 767px) { .oc-minimap { display: none; } }

    /* The panel of a box, a team, the levels, the history or a new box: over the canvas on its right from 768 px (400 px
       wide); a bottom sheet on a phone. */
    .oc-sheet { position: fixed; left: 0; right: 0; bottom: 0; z-index: 60; max-height: 75svh; overflow-y: auto; box-sizing: border-box; background: #fff;
      border-top: 1px solid #d1d5db; border-radius: 16px 16px 0 0; box-shadow: 0 25px 50px -12px rgb(0 0 0 / .25); user-select: text; -webkit-user-select: text; cursor: auto; }
    @media (min-width: 768px) {
      .oc-sheet { position: absolute; left: auto; top: 0; right: 0; bottom: 0; z-index: 10; width: 400px; max-height: none; border-top: 0; border-left: 1px solid #d1d5db;
        border-radius: 0; box-shadow: 0 20px 25px -5px rgb(0 0 0 / .1), 0 8px 10px -6px rgb(0 0 0 / .1); }
    }
    .oc-sheet[hidden] { display: none; }
    .oc-foot { display: grid; gap: 8px; padding: 12px 16px; border-top: 1px solid #e5e7eb; }
    .oc-ph { position: sticky; top: 0; z-index: 2; display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; padding: 12px 16px;
      border-bottom: 1px solid #e5e7eb; background: #fff; }
    .oc-ph h2 { margin: 0; font-size: 16px; line-height: 24px; font-weight: 600; color: #111827; overflow-wrap: anywhere; }
    .oc-ph p { margin: 0; font-size: 14px; line-height: 20px; color: #4b5563; }
    .oc-sec { display: grid; gap: 8px; padding: 12px 16px; border-top: 1px solid #e5e7eb; }
    .oc-ph + .oc-sec, .oc-ph + .oc-err + .oc-sec { border-top: 0; }
    .oc-sec h3 { margin: 0; font-size: 12px; line-height: 16px; font-weight: 600; letter-spacing: .025em; text-transform: uppercase; color: #6b7280; }
    .oc-err { padding: 12px 16px 0; }
    .oc-sec .oc-err { padding: 0; }
    .oc-row { display: flex; gap: 8px; }
    .oc-btns { display: flex; flex-wrap: wrap; gap: 8px; }
    .oc-in { display: block; width: 100%; min-width: 0; min-height: 40px; box-sizing: border-box; border: 1px solid #d1d5db; border-radius: 6px; background: #fff;
      padding: 0 12px; font: inherit; font-size: 14px; color: #111827; box-shadow: 0 1px 2px rgb(0 0 0 / .05); }
    .oc-in:focus { border-color: #6366f1; outline: none; box-shadow: 0 0 0 2px rgb(99 102 241 / .3); }
    .oc-in:disabled { background: #f9fafb; color: #4b5563; }
    .oc-hint { margin: 0; font-size: 12px; line-height: 16px; font-weight: 400; color: #6b7280; }
    .oc-label { display: grid; gap: 4px; font-size: 14px; color: #374151; }
    .oc-field { display: grid; gap: 4px; font-size: 14px; line-height: 20px; font-weight: 600; color: #374151; }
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
    .oc-text { margin: 0; font-size: 14px; line-height: 20px; color: #1f2937; overflow-wrap: anywhere; }
    .oc-list { max-height: 10rem; margin: 0; padding-left: 20px; overflow-y: auto; list-style: disc; font-size: 14px; line-height: 20px; color: #374151; }
    .oc-list li { overflow-wrap: anywhere; }
    .oc-lines-list { display: grid; gap: 4px; margin: 0; padding: 0; list-style: none; font-size: 14px; line-height: 20px; color: #374151; }
    .oc-levels { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; }
    .oc-levels li { display: grid; gap: 6px; border: 1px solid #e5e7eb; border-radius: 6px; padding: 8px; }
    .oc-lv-name { display: flex; align-items: center; gap: 8px; }
    .oc-lv-name span { width: 20px; flex: none; font-size: 14px; color: #6b7280; }
    .oc-lv-ctl { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 6px 8px; padding-left: 28px; }
    .oc-lv-ctl label { display: flex; align-items: center; gap: 6px; font-size: 14px; color: #374151; }
    .oc-lv-ctl > div { display: flex; gap: 4px; }
    /* Spec 419: one row per role, its level and "Sees all pages". */
    .oc-role-rows { display: grid; gap: 8px; margin: 0; padding: 0; list-style: none; }
    .oc-role-rows li { display: grid; gap: 6px; border: 1px solid #e5e7eb; border-radius: 6px; padding: 8px; font-size: 14px; color: #374151; }
    .oc-role-name { font-weight: 600; color: #111827; overflow-wrap: anywhere; }
    .oc-role-ctl { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; }
    .oc-role-ctl .oc-in { width: auto; flex: 1; }
    .oc-role-ctl .none { flex: 1; min-width: 0; color: #6b7280; }
    .oc-role-ctl label { display: flex; min-height: 36px; flex: none; align-items: center; gap: 6px; font-size: 14px; color: #1f2937; }
    .oc-role-ctl label input { width: 16px; height: 16px; margin: 0; }
    /* Spec 419: the History. */
    .oc-hist { padding: 12px 16px; border-top: 1px solid #e5e7eb; }
    .oc-hist ol { display: grid; gap: 12px; margin: 0; padding: 0; list-style: none; }
    .oc-hist li { display: grid; gap: 2px; padding-bottom: 12px; border-bottom: 1px solid #f3f4f6; font-size: 14px; line-height: 20px; }
    .oc-hist li:last-child { border-bottom: 0; }
    .oc-hist p { margin: 0; overflow-wrap: anywhere; }
    .oc-hist .lbl { font-weight: 600; color: #111827; }
    .oc-hist .subj { color: #1f2937; }
    .oc-hist .chg { color: #374151; }
    .oc-hist .who { color: #6b7280; }

    /* Spec 419b: "People not on the chart", in the panel (a bottom sheet on a phone): drag a person onto a box. */
    .oc-people-help { margin: 0; padding: 0 16px 12px; font-size: 13px; line-height: 18px; color: #64748b; }
    @media (max-width: 767px) { .oc-desk { display: none; } .oc-sheet[aria-label="People not on the chart"] { max-height: 42svh; } }
    @media (min-width: 768px) { .oc-phone { display: none; } }
    .oc-people { display: grid; gap: 2px; margin: 0; padding: 4px 8px 12px; list-style: none; }
    .oc-person { display: flex; align-items: center; gap: 12px; border-radius: 10px; padding: 9px 10px; cursor: grab; touch-action: pan-y; user-select: none; -webkit-user-select: none; }
    .oc-person:hover { background: #f8fafc; }
    .oc-person.moving { outline: 1.5px dashed #a5b4fc; background: #f5f7ff; opacity: .55; }
    .oc-person .oc-av, .oc-chip .oc-av { width: 36px; height: 36px; font-size: 13px; }
    .oc-person b, .oc-chip b { display: block; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font-size: 14px; line-height: 20px; font-weight: 600; color: #0f172a; }
    .oc-person small, .oc-chip small { display: block; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; font-size: 12px; line-height: 16px; color: #64748b; }
    .oc-grip { display: flex; flex: none; color: #94a3b8; }
    .oc-chip { position: fixed; left: 0; top: 0; z-index: 90; display: flex; align-items: center; gap: 10px; border: 1px solid #a5b4fc; border-radius: 12px; background: #fff;
      padding: 8px 14px 8px 8px; white-space: nowrap; box-shadow: 0 18px 40px rgb(15 23 42 / .22), 0 4px 10px rgb(15 23 42 / .1); pointer-events: none; transform: rotate(-2deg); }

    /* The confirmation (as the bot's ConfirmDialog): "Keep it" first. */
    .oc-dialog { position: fixed; inset: 0; z-index: 80; display: flex; align-items: center; justify-content: center; padding: 16px; background: rgb(0 0 0 / .5); }
    .oc-dialog[hidden] { display: none; }
    .oc-dialog > div { position: relative; display: grid; gap: 20px; width: 100%; max-width: 32rem; box-sizing: border-box; border-radius: 12px; background: #fff; padding: 24px;
      box-shadow: 0 25px 50px -12px rgb(0 0 0 / .25); }
    .oc-dialog h2 { margin: 0; padding-right: 24px; font-size: 18px; line-height: 28px; font-weight: 600; overflow-wrap: anywhere; }
    .oc-dialog p { margin: 0; font-size: 16px; line-height: 24px; color: #111827; overflow-wrap: anywhere; }
    .oc-dialog .oc-row { flex-direction: column-reverse; gap: 12px; }
    .oc-dialog-x { position: absolute; top: 16px; right: 16px; display: inline-flex; padding: 4px; border: 0; border-radius: 4px; background: none; color: #374151; cursor: pointer; }
    .oc-dialog-x:hover { background: #f3f4f6; }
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
      <p>Drag a box anywhere and it stays there. Drop it on another box to put it under it. Click a box to change it.</p>
      <nav aria-label="Users" class="oc-links">
        @if(\App\Support\AccountRoles::managesUsersList($viewerRole))<a href="{{ route('owner.users') }}">People</a>@endif
        @if(\App\Support\AccountRoles::isCeoOrOwner($viewerRole))<a href="{{ url('/roles/index') }}">Roles</a>@endif
        {{-- Spec 419: Assign roles, for the Owner and the CEO and for anyone who edits a branch of the chart (the bot has it
             as a Users tab). --}}
        @if(($rights['levels'] ?? false) === true || ($rights['below'] ?? null) !== null)<a href="{{ url('/assign-roles') }}" data-assign-roles>Assign roles</a>@endif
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
          {{-- Spec 419b: the teams' areas lie under the lines and the boxes. --}}
          <div class="oc-areas" id="oc-areas" data-team-areas></div>
          <svg class="oc-lines" id="oc-lines" width="1" height="1" aria-hidden="true"></svg>
          <div class="oc-ghost" id="oc-ghost" hidden></div>
          <div class="oc-linebar" id="oc-linebar" data-line-bar hidden>
            <button type="button" class="oc-delline" id="oc-delline" data-delete-line>Delete line</button>
          </div>
          <div class="oc-drophint" id="oc-drophint" role="status" hidden></div>
        </div>

        {{-- Spec 419b (the owner's mockup): Add a box, Levels and roles, History, zoom out / % / zoom in, Fit to screen,
             Tidy up; "People not on the chart" on the right. --}}
        <div class="oc-bar" role="toolbar" aria-label="Chart controls" data-toolbar>
          <button type="button" class="oc-ctl" id="oc-add" hidden>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="M12 5v14"/></svg>
            <span class="oc-long">Add a box</span><span class="oc-short">Add</span>
          </button>
          <button type="button" class="oc-ctl" id="oc-levels-open" data-levels-button>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m12.83 2.18a2 2 0 0 0-1.66 0L2.6 6.08a1 1 0 0 0 0 1.83l8.58 3.91a2 2 0 0 0 1.66 0l8.58-3.9a1 1 0 0 0 0-1.83Z"/><path d="m22 17.65-9.17 4.16a2 2 0 0 1-1.66 0L2 17.65"/><path d="m22 12.65-9.17 4.16a2 2 0 0 1-1.66 0L2 12.65"/></svg>
            <span class="oc-long">Levels and roles</span><span class="oc-short">Levels</span>
          </button>
          <button type="button" class="oc-ctl" id="oc-history-open" data-history-button>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M12 7v5l4 2"/></svg>
            History
          </button>
          <div class="oc-zoom" role="group" aria-label="Zoom">
            <button type="button" id="oc-zoom-out" title="Zoom out">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/><path d="M8 11h6"/></svg>
              <span class="oc-sr">Zoom out</span>
            </button>
            <output id="oc-zoom-pct" aria-label="Zoom">100%</output>
            <button type="button" id="oc-zoom-in" title="Zoom in">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/><path d="M11 8v6"/><path d="M8 11h6"/></svg>
              <span class="oc-sr">Zoom in</span>
            </button>
          </div>
          <button type="button" class="oc-ctl" id="oc-fit">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8 3H5a2 2 0 0 0-2 2v3"/><path d="M21 8V5a2 2 0 0 0-2-2h-3"/><path d="M3 16v3a2 2 0 0 0 2 2h3"/><path d="M16 21h3a2 2 0 0 0 2-2v-3"/></svg>
            <span class="oc-zl">Fit to screen</span>
          </button>
          <button type="button" class="oc-ctl" id="oc-tidy" data-tidy hidden>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="16" y="16" width="6" height="6" rx="1"/><rect x="2" y="16" width="6" height="6" rx="1"/><rect x="9" y="2" width="6" height="6" rx="1"/><path d="M5 16v-3a1 1 0 0 1 1-1h12a1 1 0 0 1 1 1v3"/><path d="M12 12V8"/></svg>
            Tidy up
          </button>
          <span class="oc-spacer"></span>
          <button type="button" class="oc-ctl" id="oc-people-open" data-people-button hidden>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
            <span class="oc-long">People not on the chart</span><span class="oc-short">People</span>
            <span class="oc-count" id="oc-people-n">0</span>
          </button>
        </div>

        <canvas class="oc-minimap" id="oc-minimap" role="img" aria-label="Overview of the chart"></canvas>

        <aside class="oc-sheet" id="oc-panel" role="region" aria-label="Box details" hidden data-sheet></aside>
      </div>

      <p class="oc-muted" id="oc-empty" hidden>No boxes yet. Start with the box at the top, for example the owner's.</p>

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
          <button type="button" class="oc-dialog-x" id="oc-dialog-x" aria-label="Close">
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>
          </button>
        </div>
      </div>

      @php($payload = ['chart' => $chart, 'org' => $org, 'pages' => $pages, 'people' => (object) $people, 'rights' => $rights, 'me' => $me, 'person_roles' => (object) $personRoles])
      <script type="application/json" id="org-chart-data">@json($payload)</script>
      <script charset="utf-8" src="{{ asset('js/org-chart-lib.js') }}?v={{ substr(md5_file(public_path('js/org-chart-lib.js')), 0, 10) }}"></script>
      <script>
// org-chart:begin
(function () {
    'use strict';
    const $ = (id) => document.getElementById(id);
    // A page from before an update with a newer library (or none): nothing can be changed until it is reloaded.
    if (typeof window.OrgChartLib === 'undefined' || !window.OrgChartLib.chartPlaces || !window.OrgChartLib.saveBody) {
        $('oc-old').hidden = false;
        $('oc-old').textContent = 'The chart was updated. Reload this page to continue.';
        return;
    }
    const L = window.OrgChartLib;
    const data = JSON.parse($('org-chart-data').textContent);
    const csrf = document.querySelector('meta[name="csrf-token"]').content;
    const NS = 'http://www.w3.org/2000/svg';
    const cv = $('oc-canvas'), world = $('oc-world'), lines = $('oc-lines'), areas = $('oc-areas'), sheet = $('oc-panel');
    const STALE = 'Someone else changed the chart. Reload.';

    let chart = data.chart, org = data.org, pages = data.pages, people = data.people;
    const rights = data.rights, personRoles = data.person_roles || {};
    let places = {}, teamAreaList = [], panel = null, busy = false, line = null;
    // Spec 419: whether the box panel has a field that differs from its box (closing it then asks first).
    let dirtyNow = () => false;
    let view = {x: 0, y: 0, z: 1};
    const MIN_Z = 0.15, MAX_Z = 1.5, SLOP = 4, HOLD_MS = 350;
    // Spec 419b: the folded branches, remembered for this person in this browser.
    const FOLDED = L.collapsedKey(data.me);
    let collapsed = (() => { try { return L.readCollapsed(localStorage.getItem(FOLDED) || '[]', chart.boxes); } catch (e) { return []; } })();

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
    const ICONS = {plus: ['M5 12h14', 'M12 5v14'], x: ['M18 6 6 18', 'm6 6 12 12'], up: ['m18 15-6-6-6 6'], down: ['m6 9 6 6 6-6'],
        grip: ['M9 5h.01', 'M9 12h.01', 'M9 19h.01', 'M15 5h.01', 'M15 12h.01', 'M15 19h.01']};
    function icon(name, size) {
        const s = svg('svg', {viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': name === 'grip' ? '3' : '2', 'stroke-linecap': 'round',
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
    // Spec 435: no box goes into a Team box or a slot (its people go in through its slots).
    const canAdd = (parent) => !(org !== null && parent !== null && (L.isTeamCard(org, parent) || L.slotOf(org, parent) !== null)) && L.canAddUnder(rights, boxes(), parent);
    // Spec 419b-2 B2: a co-leader drop is a team change: the dragged box and the team's first box in the person's reach.
    const canTeam = (id, target) => { const lead = org === null ? null : L.leadOf(org, target); return lead !== null && canOrg(id) && canOrg(lead); };
    const teamName = (lead) => (L.teamList(org, boxes()).find((t) => t.box_id === lead) || {name: ''}).name;
    const nodeOf = (id) => world.querySelector('.oc-node[data-id="' + id + '"]');
    // Spec 419b: a new member box's title: the name of the level under its Team Leader's ("Marketing Staff"), else "Staff".
    function staffTitle(parent) {
        const i = org === null ? -1 : org.levels.findIndex((l) => l.id === L.metaOf(org, parent).level);
        return i >= 0 && org.levels[i + 1] ? org.levels[i + 1].name : 'Staff';
    }
    const peopleList = () => Object.entries(people).map(([id, name]) => ({id: Number(id), name, role: personRoles[id] === undefined ? null : personRoles[id]}));

    // ---- the boxes and their lines ----
    function applyView() {
        world.style.transform = `translate(${view.x}px, ${view.y}px) scale(${view.z})`;
        // The dotted ground moves and scales with the boxes (16 px apart, as the flow builder's).
        const gap = 16 * view.z, r = 0.75 * view.z;
        // Zoomed far out the dots would run into a grey mesh, so they go until the chart is larger again.
        cv.style.backgroundImage = gap < 6 ? 'none' : `radial-gradient(circle, #d1d5db ${r}px, transparent ${r + 0.5}px)`;
        cv.style.backgroundSize = `${gap}px ${gap}px`;
        cv.style.backgroundPosition = `${view.x}px ${view.y}px`;
        $('oc-zoom-pct').textContent = L.zoomLabel(view.z);
        drawMap();
    }

    const pagesShort = (team) => !team ? null : team.pages === 'all' ? 'All pages' : team.pages.length === 1 ? '1 page' : team.pages.length + ' pages';

    // Spec 419b: one person card: the avatar (initials on the person's colour; a grey "+" when vacant), the person or
    // "Vacant", the box's title, the level badge ("L2") and "N under", a chevron that folds the boxes under it, and "+".
    // A Team Leader box carries its team's header (name, pages); a box of the team level with no team, "No team yet" and
    // "Make team" (only there: spec 419b item 8). A box with no box above it that is not the top: "Not connected".
    function nodeEl(box) {
        if (org !== null && L.isTeamCard(org, box.id)) return cardEl(box);
        const meta = L.metaOf(org, box.id);
        const movable = canBox(box.id) && rights.boxes !== 'none';
        const h = holder(box), filled = h !== null && !h.left;
        const lead = org === null ? null : L.leadOf(org, box.id);
        const held = lead === null ? null : L.heldTeam(org, boxes(), box.id);
        const unconnected = L.isUnconnected(org, box.id);
        const kids = boxes().some((b) => b.parent_id === box.id);
        const folded = collapsed.includes(box.id);
        const badge = L.levelBadge(org, box.id);
        let band = null;
        if (held !== null) {
            const color = L.teamColor(org, boxes(), held.box_id), team = L.metaOf(org, held.box_id).team;
            band = el('div', {class: 'oc-band', 'data-team': '', style: 'background:' + (color ? color.band : '#0d9488'), title: L.teamPagesLine(team) || null}, [
                el('span', {class: 'oc-team-name', text: held.name}), team ? el('span', {class: 'oc-band-pages', text: pagesShort(team)}) : null]);
        } else if (L.hasHeader(org, box.id)) {
            const makeTeam = canOrg(box.id) && L.canMakeTeam(org, boxes(), box.id, personRoles);
            band = el('div', {class: 'oc-band none'}, [el('p', {class: 'oc-noteam', text: 'No team yet'}),
                makeTeam ? el('button', {type: 'button', class: 'oc-make', 'data-make-team': box.id, onclick: () => leave(() => openTeam(box.id, 'make'))}, 'Make team') : null]);
        }
        const avatar = filled
            ? el('span', {class: 'oc-av', style: 'background:' + L.avatarColor(box.user_id), 'aria-hidden': 'true', text: L.initials(h.name)})
            : el('span', {class: 'oc-av vac', 'aria-hidden': 'true'}, icon('plus', 18));
        const body = el('div', {class: 'oc-body'}, [avatar, el('div', {class: 'oc-tx'}, [
            el('p', {class: 'oc-who' + (filled ? '' : ' vacant'), text: whoText(box)}),
            el('p', {class: 'oc-title', text: box.title}),
            el('div', {class: 'oc-meta'}, [
                badge ? el('span', {class: 'oc-level', 'data-level': '', title: L.levelName(org, meta.level), text: badge}) : null,
                kids ? el('span', {class: 'oc-under', text: L.underCount(boxes(), box.id) + ' under'}) : null,
                unconnected ? el('span', {class: 'oc-nc', 'data-not-connected': '', text: 'Not connected'}) : null,
            ]),
        ]), kids ? el('button', {type: 'button', class: 'oc-chev', 'data-fold': box.id, 'aria-expanded': folded ? 'false' : 'true',
            'aria-label': (folded ? 'Show' : 'Hide') + ' the boxes under ' + box.title, title: folded ? 'Show the boxes under it' : 'Hide the boxes under it',
            onclick: () => toggleFold(box.id)}, icon(folded ? 'down' : 'up', 13)) : null]);
        const node = el('div', {class: 'oc-node' + (filled ? '' : ' vacant') + (unconnected ? ' unconnected' : '') + (movable ? ' movable' : '')
                + (panel && (panel.kind === 'box' || panel.kind === 'team') && panel.id === box.id ? ' sel' : ''),
            'data-id': box.id, tabindex: '0', role: 'button', 'aria-label': box.title + ', ' + (who(box) || 'vacant') + '. Press Enter to open this box.'}, [
            box.parent_id ? el('span', {class: 'oc-handle', title: movable ? 'Drag to move this box' : null}) : null, band, body,
        ]);
        if (canAdd(box.id)) {
            node.append(el('button', {type: 'button', class: 'oc-plus', 'data-plus': box.id, 'aria-label': 'Add a box under ' + box.title,
                title: 'Add a box under this one. Or drag to a box to put it under this one.'}, icon('plus', 14)));
        }
        return node;
    }

    // Spec 435: a Team box: one card. Its header (the team's name and pages), "Team Leaders · n of 2" with 2 slots and
    // "Members · n of 6" with 6 slots; a slot opens its panel (pick, change or remove the person; read-only without the
    // rights of a team change). The boxes under it hang below it as under any box (its chevron folds them); no "+".
    function cardEl(box) {
        const card = L.cardView(org, boxes(), box.id, people, personRoles);
        const movable = canBox(box.id) && rights.boxes !== 'none';
        const kids = L.cardChildren(org, boxes(), box.id).length > 0, folded = collapsed.includes(box.id);
        const unconnected = L.isUnconnected(org, box.id);
        const slot = (s) => el('button', {type: 'button', class: 'oc-slot' + (s.name === null ? ' empty' : '') + (s.left ? ' left' : ''), 'data-slot': s.role,
            'data-slot-index': String(s.index), 'data-slot-box': s.box_id, 'aria-label': (s.role === 'leader' ? 'Team Leader slot ' : 'Member slot ') + (s.index + 1) + ': ' + s.label,
            onclick: (ev) => { ev.stopPropagation(); leave(() => openSlot(box.id, s.role, s.box_id)); }}, [
            s.name !== null ? el('span', {class: 'oc-av', style: 'background:' + s.color, 'aria-hidden': 'true', text: s.initials}) : null,
            // The person's role or title under the name, small and muted, as on a Person box.
            s.sub !== null ? el('span', {class: 'oc-slot-tx'}, [el('span', {class: 'oc-slot-name', text: s.label}), el('span', {class: 'oc-slot-sub', 'data-slot-sub': '', text: s.sub})])
                : el('span', {class: 'oc-slot-name', text: s.label})]);
        return el('div', {class: 'oc-node oc-teambox' + (unconnected ? ' unconnected' : '') + (movable ? ' movable' : '')
                + (panel && (panel.kind === 'box' || panel.kind === 'team' || panel.kind === 'slot') && panel.id === box.id ? ' sel' : ''),
            'data-id': box.id, 'data-kind': 'team', tabindex: '0', role: 'button', 'aria-label': 'Team box ' + card.name + '. Press Enter to open this box.'}, [
            box.parent_id ? el('span', {class: 'oc-handle', title: movable ? 'Drag to move this box' : null}) : null,
            el('div', {class: 'oc-band', 'data-team': '', style: 'background:' + (card.color ? card.color.band : '#0d9488'), title: card.pages}, [
                el('span', {class: 'oc-team-name', text: card.name}), el('span', {style: 'flex:1'}),
                unconnected ? el('span', {class: 'oc-band-pages', 'data-not-connected': '', text: 'Not connected'}) : null,
                card.pagesShort ? el('span', {class: 'oc-band-pages', text: card.pagesShort}) : null,
                kids ? el('button', {type: 'button', class: 'oc-chev', 'data-fold': box.id, style: 'position:static;flex:none', 'aria-expanded': folded ? 'false' : 'true',
                    'aria-label': (folded ? 'Show' : 'Hide') + ' the boxes under ' + box.title, onclick: () => toggleFold(box.id)}, icon(folded ? 'down' : 'up', 13)) : null]),
            el('div', {class: 'oc-slots'}, [
                el('p', {class: 'oc-slot-head', 'data-slot-head': 'leader', text: card.leadersLabel}),
                el('div', {class: 'oc-slot-grid'}, card.leaders.map(slot)),
                el('p', {class: 'oc-slot-head', 'data-slot-head': 'member', text: card.membersLabel}),
                el('div', {class: 'oc-slot-grid'}, card.members.map(slot)),
            ]),
        ]);
    }

    function render() {
        places = L.chartPlaces(org, boxes(), collapsed);
        if (line !== null && !(byId(line) && byId(line).parent_id && places[line])) line = null; // the chosen line is gone
        world.querySelectorAll('.oc-node').forEach((n) => n.remove());
        drawAreas();
        for (const box of boxes()) {
            const p = places[box.id];
            if (!p) continue;
            const node = nodeEl(box);
            node.style.transform = `translate(${p.x}px, ${p.y}px)`;
            node.style.width = p.w + 'px';
            node.style.height = p.h + 'px';
            world.append(node);
        }
        drawLines();
        $('oc-add').hidden = !canAdd(null);
        $('oc-levels-open').hidden = org === null;
        $('oc-tidy').hidden = rights.boxes === 'none';
        // Spec 435: a Team Leader of a Team box drags people from the list into its member slots.
        $('oc-people-open').hidden = rights.boxes === 'none' && (org === null || L.ledCard(org, boxes(), data.me) === null);
        $('oc-people-n').textContent = String(L.peopleRows(peopleList(), boxes(), '').length);
        $('oc-empty').hidden = boxes().length > 0;
        if (panel && panel.kind === 'people') panel.draw();
        drawMap();
    }

    // Spec 419b: each team's area: its members' row on the team's tint, its name and count, "+ Add member" (up to 6).
    function drawAreas() {
        teamAreaList = org === null ? [] : L.teamAreas(org, boxes(), places);
        areas.replaceChildren(...teamAreaList.map((a) => el('div', {class: 'oc-area', 'data-team-area': a.lead,
            style: `left:${a.x}px;top:${a.y}px;width:${a.w}px;height:${a.h}px;--team-line:${a.color.line};--team-tint:${a.color.tint};--team-border:${a.color.border};--team-text:${a.color.text}`}, [
            el('p', {class: 'oc-area-label', text: a.label}),
            !a.full && canAdd(a.lead) ? el('button', {type: 'button', class: 'oc-addm', 'data-add-member': a.lead, onclick: () => addMember(a.lead)}, [icon('plus', 14), 'Add member']) : null,
        ])));
    }
    // A vacant member box under the team's first Team Leader box (the server gives it the level under the leader's).
    function addMember(lead) {
        send('POST', '/org-chart/boxes', {title: staffTitle(lead), parent_id: lead, add_key: L.newAddKey((a) => crypto.getRandomValues(a))}, {busyText: 'Adding…'});
    }

    const at = (id) => (drag && drag.kind === 'move' && drag.moved && drag.id === id ? {x: drag.x, y: drag.y} : places[id]);
    const hOf = (id) => (places[id] && places[id].h) || L.NODE_H;
    const wOf = (id) => (places[id] && places[id].w) || L.NODE_W;
    // Spec 419b: bus lines: down from the box's "+", across, down into the top of each box under it (in a team, in the
    // team's colour). Spec 419: each line has a wide transparent path over it that takes the click; the chosen line is
    // drawn last, thicker in the accent colour, with "Delete line" over it for those who may change the lower box.
    function drawLines(temp) {
        lines.replaceChildren();
        let right = 1, bottom = 1, chosen = null;
        for (const box of boxes()) {
            if (box.parent_id === null || !places[box.parent_id] || !places[box.id]) continue;
            const p = at(box.parent_id), c = at(box.id);
            const s = {x: p.x + wOf(box.parent_id) / 2, y: p.y + hOf(box.parent_id)}, t = {x: c.x + wOf(box.id) / 2, y: c.y};
            const d = L.busPath(s.x, s.y, t.x, t.y);
            const team = org === null ? null : L.teamOf(org, boxes(), box.id);
            const color = team !== null && L.teamOf(org, boxes(), box.parent_id) === team ? L.teamColor(org, boxes(), team) : null;
            right = Math.max(right, s.x, t.x);
            bottom = Math.max(bottom, s.y, t.y);
            if (box.id === line) { chosen = {id: box.id, d, mid: {x: t.x, y: t.y - Math.min(L.BUS_DROP, Math.max(0, t.y - s.y)) / 2}}; continue; }
            lines.append(svg('path', color ? {d, style: 'stroke:' + color.line} : {d}), svg('path', {d, class: 'hit', 'data-lower': box.id}));
        }
        if (chosen) lines.append(svg('path', {d: chosen.d, class: 'sel'}), svg('path', {d: chosen.d, class: 'hit', 'data-lower': chosen.id}));
        lines.setAttribute('width', String(Math.ceil(right + 40)));
        lines.setAttribute('height', String(Math.ceil(bottom + 40)));
        if (temp) lines.append(svg('path', {d: `M${temp.a.x},${temp.a.y} L${temp.b.x},${temp.b.y}`, class: 'temp'}));
        const bar = $('oc-linebar');
        bar.hidden = !(chosen && canBox(chosen.id));
        if (chosen) { bar.style.left = chosen.mid.x + 'px'; bar.style.top = chosen.mid.y + 'px'; }
    }
    function chooseLine(lower) {
        line = line === lower ? null : lower;
        drawLines();
    }
    function clearLine() {
        if (line === null) return;
        line = null;
        drawLines();
    }
    // Spec 419b: fold or unfold the boxes under a box (remembered in this browser).
    function toggleFold(id) {
        collapsed = collapsed.includes(id) ? collapsed.filter((c) => c !== id) : [...collapsed, id];
        try { localStorage.setItem(FOLDED, JSON.stringify(collapsed)); } catch (e) { /* not remembered */ }
        render();
    }

    // Spec 419b: while dragging, the box under the pointer is lit and a line says what a drop does.
    function showDrop(target, label, x, y) {
        world.querySelectorAll('.oc-node.drop').forEach((n) => { if (n.dataset.id !== target) n.classList.remove('drop'); });
        const node = target === null ? null : nodeOf(target);
        if (node) node.classList.add('drop');
        const hint = $('oc-drophint');
        hint.hidden = label === null;
        if (label !== null) { hint.textContent = label; hint.style.left = x + 'px'; hint.style.top = y + 'px'; }
    }
    function endDragUi() {
        showDrop(null, null);
        $('oc-ghost').hidden = true;
    }
    const oldSpot = (box) => { const name = who(box); return name ? name.split(/\s+/)[0] + "'s old spot" : 'Old spot'; };
    // The box a dragged box is dropped on: one it may go under (not its own boss, nor a box under it).
    function dropOn(d) {
        const rects = boxes().filter((b) => places[b.id] && b.id !== d.id).map((b) => ({id: b.id, x: places[b.id].x, y: places[b.id].y, w: wOf(b.id), h: hOf(b.id)}));
        const target = d.pointer ? L.boxAt(d.pointer, rects, d.id) : null, box = byId(d.id);
        return target !== null && box && target !== box.parent_id && L.canMoveUnder(boxes(), d.id, target) && canAdd(target) ? target : null;
    }

    // ---- pan, zoom, drag a box anywhere or onto another, draw a line from a box's "+", click a line ----
    const clampZ = (z) => Math.min(MAX_Z, Math.max(MIN_Z, z));
    const toWorld = (cx, cy) => { const r = cv.getBoundingClientRect(); return {x: (cx - r.left - view.x) / view.z, y: (cy - r.top - view.y) / view.z}; };
    const pts = new Map();
    let drag = null;

    cv.addEventListener('pointerdown', (ev) => {
        if (ev.target.closest('.oc-bar, .oc-sheet, .oc-minimap, .oc-make, .oc-linebar, .oc-chev, .oc-addm, .oc-slot')) return;
        if (ev.pointerType === 'mouse' && ev.button !== 0) return;
        cv.setPointerCapture(ev.pointerId);
        viewMove++;
        pts.set(ev.pointerId, {x: ev.clientX, y: ev.clientY});
        if (pts.size === 2) { cancelDrag(); drag = pinch(); return; }
        if (pts.size > 2 || drag) return;
        const plus = ev.target.closest('.oc-plus'), hit = ev.target.closest('.hit');
        // Spec 419b amendment 1: the end of a box's line (above its top dot) drags the box, as the box itself does.
        const end = hit && !plus ? hit.getAttribute('data-lower') : null;
        const node = ev.target.closest('.oc-node') || (end !== null && L.onLineEnd(toWorld(ev.clientX, ev.clientY), places[end], wOf(end)) ? nodeOf(end) : null);
        if (plus) {
            drag = {kind: 'line', pid: ev.pointerId, from: plus.dataset.plus, sx: ev.clientX, sy: ev.clientY, moved: false};
        } else if (node) {
            const id = node.dataset.id, w = toWorld(ev.clientX, ev.clientY), p = places[id];
            drag = {kind: 'move', pid: ev.pointerId, id, node, sx: ev.clientX, sy: ev.clientY, dx: w.x - p.x, dy: w.y - p.y, x: p.x, y: p.y, moved: false,
                movable: node.classList.contains('movable'), pointer: null};
        } else {
            drag = {kind: 'pan', pid: ev.pointerId, sx: ev.clientX - view.x, sy: ev.clientY - view.y, ox: ev.clientX, oy: ev.clientY, moved: false,
                line: hit ? hit.getAttribute('data-lower') : null};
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
                // Spec 419b: its old spot stays drawn while it moves.
                const p = places[drag.id], ghost = $('oc-ghost');
                ghost.style.cssText = `left:${p.x}px;top:${p.y}px;width:${wOf(drag.id)}px;height:${hOf(drag.id)}px`;
                ghost.textContent = oldSpot(byId(drag.id));
                ghost.hidden = false;
            }
            const w = toWorld(ev.clientX, ev.clientY);
            drag.x = w.x - drag.dx; drag.y = w.y - drag.dy; drag.pointer = w;
            drag.node.style.transform = `translate(${drag.x}px, ${drag.y}px)`;
            const target = dropOn(drag);
            const what = L.boxDrop(org, boxes(), target, people, drag.id, personRoles, canTeam(drag.id, target));
            showDrop(target, what.label, drag.x, drag.y + hOf(drag.id) + 14);
            drawLines();
        } else if (drag.kind === 'line') {
            if (!drag.moved && Math.hypot(ev.clientX - drag.sx, ev.clientY - drag.sy) < SLOP) return;
            drag.moved = true; cv.classList.add('moving');
            const p = places[drag.from];
            drawLines({a: {x: p.x + wOf(drag.from) / 2, y: p.y + hOf(drag.from)}, b: toWorld(ev.clientX, ev.clientY)});
        }
    });
    const snapBack = (d) => { d.node.style.transform = `translate(${places[d.id].x}px, ${places[d.id].y}px)`; drawLines(); };
    function cancelDrag() {
        const d = drag; drag = null; cv.classList.remove('moving');
        if (d && d.kind === 'move') { d.node.classList.remove('dragging'); endDragUi(); d.node.style.transform = `translate(${places[d.id].x}px, ${places[d.id].y}px)`; }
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
        if (d.kind === 'pan') {
            if (d.moved) return;
            // A click on a line chooses it (again: lets it go); a click on the canvas lets the line go and closes the panel.
            if (d.line) return chooseLine(d.line);
            clearLine();
            return leave(closePanel);
        }
        if (d.kind === 'move') {
            d.node.classList.remove('dragging');
            const target = d.moved ? dropOn(d) : null;
            endDragUi();
            if (!d.moved) { clearLine(); return pick(d.id); }
            // Spec 419b: dropped on a box: ask to put it under that box. Anywhere else: it stays where it was dropped.
            // Spec 419b amendment 1: on a Team Leader box: co-leader or member (a full team: no drop).
            if (target !== null) {
                const what = L.boxDrop(org, boxes(), target, people, d.id, personRoles, canTeam(d.id, target));
                snapBack(d);
                if (what.action === null) return;
                return what.action === 'coleader' ? askCoLeader(d.id, target) : askMove(d.id, target);
            }
            if (busy) return snapBack(d);
            return placeBox(d.id, d.x, d.y);
        }
        if (d.kind === 'line') {
            drawLines();
            if (!d.moved) return leave(() => openAdd(d.from));
            // A line from a box's bottom dot to another box: that box goes under this one (its old line up is replaced).
            const hit = document.elementFromPoint(ev.clientX, ev.clientY), node = hit && hit.closest('.oc-node');
            const target = node ? node.dataset.id : null;
            if (target !== null && L.canMoveUnder(boxes(), target, d.from) && canBox(target) && canAdd(d.from)) {
                const what = L.boxDrop(org, boxes(), d.from, people, target, personRoles, canTeam(target, d.from));
                if (what.action === null) return;
                if (what.action === 'coleader') askCoLeader(target, d.from); else askMove(target, d.from);
            }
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
        const rects = boxes().filter((b) => places[b.id]).map((b) => ({x: places[b.id].x, y: places[b.id].y, w: wOf(b.id), h: hOf(b.id)})).concat(teamAreaList);
        if (!rects.length) return null;
        return {x0: Math.min(...rects.map((r) => r.x)), y0: Math.min(...rects.map((r) => r.y)),
            x1: Math.max(...rects.map((r) => r.x + r.w)), y1: Math.max(...rects.map((r) => r.y + r.h))};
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
        if (node && (ev.key === 'Enter' || ev.key === ' ')) { ev.preventDefault(); pick(node.dataset.id); }
    });
    world.addEventListener('click', (ev) => {
        // Keyboard "click" on "+" (a pointer click is handled on release).
        const plus = ev.target.closest('.oc-plus');
        if (plus && ev.detail === 0) leave(() => openAdd(plus.dataset.plus));
    });
    $('oc-delline').addEventListener('click', () => { if (line !== null) askDeleteLine(line); });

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
        for (const a of teamAreaList) { g.fillStyle = a.color.tint; g.fillRect(f.ox + a.x * f.s, f.oy + a.y * f.s, a.w * f.s, a.h * f.s); }
        for (const b of boxes()) {
            const p = places[b.id];
            if (!p) continue;
            const h = holder(b);
            g.fillStyle = h === null || h.left ? '#e2e8f0' : '#c7d2fe';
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

    // ---- spec 419b: free placement ----
    // A box dropped on the canvas stays there: drawn there at once and saved with the chart's version (not in the
    // History); a refusal puts it back.
    function placeBox(id, x, y) {
        const body = L.positionBody(id, x, y), before = org.layout || {};
        org = Object.assign({}, org, {layout: Object.assign({}, before, body.positions)});
        render();
        send('PUT', '/org-chart/layout', body, {done: () => {}, fail: () => { org = Object.assign({}, org, {layout: before}); render(); }});
    }

    // ---- spec 419b: a person from "People not on the chart" dragged onto a box ----
    // A vacant box is filled with them; on a Team Leader box a member box is added with them. With a mouse the drag starts
    // when the pointer moves; on a touch screen after holding the person (a quick swipe scrolls the list).
    let pending = null, pdrag = null;
    function personDown(ev, person, row) {
        if (busy || pdrag || (ev.pointerType === 'mouse' && ev.button !== 0)) return;
        const touch = ev.pointerType !== 'mouse';
        pending = {pid: ev.pointerId, sx: ev.clientX, sy: ev.clientY, person, row, ready: !touch, timer: null};
        if (touch) pending.timer = setTimeout(() => { if (pending) { pending.ready = true; row.classList.add('moving'); } }, HOLD_MS);
    }
    function endPending() {
        if (pending && pending.timer) clearTimeout(pending.timer);
        if (pending) pending.row.classList.remove('moving');
        pending = null;
    }
    function startPersonDrag() {
        const p = pending.person;
        pdrag = {person: p, row: pending.row, target: null, action: null,
            chip: el('div', {class: 'oc-chip', 'aria-hidden': 'true'}, [el('span', {class: 'oc-av', style: 'background:' + L.avatarColor(p.id), text: L.initials(p.name)}),
                el('span', {}, [el('b', {text: p.name}), p.role ? el('small', {text: p.role}) : null])])};
        pdrag.row.classList.add('moving');
        document.body.append(pdrag.chip);
        cv.classList.add('moving');
    }
    function movePerson(ev) {
        pdrag.chip.style.left = (ev.clientX + 12) + 'px';
        pdrag.chip.style.top = (ev.clientY + 4) + 'px';
        const under = document.elementFromPoint(ev.clientX, ev.clientY);
        const inCanvas = !!under && !!under.closest('.oc-canvas') && !under.closest('.oc-sheet, .oc-bar, .oc-minimap');
        const node = inCanvas ? under.closest('.oc-node') : null, id = node ? node.dataset.id : null;
        const r = id === null ? {action: null, label: null} : L.personDrop(org, boxes(), id, people);
        const ok = r.action === 'fill' ? canBox(id)
            : r.action === 'add' ? canAdd(id) && L.memberCount(org, boxes(), L.leadOf(org, id)) < L.MAX_STAFF
            // Spec 435: a member slot is a team change; the team's own Team Leader may add people not on the chart.
            : r.action === 'slot' ? canOrg(id) || L.ledCard(org, boxes(), data.me) === id : false;
        pdrag.target = ok ? id : null;
        pdrag.action = ok ? r.action : null;
        if (id !== null) {
            const p = places[id];
            showDrop(ok ? id : null, r.action !== null && !ok && r.action === 'fill' ? "You can't change this box." : r.action === 'slot' && !ok ? L.TEAM_RIGHTS : r.label, p.x + wOf(id) + 12, p.y + 8);
        } else if (inCanvas) {
            const w = toWorld(ev.clientX, ev.clientY);
            showDrop(null, 'Drop on a vacant box or a Team Leader', w.x + 16, w.y + 40);
        } else {
            showDrop(null, null);
        }
    }
    function endPersonDrag() {
        if (!pdrag) return;
        pdrag.chip.remove();
        pdrag.row.classList.remove('moving');
        pdrag = null;
        cv.classList.remove('moving');
        endDragUi();
    }
    function dropPerson() {
        const {person, target, action} = pdrag;
        endPersonDrag();
        if (target === null) return;
        if (action === 'fill') return send('PATCH', '/org-chart/boxes/' + target, {save: true, user_id: person.id}, {done: () => {}});
        if (action === 'slot') return send('PATCH', '/org-chart/boxes/' + target, L.slotBody('member', null, person.id), {done: () => {}});
        send('POST', '/org-chart/boxes', {title: (person.role || staffTitle(target)).slice(0, 80), parent_id: target, add_key: L.newAddKey((a) => crypto.getRandomValues(a)),
            user_id: person.id}, {done: () => {}});
    }
    document.addEventListener('pointermove', (ev) => {
        if (pdrag) return movePerson(ev);
        if (!pending || ev.pointerId !== pending.pid) return;
        const far = Math.hypot(ev.clientX - pending.sx, ev.clientY - pending.sy);
        if (!pending.ready) { if (far > 8) endPending(); return; }
        if (far < SLOP) return;
        startPersonDrag();
        endPending();
        movePerson(ev);
    });
    document.addEventListener('pointerup', () => { endPending(); if (pdrag) dropPerson(); });
    document.addEventListener('pointercancel', () => { endPending(); endPersonDrag(); });
    // A held person on a touch screen drags instead of scrolling the page.
    document.addEventListener('touchmove', (ev) => { if (pdrag || (pending && pending.ready)) ev.preventDefault(); }, {passive: false});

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
            // Spec 419b: a drawn-at-once change (a dropped box's place) is put back when it is refused.
            if (!r.ok && opts.fail) opts.fail();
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
            if (opts.fail) opts.fail();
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
    function ask(title, text, go, label, tone, keep) {
        lastFocus = document.activeElement;
        $('oc-dialog-title').textContent = title;
        $('oc-dialog-text').textContent = text;
        $('oc-dialog-text').hidden = !text;
        $('oc-dialog-keep').textContent = keep || 'Keep it';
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
    $('oc-dialog-x').addEventListener('click', closeDialog);
    $('oc-dialog').addEventListener('click', (ev) => { if (ev.target === $('oc-dialog')) closeDialog(); });
    $('oc-dialog-go').addEventListener('click', () => { if (confirmGo) confirmGo($('oc-dialog-go')); });
    const done = (then) => () => { $('oc-dialog').hidden = true; confirmGo = null; if (then) then(); else reopen(); };

    function askMove(id, parent) {
        const box = byId(id), target = parent === null ? null : byId(parent);
        ask('Move ' + (box ? box.title : 'the box') + ' under ' + (target ? target.title : 'the company (top)') + '?',
            ['The box and every box under it move together. Its old line up is replaced. Who sees which pages follows the new place.',
                L.moveTeamNote(org, boxes(), id, parent)].filter(Boolean).join(' '),
            (b) => send('PATCH', '/org-chart/boxes/' + id, {save: true, parent_id: parent}, {button: b, busyText: 'Moving...', done: done(),
                onHeld: null}), 'Move the box', 'primary');
    }
    // Spec 419b amendment 1: a team-level box dropped on a Team Leader box joins that team as co-leader.
    function askCoLeader(id, target) {
        const q = L.coLeaderQuestion(org, boxes(), id, target, people);
        ask(q.title, q.text, (b) => send('PATCH', '/org-chart/boxes/' + id, {save: true, parent_id: target}, {button: b, busyText: 'Joining...', done: done(),
            onHeld: null}), 'Make co-leader', 'primary');
    }
    // Spec 419: "Delete line": the lower box's line up goes (parent_id null); it stays on the chart, not connected.
    function askDeleteLine(lower) {
        const box = byId(lower);
        if (!box) return;
        const upper = box.parent_id === null ? null : byId(box.parent_id);
        const q = L.deleteLineQuestion(upper ? upper.title : 'its box', box.title);
        // Spec 419b amendment 1: it stays where it is drawn (its place saved in the same write).
        ask(q.title, q.text, (b) => send('PATCH', '/org-chart/boxes/' + lower, L.unlinkBody(lower, places[lower]), {button: b, busyText: 'Deleting...',
            done: done(() => { line = null; drawLines(); reopen(); })}), 'Delete line');
    }

    // ---- the panel: a box, a team, the levels and roles, the history, or a new box ----
    // Spec 419: leaving a box with unsaved changes (close, Escape, another box, the canvas, another panel) asks first.
    function leave(then) {
        if (panel && panel.kind === 'box' && dirtyNow()) {
            return ask('Discard your changes?', 'You changed this box and did not save.', () => {
                $('oc-dialog').hidden = true; confirmGo = null; dirtyNow = () => false; then();
            }, 'Discard', 'danger', 'Keep editing');
        }
        then();
    }
    function pick(id) {
        if (panel && panel.kind === 'box' && panel.id === id) return;
        leave(() => openBox(id));
    }
    function header(title, sub, closeLabel, onClose) {
        return el('div', {class: 'oc-ph'}, [
            el('div', {style: 'min-width:0'}, [el('h2', {text: title}), sub ? el('p', {text: sub}) : null]),
            el('button', {type: 'button', class: 'oc-btn secondary', 'aria-label': closeLabel, onclick: onClose || (() => leave(closePanel))}, icon('x')),
        ]);
    }
    const errorSlot = (inside) => el('div', {class: inside ? '' : 'oc-err', 'data-panel-error': '', hidden: true});
    function showPanel(kind, content) {
        sheet.replaceChildren(...content);
        sheet.hidden = false;
        sheet.setAttribute('aria-label', {levels: 'Levels and roles', add: 'Add a box', team: 'Team', slot: 'Team slot', history: 'History', people: 'People not on the chart'}[kind] || 'Box details');
        sheet.scrollTop = 0;
        cv.dataset.panel = kind;
        drawMap();
    }
    function closePanel() {
        const was = panel;
        panel = null;
        dirtyNow = () => false;
        sheet.hidden = true;
        sheet.replaceChildren();
        delete cv.dataset.panel;
        drawMap();
        if (was && (was.kind === 'box' || was.kind === 'team' || was.kind === 'slot')) world.querySelectorAll('.oc-node.sel').forEach((n) => n.classList.remove('sel'));
        if (history.replaceState && location.hash) history.replaceState(null, '', location.pathname + location.search);
    }
    function reopen() {
        if (!panel) return;
        if (panel.kind === 'box') return byId(panel.id) ? openBox(panel.id, true, panel.edits) : closePanel();
        if (panel.kind === 'team') return byId(panel.id) ? openBox(panel.id, true) : closePanel(); // saved: back to the box
        if (panel.kind === 'slot') return byId(panel.id) ? openBox(panel.id, true) : closePanel(); // spec 435: back to the Team box
        if (panel.kind === 'levels') return openLevels();
        if (panel.kind === 'history') return;
        if (panel.kind === 'people') return panel.draw();
        closePanel();
    }
    function select(id) {
        world.querySelectorAll('.oc-node').forEach((n) => n.classList.toggle('sel', n.dataset.id === id));
    }

    // Spec 419: the box panel. Section "Box" is one form (Title, Under, Level, Person) with ONE "Save", shown only when a
    // field differs from the box, that sends only the changed fields in one write ("Cancel" resets them). A refusal shows
    // above the buttons and the typed values stay. Then the Team section, "Add a box under this one" and "Remove the box".
    function openBox(id, keepView, keep) {
        const box = byId(id);
        if (!box) return;
        // Spec 435: a Team box has its own panel; a slot box (from a link) opens its Team box's slot.
        if (org !== null && L.isTeamCard(org, id)) return openCard(id, keepView, keep);
        const slotAt = org === null ? null : L.slotOf(org, id);
        if (slotAt !== null && byId(slotAt.team)) return openSlot(slotAt.team, slotAt.role, id);
        panel = {kind: 'box', id, edits: {}};
        select(id);
        if (!keepView) centerOn(id);
        const meta = L.metaOf(org, id), mine = canBox(id), organize = canOrg(id);
        // Spec 435: someone in a Team box's slot is changed there (Remove from team), not taken out from another box.
        const persons = L.personChoices(boxes(), id, people, (o) => canBox(o.id) && (org === null || L.slotOf(org, o.id) === null));
        const now = L.boxForm(box, meta.level, persons.current);
        const form = Object.assign({}, now, keep || {});
        // Values typed before a write elsewhere redrew the panel are kept when they are still offered; else the box's own.
        const choose = (sel, value, own) => { sel.value = value; if (sel.value !== value) sel.value = own; };
        const parts = [header(box.title, [L.levelName(org, meta.level), whoText(box)].filter(Boolean).join(' · '), 'Close the box panel')];

        const title = el('input', {class: 'oc-in', value: form.title, maxlength: '80', disabled: !mine, 'data-field': 'title'});
        const under = el('select', {class: 'oc-in', disabled: !mine, 'data-field': 'under'},
            L.underChoices(boxes(), id, people)
                .filter((c) => c.id === (box.parent_id || '') || c.id === form.parent || (c.id === '' ? mine : L.canMoveUnder(boxes(), id, c.id) && canAdd(c.id)))
                .map((c) => el('option', {value: c.id, text: c.label})));
        choose(under, form.parent, now.parent);
        const fields = [
            el('label', {class: 'oc-field'}, ['Title', title]),
            el('label', {class: 'oc-field'}, ['Under', under, mine ? el('span', {class: 'oc-hint', text: "Or drag from a box's bottom dot to this box."}) : null]),
        ];
        let level = null;
        if (org !== null) {
            const levels = organize ? L.levelChoices(org, rights) : org.levels;
            const opts = [el('option', {value: '', text: 'No level'})];
            if (meta.level && !levels.some((l) => l.id === meta.level)) opts.push(el('option', {value: meta.level, text: L.levelName(org, meta.level) || meta.level}));
            level = el('select', {class: 'oc-in', disabled: !organize, 'data-field': 'level'}, opts.concat(levels.map((l) => el('option', {value: l.id, text: l.name}))));
            choose(level, form.level, now.level);
            fields.push(el('label', {class: 'oc-field'}, ['Level', level]));
        }
        const person = el('select', {class: 'oc-in', disabled: !mine, 'data-field': 'person'},
            [el('option', {value: '', text: 'Vacant'}), ...persons.choices.map((c) => el('option', {value: c.value, text: c.label}))]);
        choose(person, form.person, now.person);
        const hint = el('span', {class: 'oc-warn', 'data-person-hint': '', hidden: true});
        fields.push(el('label', {class: 'oc-field'}, ['Person', person, hint]));

        const save = button('primary', 'Save', () => send('PATCH', '/org-chart/boxes/' + id, Object.assign({save: true}, L.saveBody(read(), now, org !== null)),
            {button: save, done: () => openBox(id, true)}));
        const cancel = button('secondary', 'Cancel', () => {
            title.value = now.title; under.value = now.parent; if (level) level.value = now.level; person.value = now.person;
            update();
        });
        const bar = el('div', {class: 'oc-btns', 'data-save-bar': '', hidden: true}, [save, cancel]);
        const read = () => ({title: title.value, parent: under.value, level: level ? level.value : now.level, person: person.value});
        function update() {
            const f = read(), body = L.saveBody(f, now, org !== null);
            panel.edits = {};
            for (const k of Object.keys(f)) if (f[k] !== now[k]) panel.edits[k] = f[k];
            bar.hidden = !(mine && Object.keys(body).length > 0);
            save.disabled = f.title.trim() === '';
            const move = L.personMoveHint(persons.choices, f.person);
            hint.textContent = move || '';
            hint.hidden = move === null;
        }
        for (const field of [title, under, level, person]) if (field) field.addEventListener(field === title ? 'input' : 'change', update);
        dirtyNow = () => mine && Object.keys(L.saveBody(read(), now, org !== null)).length > 0;
        parts.push(section('Box', [...fields, errorSlot(true), bar]));
        update();

        // The Team section: on a box of the team level (or a box that holds or joined a team), Make team and Join an existing
        // team side by side (spec 419b: Join is always offered, greyed with why when there is no team to join), or the team
        // with Edit team / Remove team; on a box in a team, the team it is in.
        if (org !== null) {
            const held = L.heldTeam(org, boxes(), id), inTeam = held === null ? L.teamOf(org, boxes(), id) : null;
            if (L.hasHeader(org, id) && (held !== null || inTeam === null)) {
                const rows = [];
                if (held === null) {
                    rows.push(el('p', {class: 'oc-text', text: 'This box can lead a team. Members are the boxes under it (up to 6).'}));
                    if (organize && L.canMakeTeam(org, boxes(), id, personRoles)) {
                        const joinable = L.joinChoices(org, boxes(), id);
                        rows.push(el('div', {class: 'oc-btns'}, [
                            button('primary', 'Make team', () => leave(() => openTeam(id, 'make')), {'data-make-team': id}),
                            button('secondary', 'Join an existing team', () => leave(() => openTeam(id, 'join')), {'data-join-team': id, disabled: joinable.length === 0}),
                        ]));
                        if (joinable.length === 0) rows.push(el('p', {class: 'oc-hint', 'data-join-none': '', text: 'No team to join yet.'}));
                    }
                } else {
                    const team = L.metaOf(org, held.box_id).team, list = team ? team.pages : [];
                    rows.push(el('div', {style: 'display:grid;gap:8px', 'data-team-summary': ''}, [
                        el('p', {style: 'margin:0;font-size:16px;line-height:24px;font-weight:600;color:#111827;overflow-wrap:anywhere', text: held.name}),
                        el('div', {style: 'display:grid;gap:4px'}, [
                            el('p', {class: 'oc-text', text: 'Pages: ' + (list === 'all' ? 'All pages' : list.length)}),
                            list !== 'all' && list.length > 0 ? el('ul', {class: 'oc-list'}, list.map((name) => el('li', {text: name}))) : null,
                        ]),
                        el('p', {class: 'oc-text', text: 'Members: ' + L.memberCount(org, boxes(), held.box_id) + ' boxes under this box'}),
                        organize ? el('div', {class: 'oc-btns'}, [
                            button('secondary', 'Edit team', () => leave(() => openTeam(id, 'edit')), {'data-edit-team': id}),
                            button('danger', 'Remove team', () => askRemoveTeam(id), {'data-remove-team': id}),
                        ]) : null,
                    ]));
                }
                parts.push(section('Team', rows));
            } else if (inTeam !== null) {
                parts.push(section('Team', [el('p', {class: 'oc-text'}, ['In the team ', el('span', {style: 'font-weight:600', text: teamName(inTeam)}), '.'])]));
            }
        }

        if (canAdd(id) || mine) {
            parts.push(el('div', {class: 'oc-foot'}, [
                canAdd(id) ? el('div', {}, button('secondary', 'Add a box under this one', () => leave(() => openAdd(id)), {'data-add-under': id})) : null,
                mine ? el('div', {}, button('danger', 'Remove the box', () => askRemove(id), {'data-remove-box': id})) : null,
            ]));
        }
        showPanel('box', parts);
    }

    // Spec 435: a Team box's panel. Box: Title and Under with one Save (it holds no person and its level is the team
    // level). Team: its name, pages and slots, Edit team and Remove team (with the rights of a team change; others read
    // it only). Then Remove the box.
    function openCard(id, keepView, keep) {
        const box = byId(id);
        panel = {kind: 'box', id, edits: {}};
        select(id);
        if (!keepView) centerOn(id);
        const mine = canBox(id), organize = canOrg(id), card = L.cardView(org, boxes(), id, people, personRoles);
        const now = L.boxForm(box, null, '');
        const form = Object.assign({}, now, keep || {});
        const parts = [header(box.title, 'Team box · ' + card.leadersLabel + ' · ' + card.membersLabel, 'Close the box panel')];
        const title = el('input', {class: 'oc-in', value: form.title, maxlength: '80', disabled: !mine, 'data-field': 'title'});
        const under = el('select', {class: 'oc-in', disabled: !mine, 'data-field': 'under'},
            L.underChoices(boxes(), id, people)
                .filter((c) => c.id === (box.parent_id || '') || c.id === form.parent || (c.id === '' ? mine : L.canMoveUnder(boxes(), id, c.id) && canAdd(c.id)))
                .map((c) => el('option', {value: c.id, text: c.label})));
        under.value = form.parent;
        if (under.value !== form.parent) under.value = now.parent;
        const read = () => ({title: title.value, parent: under.value, level: '', person: ''});
        const save = button('primary', 'Save', () => send('PATCH', '/org-chart/boxes/' + id, Object.assign({save: true}, L.saveBody(read(), now, false)),
            {button: save, done: () => openBox(id, true)}));
        const cancel = button('secondary', 'Cancel', () => { title.value = now.title; under.value = now.parent; update(); });
        const bar = el('div', {class: 'oc-btns', 'data-save-bar': '', hidden: true}, [save, cancel]);
        function update() {
            const f = read();
            panel.edits = {};
            for (const k of ['title', 'parent']) if (f[k] !== now[k]) panel.edits[k] = f[k];
            bar.hidden = !(mine && Object.keys(L.saveBody(f, now, false)).length > 0);
            save.disabled = f.title.trim() === '';
        }
        title.addEventListener('input', update);
        under.addEventListener('change', update);
        dirtyNow = () => mine && Object.keys(L.saveBody(read(), now, false)).length > 0;
        parts.push(section('Box', [el('label', {class: 'oc-field'}, ['Title', title]), el('label', {class: 'oc-field'}, ['Under', under]), errorSlot(true), bar]));
        update();

        const team = L.metaOf(org, id).team, list = team ? team.pages : [];
        const seatRow = (s) => el('li', {}, button('secondary small', (s.role === 'leader' ? 'Team Leader: ' : 'Member: ') + s.label,
            () => leave(() => openSlot(id, s.role, s.box_id)), {'data-slot': s.role, 'data-slot-box': s.box_id}));
        parts.push(section('Team', [
            el('p', {style: 'margin:0;font-size:16px;line-height:24px;font-weight:600;color:#111827;overflow-wrap:anywhere', 'data-team-summary': '', text: card.name}),
            el('p', {class: 'oc-text', text: 'Pages: ' + (list === 'all' ? 'All pages' : list.length)}),
            list !== 'all' && list.length > 0 ? el('ul', {class: 'oc-list'}, list.map((name) => el('li', {text: name}))) : null,
            el('p', {class: 'oc-text', text: card.leadersLabel}),
            el('ul', {class: 'oc-list', 'data-card-leaders': ''}, card.leaders.filter((s) => s.box_id !== null || !card.leadersFull).map(seatRow)),
            el('p', {class: 'oc-text', text: card.membersLabel}),
            el('ul', {class: 'oc-list', 'data-card-members': ''}, card.members.filter((s) => s.box_id !== null || !card.membersFull).map(seatRow)),
            organize ? el('div', {class: 'oc-btns'}, [
                button('secondary', 'Edit team', () => leave(() => openTeam(id, 'edit')), {'data-edit-team': id}),
                button('danger', 'Remove team', () => askRemoveTeam(id), {'data-remove-team': id}),
            ]) : el('p', {class: 'oc-hint', text: L.ledCard(org, boxes(), data.me) === id ? L.LEADER_MEMBERS_ONLY : L.TEAM_RIGHTS}),
        ]));
        if (mine) parts.push(el('div', {class: 'oc-foot'}, [el('div', {}, button('danger', 'Remove the box', () => askRemove(id), {'data-remove-box': id}))]));
        showPanel('box', parts);
    }

    // Spec 435: one slot of a Team box: pick a person (the people in no box), change them, or Remove from team. Someone in
    // another box is refused by the server with why ("is in the box ..."). Read-only without the rights of a team change,
    // except the owner's rule for the team's own Team Leader: add someone not on the chart as a member, remove a member.
    function openSlot(card, role, slotBox) {
        const box = byId(card);
        if (!box || org === null) return;
        panel = {kind: 'slot', id: card, role, slot: slotBox};
        select(card);
        const organize = canOrg(card), info = L.cardView(org, boxes(), card, people, personRoles);
        const may = L.slotRights(org, boxes(), card, role, slotBox, data.me, organize, people);
        const here = slotBox ? byId(slotBox) : null;
        const roleName = role === 'leader' ? 'Team Leader' : 'Member';
        const back = () => openBox(card, true);
        const parts = [header(roleName + ' slot', info.name + ' · ' + (role === 'leader' ? info.leadersLabel : info.membersLabel), 'Close the slot', back)];
        const choices = may.choices;
        const current = here && here.user_id !== null ? String(here.user_id) : '';
        const pick = el('select', {class: 'oc-in', disabled: !may.pick, 'data-slot-person': ''},
            [current === '' ? el('option', {value: '', text: 'Choose a person'}) : null, ...choices.map((c) => el('option', {value: c.value, text: c.label}))]);
        pick.value = current;
        const save = button('primary', current === '' ? (role === 'leader' ? 'Add leader' : 'Add member') : 'Save',
            () => send('PATCH', '/org-chart/boxes/' + card, L.slotBody(role, slotBox, pick.value), {button: save, done: back}), {disabled: true});
        pick.addEventListener('change', () => { save.disabled = pick.value === '' || pick.value === current; });
        const full = slotBox === null && (role === 'leader' ? info.leadersFull : info.membersFull);
        const rows = [el('label', {class: 'oc-field'}, ['Person', pick]),
            may.pick ? el('p', {class: 'oc-hint', text: organize ? 'People in no box. Someone in another box is taken out of it first.' : 'People not on the chart yet.'}) : null];
        if (full && may.pick) rows.push(refusal(role === 'leader' ? L.leadersFull(info.name) : L.membersFull(info.name)));
        if (may.hint !== null) rows.push(el('p', {class: 'oc-hint', text: may.hint}));
        rows.push(errorSlot(true));
        if (may.pick && !full) rows.push(el('div', {class: 'oc-btns'}, [save, button('secondary', 'Cancel', back)]));
        parts.push(section('Person', rows));
        // Spec 439: a filled slot's Title, the line under the name on the card (empty: the person's role shows).
        const named = L.slotTitle(org, boxes(), card, role, slotBox, data.me, organize);
        if (named.show) {
            const title = el('input', {class: 'oc-in', value: named.value, maxlength: String(L.MAX_TITLE), disabled: !named.edit, 'data-slot-title': '', placeholder: 'No title: the role shows'});
            const saveTitle = button('primary', 'Save', () => send('PATCH', '/org-chart/boxes/' + card, L.slotTitleBody(role, slotBox, title.value),
                {button: saveTitle, done: () => openSlot(card, role, slotBox)}), {disabled: true, 'data-save-slot-title': ''});
            title.addEventListener('input', () => { saveTitle.disabled = title.value.trim() === named.value.trim(); });
            parts.push(section('Title', [el('label', {class: 'oc-field'}, ['Title', title]),
                named.edit ? el('p', {class: 'oc-hint', text: 'Shown under the name. Leave it empty to show the role.'}) : null,
                named.hint !== null && named.hint !== may.hint ? el('p', {class: 'oc-hint', text: named.hint}) : null,
                named.edit ? el('div', {class: 'oc-btns'}, [saveTitle]) : null]));
        }
        if (may.remove) {
            parts.push(el('div', {class: 'oc-foot'}, [el('div', {}, button('danger', 'Remove from team', () => {
                const q = L.slotRemoveQuestion(org, boxes(), card, slotBox, people);
                ask(q.title, q.text, (b) => send('PATCH', '/org-chart/boxes/' + card, L.slotBody(role, slotBox, null), {button: b, busyText: 'Removing...', done: done(back)}), 'Remove from team');
            }, {'data-remove-slot': slotBox}))]));
        }
        showPanel('slot', parts);
    }

    // Spec 419b: a box with a person in it can be removed too: the person goes back to People not on the chart; the boxes
    // directly under it move up to its boss (or become not connected); a team it holds alone goes.
    function askRemove(id) {
        const q = L.removeQuestion(org, boxes(), id, people);
        ask(q.title, q.text, (b) => send('DELETE', '/org-chart/boxes/' + id, {}, {button: b, busyText: 'Removing...', done: done(closePanel)}), 'Remove the box');
    }

    function askRemoveTeam(id) {
        // Spec 435: on a Team box, Remove team takes the Team box away with its slots (as Remove the box).
        if (L.isTeamCard(org, id)) {
            const q = L.removeQuestion(org, boxes(), id, people);
            return ask('Remove the team ' + teamName(id) + '?', q.text,
                (b) => send('PATCH', '/org-chart/boxes/' + id, {team: null}, {button: b, busyText: 'Removing...', done: done(closePanel)}), 'Remove team');
        }
        const held = L.heldTeam(org, boxes(), id);
        ask('Remove the team ' + (held ? held.name : '') + '?', 'The boxes stay. Its pages are in no team until another team takes them.',
            (b) => send('PATCH', '/org-chart/boxes/' + id, {team: null}, {button: b, busyText: 'Removing...', done: done(() => openBox(id, true))}), 'Remove team');
    }

    // Spec 419: Make team / Edit team: only the Team Leader (the box it is made on) and the team's pages; the name defaults
    // to the leader's name. Members are the boxes under the Team Leader's box (up to 6), not picked here. "Join an existing
    // team" makes this box a second Team Leader of a team. The server checks the limits and says why it refuses.
    function openTeam(id, mode) {
        const box = byId(id);
        if (!box || org === null) return;
        panel = {kind: 'team', id, mode};
        select(id);
        const held = L.heldTeam(org, boxes(), id), lead = held ? held.box_id : id;
        const team = held ? L.metaOf(org, lead).team : null;
        const leader = L.leaderLabel(box, who(box));
        const back = () => openBox(id, true);
        const parts = [header(mode === 'join' ? 'Join an existing team' : mode === 'edit' ? 'Edit team' : 'Make team', L.isTeamCard(org, id) ? 'Team box' : 'Team Leader: ' + leader, 'Close the team form', back)];

        if (mode === 'join') {
            const joinable = L.joinChoices(org, boxes(), id);
            const pickTeam = el('select', {class: 'oc-in', 'data-join-select': ''}, joinable.map((c) => el('option', {value: c.box_id, text: c.label})));
            const join = button('primary', 'Join team', () => saveTeam(box, {join: pickTeam.value}, false, join), {disabled: joinable.length === 0});
            parts.push(section('Team', [el('label', {class: 'oc-field'}, ['Team', pickTeam]),
                el('p', {class: 'oc-hint', text: 'This box becomes a second Team Leader of the team. A team has at most 2.'}),
                errorSlot(true), el('div', {class: 'oc-btns'}, [join, button('secondary', 'Cancel', back)])]));
            showPanel('team', parts);
            return;
        }

        const names = L.teamNames(org);
        const picked = L.teamKeys(team, pages);
        const name = el('input', {class: 'oc-in', value: team ? team.name : leader, maxlength: '80', 'data-team-name': ''});
        const canAll = rights.org === 'all';
        const all = el('input', {type: 'checkbox', checked: !!team && team.pages === 'all'});
        const query = el('input', {type: 'search', class: 'oc-in', placeholder: 'Search pages', 'aria-label': 'Search pages', style: 'flex:1;width:auto;min-width:10rem'});
        const count = el('span', {style: 'font-size:14px;color:#4b5563', 'aria-live': 'polite'});
        const list = el('ul', {class: 'oc-pages', 'aria-label': 'Pages of the company', 'data-page-list': ''});
        const moving = el('p', {class: 'oc-warn'});
        const shown = () => L.pageRows(pages, query.value, lead, picked, names);
        const pickBlock = el('div', {style: 'display:grid;gap:8px'}, [
            el('div', {style: 'display:flex;flex-wrap:wrap;align-items:center;gap:8px'}, [query, count]),
            el('div', {class: 'oc-btns'}, [
                button('secondary', 'Select shown', () => { shown().forEach((r) => picked.add(r.page.key)); draw(); }),
                button('secondary', 'Clear shown', () => { shown().forEach((r) => picked.delete(r.page.key)); draw(); }),
            ]),
            list, moving,
        ]);
        const save = button('primary', 'Save team', () => saveTeam(box, L.teamBody(name.value, canAll && all.checked, picked), false, save));
        function draw() {
            const rows = shown();
            count.textContent = picked.size + ' selected of ' + pages.length;
            list.replaceChildren(...rows.map((row) => {
                const cb = el('input', {type: 'checkbox', checked: row.selected});
                cb.addEventListener('change', () => { if (cb.checked) picked.add(row.page.key); else picked.delete(row.page.key); draw(); });
                return el('li', {}, el('label', {}, [cb, el('span', {style: 'min-width:0;overflow-wrap:anywhere'}, [
                    row.page.name,
                    row.heldBy !== null ? el('span', {class: 'oc-held', text: 'in team ' + row.heldBy}) : null,
                    row.page.facebook_page_id === null ? el('span', {class: 'oc-nofb', text: 'no Facebook id'}) : null,
                ])]));
            }));
            if (!rows.length) list.append(el('li', {class: 'none', text: query.value.trim() ? 'No page matches.' : 'No pages.'}));
            const heldCount = L.heldElsewhere(pages, picked, lead).length;
            moving.textContent = heldCount === 0 ? '' : (heldCount === 1 ? '1 page is' : heldCount + ' pages are') + ' in another team: saving asks to move ' + (heldCount === 1 ? 'it.' : 'them.');
            moving.hidden = heldCount === 0;
            pickBlock.hidden = canAll && all.checked;
            save.disabled = name.value.trim() === '';
        }
        query.addEventListener('input', draw);
        name.addEventListener('input', draw);
        all.addEventListener('change', draw);
        draw();
        parts.push(
            section('Team', [el('label', {class: 'oc-field'}, ['Team name', name])]),
            section('Pages', [canAll ? el('label', {class: 'oc-check'}, [all, 'All pages (includes pages added later)']) : null, pickBlock,
                el('p', {class: 'oc-hint', 'data-members-note': '', text: L.isTeamCard(org, id) ? 'Its Team Leaders (up to 2) and members (up to 6) are picked in its slots.'
                    : "Team members are the boxes under the Team Leader's box. Add boxes under it to add members (up to 6)."})]),
            section('Commission (off)', [el('ul', {class: 'oc-lines-list', 'data-commission': ''},
                L.commissionLines(held && held.commission ? held.commission.rules : null, held ? held.leaders.length : 1).map((text) => el('li', {text})))]),
            el('div', {class: 'oc-foot'}, [errorSlot(true), el('div', {class: 'oc-btns'}, [save, button('secondary', 'Cancel', back)])]),
        );
        showPanel('team', parts);
    }
    // Pages another team holds come back as pages_held: the server's sentence, then "Move them" sends confirm_move. Saved:
    // the box's panel again.
    function saveTeam(box, body, confirm, btn) {
        const after = () => openBox(box.id, true);
        send('PATCH', '/org-chart/boxes/' + box.id, Object.assign({team: body}, confirm ? {confirm_move: true} : {}), {
            button: btn,
            done: confirm ? done(after) : after,
            onHeld: (message) => ask('Move the pages to this team?', message, (b) => saveTeam(box, body, true, b), 'Move them', 'primary'),
        });
    }

    // The levels (highest first) and the roles: each role's level and "Sees all pages"; read-only for anyone but the CEO
    // and the Owner.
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
        // Spec 419: one row per role of the site (roles_see_all) with "Sees all pages" (fixed and ticked for the Owner and
        // the CEO); the level select only for the roles of the role map. The role map offers the levels as saved: a level
        // added here has no id until "Save levels".
        const seeRows = Array.isArray(org.roles_see_all) ? org.roles_see_all : null;
        const ticked = {};
        const roleParts = [el('p', {class: 'oc-hint', text: 'A role with no level keeps seeing every page. The Owner sits above every level.'}),
            seeRows ? el('p', {class: 'oc-hint', 'data-sees-all-help': '', text: "Sees all pages: with Page access follows the org chart on, people with this role see every page's data. Without it they see only their team's pages. It never opens screens."}) : null,
            el('ul', {class: 'oc-role-rows', 'data-role-rows': ''}, L.roleNames(org).map((role) => {
                const row = seeRows ? seeRows.find((r) => r.role === role) || null : null;
                let pick = null;
                if (role in roles) {
                    pick = el('select', {class: 'oc-in', 'aria-label': 'Level of ' + role, disabled: !editable},
                        [el('option', {value: '', text: 'No level'}), ...org.levels.map((l) => el('option', {value: l.id, text: l.name}))]);
                    pick.value = roles[role] || '';
                    pick.addEventListener('change', () => { roles[role] = pick.value === '' ? null : pick.value; });
                }
                let tick = null;
                if (row !== null) {
                    tick = el('input', {type: 'checkbox', checked: row.fixed || row.sees_all, disabled: !editable || row.fixed, 'data-sees-all': role});
                    tick.addEventListener('change', () => { ticked[role] = tick.checked; });
                }
                return el('li', {'data-role-row': role}, [el('span', {class: 'oc-role-name', text: role}), el('div', {class: 'oc-role-ctl'}, [
                    pick || el('span', {class: 'none', text: 'No level'}),
                    tick ? el('label', {}, [tick, 'Sees all pages']) : null,
                ])]);
            }))];
        if (editable) {
            const saveRoles = button('primary', 'Save roles', () => send('PUT', '/org-chart/roles',
                Object.assign({roles}, seeRows ? {see_all: L.seeAllChanges(seeRows, ticked)} : {}), {button: saveRoles}));
            roleParts.push(el('div', {}, saveRoles));
        }
        const parts = [header('Levels and roles', 'Highest first. The top level sees every page; levels between it and the team level are managers.', 'Close levels and roles'),
            errorSlot(), section('Levels', levelParts), section('Roles', roleParts)];
        const access = editable ? accessSection() : null;
        if (access) parts.splice(2, 0, access);
        if (!editable) parts.push(el('p', {style: 'margin:0;padding:12px 16px;border-top:1px solid #e5e7eb;font-size:14px;color:#4b5563', text: 'Only the CEO and the Owner change levels and roles.'}));
        showPanel('levels', parts);
    }

    // Spec 419: the history of the chart and the roles, read when the panel opens and when the filter changes; newest
    // first. The server decides which rows this person sees; a 403 hides "History".
    let historyRead = 0;
    function openHistory() {
        panel = {kind: 'history'};
        select(null);
        const filter = el('select', {class: 'oc-in', 'aria-label': 'Show changes', 'data-history-filter': ''},
            L.HISTORY_KINDS.map((k) => el('option', {value: k.kind, text: k.label})));
        const out = el('div', {class: 'oc-hist', 'data-history': ''});
        async function load() {
            const id = ++historyRead;
            out.replaceChildren(el('p', {class: 'oc-muted', text: 'Reading the history…'}));
            let rows = null, message = 'The history could not be read. Try again.';
            try {
                const r = await fetch(L.historyUrl(filter.value), {headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}});
                const j = await r.json().catch(() => ({}));
                if (r.status === 403) $('oc-history-open').hidden = true;
                if (r.ok && Array.isArray(j.history)) rows = j.history; else if (j.message) message = j.message;
            } catch (e) { /* the sentence below */ }
            if (id !== historyRead) return;
            if (rows === null) return out.replaceChildren(refusal(message));
            if (rows.length === 0) return out.replaceChildren(el('p', {class: 'oc-muted', text: 'No changes yet.'}));
            out.replaceChildren(el('ol', {'data-history-rows': ''}, rows.map((row) => {
                const change = L.historyChange(row);
                return el('li', {'data-history-row': ''}, [
                    el('p', {class: 'lbl', text: row.label}),
                    row.subject ? el('p', {class: 'subj', text: row.subject}) : null,
                    change ? el('p', {class: 'chg', text: change}) : null,
                    el('p', {class: 'who', text: (row.actor || 'Someone') + (row.at ? ' · ' + L.historyTime(row.at) : '')}),
                ]);
            })));
        }
        filter.addEventListener('change', load);
        showPanel('history', [header('History', null, 'Close the history'), section('Show', [filter]), out]);
        load();
    }

    // A new box: at the top ("Add a box") or under a box ("+", "Add a box under this one").
    function openAdd(parent) {
        panel = {kind: 'add', parent};
        select(null);
        let key = L.newAddKey((a) => crypto.getRandomValues(a));
        const under = parent === null ? null : byId(parent);
        const title = el('input', {class: 'oc-in', 'aria-label': 'New box title', placeholder: 'For example: Sales Lead, or Team 2', maxlength: '80'});
        // Spec 435: first the kind: a Person box (as before) or a Team box (named "Team <n>", no pages yet: as Make team;
        // greyed with why where a Team box can't go).
        const kinds = L.addKinds(org, boxes(), rights, parent);
        let kind = 'person';
        const teamTitle = L.defaultTeamName(org, boxes());
        const kindWhy = el('p', {class: 'oc-hint', 'data-kind-why': '', hidden: true});
        const kindRow = el('div', {class: 'oc-btns', role: 'radiogroup', 'aria-label': 'Kind of box'}, kinds.map((k) => {
            const radio = el('input', {type: 'radio', name: 'oc-add-kind', value: k.kind, checked: k.kind === 'person', disabled: k.disabled, 'data-add-kind': k.kind});
            radio.addEventListener('change', () => {
                kind = radio.value;
                if (kind === 'team' && title.value.trim() === '') title.value = teamTitle;
                if (kind === 'person' && title.value === teamTitle) title.value = '';
                add.disabled = title.value.trim() === '';
                add.textContent = kind === 'team' ? 'Add Team box' : 'Add box';
            });
            return el('label', {class: 'oc-check', title: k.why}, [radio, k.label]);
        }));
        const teamWhy = kinds.find((k) => k.kind === 'team');
        if (teamWhy && teamWhy.why) { kindWhy.textContent = 'Team: ' + teamWhy.why; kindWhy.hidden = false; }
        const add = button('primary', 'Add box', () => send('POST', '/org-chart/boxes', kind === 'team' ? L.teamBoxBody(title.value, parent, key) : {title: title.value, parent_id: parent, add_key: key},
            {button: add, busyText: 'Adding…', done: () => { key = L.newAddKey((a) => crypto.getRandomValues(a)); if (parent) openBox(parent, true); else closePanel(); }}), {disabled: true});
        title.addEventListener('input', () => { add.disabled = title.value.trim() === ''; });
        title.addEventListener('keydown', (ev) => { if (ev.key === 'Enter' && !add.disabled) add.click(); });
        showPanel('add', [header('Add a box', 'Under ' + (under ? under.title : 'the company (top)'), 'Close'),
            section('Kind', [kindRow, kindWhy]),
            section('Title', [title, errorSlot(true), el('div', {}, add)])]);
        title.focus();
    }

    // Spec 419b: "People not on the chart": search, then drag a person onto a vacant box or a Team Leader.
    function openPeople() {
        panel = {kind: 'people'};
        select(null);
        const query = el('input', {type: 'search', class: 'oc-in', placeholder: 'Search people', 'aria-label': 'Search people', 'data-people-search': ''});
        const list = el('ul', {class: 'oc-people', 'aria-label': 'People not on the chart', 'data-people-list': ''});
        const count = el('span', {class: 'oc-count', 'data-people-count': ''});
        panel.draw = () => {
            const all = L.peopleRows(peopleList(), boxes(), ''), rows = L.peopleRows(peopleList(), boxes(), query.value);
            count.textContent = String(all.length);
            list.replaceChildren(...rows.map((p) => {
                const row = el('li', {class: 'oc-person', 'data-person': String(p.id)}, [
                    el('span', {class: 'oc-av', style: 'background:' + p.color, 'aria-hidden': 'true', text: p.initials}),
                    el('span', {style: 'min-width:0;flex:1'}, [el('b', {text: p.name}), p.role ? el('small', {text: p.role}) : null]),
                    el('span', {class: 'oc-grip', 'aria-hidden': 'true'}, icon('grip')),
                ]);
                row.addEventListener('pointerdown', (ev) => personDown(ev, p, row));
                return row;
            }));
            if (!rows.length) list.append(el('li', {class: 'oc-muted', style: 'padding:8px 10px', text: all.length ? 'No one matches.' : 'Everyone is on the chart.'}));
        };
        query.addEventListener('input', panel.draw);
        showPanel('people', [
            el('div', {class: 'oc-ph', style: 'border-bottom:0'}, [
                el('h2', {style: 'display:flex;align-items:center;gap:8px'}, ['People not on the chart', count]),
                el('button', {type: 'button', class: 'oc-btn secondary', 'aria-label': 'Close people not on the chart', onclick: closePanel}, icon('x')),
            ]),
            el('p', {class: 'oc-people-help'}, [
                el('span', {class: 'oc-desk', text: 'Drag a person onto a vacant box, or onto a Team Leader to add them to the team.'}),
                el('span', {class: 'oc-phone', text: 'Hold a person, then drag onto a vacant box or a Team Leader.'}),
            ]),
            el('div', {style: 'padding:12px 16px 4px;border-top:1px solid #e5e7eb'}, query),
            list,
        ]);
        panel.draw();
    }

    $('oc-add').addEventListener('click', () => leave(() => openAdd(null)));
    $('oc-people-open').addEventListener('click', () => leave(openPeople));
    // Spec 419b: "Tidy up": every box this person may move goes back to the automatic layout (asked first).
    $('oc-tidy').addEventListener('click', () => leave(() => ask(L.TIDY_QUESTION.title, L.TIDY_QUESTION.text,
        (b) => send('PUT', '/org-chart/layout', {reset: true}, {button: b, busyText: 'Tidying...', done: done()}), 'Tidy up', 'primary', 'Cancel')));
    $('oc-levels-open').addEventListener('click', () => leave(openLevels));
    $('oc-history-open').addEventListener('click', () => leave(openHistory));
    $('oc-reload').addEventListener('click', () => location.reload());
    document.addEventListener('keydown', (ev) => {
        if (ev.key !== 'Escape') return;
        if (!$('oc-dialog').hidden) closeDialog();
        else if (pdrag || drag) { endPending(); endPersonDrag(); if (drag && drag.kind !== 'pinch') cancelDrag(); }
        else if (line !== null) clearLine();
        else if (panel) leave(closePanel);
    });
    // Leaving the page with an unsaved box asks first (the browser's own question).
    window.addEventListener('beforeunload', (ev) => { if (panel && panel.kind === 'box' && dirtyNow()) { ev.preventDefault(); ev.returnValue = ''; } });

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
