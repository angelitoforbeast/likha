# 413 Org chart canvas on the site's /org-chart, same UI as the bot's

Base: `411` head `acbba6d7` merged with `130dae54` (spec 410). Work branch: `feat/413-org-chart-canvas`.
Save this text as `docs/specs/413-org-chart-canvas.md` in your first commit; fill `docs/specs/413-org-chart-canvas.result.md` at the end.

## Why

The owner's rule: any screen built on the bot (incepxionbot) also exists on this site with the same UI, released together. The bot's spec 104 replaces its chart forms with a canvas "like the flow builder, easy to arrange": boxes and lines, drag a box under another, "+" to add a child, click a box for a side panel (title, level, person, team pages), a Levels and roles panel. This site's `/org-chart` (spec 379/389, `OrgChartPageController`, `resources/views/org-chart/index.blade.php`) is still forms. Build the same canvas here, on this site's own data and write routes (spec 389 web routes and the spec 411 logic), so both screens look and behave the same.

## Reference (read, never edit)

- The bot's 104 build: `C:/mira/mira/projects/forbeast-wt104` branch `feat/104-org-chart-canvas`: `resources/js/components/org-chart/` (`org-canvas.tsx`, `box-panel.tsx`, `team-editor.tsx`, `levels-panel.tsx`), `resources/js/lib/org-canvas.ts` (the layout: tidy top-down tree, parent centred over children, 4+ leaf boxes under one box stacked in one column), `test/builder/org-canvas.test.mjs`, and its result `docs/specs/104-org-chart-canvas.result.md` (every behaviour and text).
- Its screenshots: `C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/scratchpad/shots104/`. Match them: node look, badges, lines, side panel, picker, levels panel, phone bottom sheet.
- This site's own flow editor (`resources/views/chatbot/editor.blade.php`): plain JS canvas with SVG wires, pan, zoom, minimap. Reuse its approach and code style for the canvas (no React, no new npm dependency); the result must look like the bot's screenshots.

## What to build

1. `/org-chart` becomes the canvas (same route, same access as today: CEO, Admin, Manager per spec 389). Everything the forms do today stays possible from the canvas and its panels; remove the old forms.
2. Same behaviours and texts as the bot's 104: drag a box onto another (or draw from its bottom handle) asks "Move X under Y?" then saves; a drop that changes nothing snaps back; "+" adds a child; "Add a box" and "Levels and roles" buttons; box panel (Rename, Under, Level, Person Fill/Move/Empty, Team with the page picker for team-level boxes, Add a box under this one, Remove); the team pages picker (all pages from spec 411's list, including pages without a Facebook id, "in team X", "no Facebook id", search, select shown/clear shown, All pages for top level and owners, `pages_held` confirm then move); Levels and roles panel (rename, up/down, remove rules, team level, add, role map). Controls hidden where the person can't use them; the server's answer is the rule.
3. Writes go to the same services the identity API of spec 411 uses (no second set of rules): stale version → "Someone else changed the chart. Reload."; refusals show the site's own sentence.
4. Phone (390 px): canvas pans and zooms; the panel becomes a bottom sheet.

## Constraints

- Site repo only. No migrations, no new npm dependency, no CDN script.
- Names, titles and page names are untrusted text: set as text, never as HTML.
- Page labels, buttons and errors in English.
- Commit messages: no attribution lines, no personal names; the spec number is allowed. Never bare `git stash`. Never open `.env`.
- Risk tier: medium-high (who sees which pages).

## Done when

1. Feature tests: the page renders the canvas data for each role; each write (move, add, remove, rename, level, person, team with `pages_held` and `confirm_move`, levels, roles) works and refuses as the identity API does; stale version.
2. Screenshots at 1440 and 390 of the canvas, the box panel, the team pages picker and the levels panel, with the same seeded chart as the bot's screenshots (20 boxes, levels, three teams), into `C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/scratchpad/shots413/`, plus a short side-by-side note of any visible difference from the bot's screenshots.
3. The full test suite adds no new failures against the base (runner: `bash C:/tools/likha-prun.sh <worktree> <outdir> 12`; known failures: ExampleTest, ItemTableFitScriptTest, SequencePoolThroughputTest, AstraReplayCommandTest, MarketingSummaryPerfTest S_395_1/S_395_3, Read395PinTest data-marketing/daily-ceo, and timing tests under parallel load). `npm run build` passes.

## Budget

Large job. Two attempts per failing step, then stop and report.
