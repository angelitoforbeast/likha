# 413 Org chart canvas on the site's /org-chart: result

Branch `feat/413-org-chart-canvas`, from d3cb7de2 (411 merged with 410), with the 411 release 17b0dbb0 (amendment 3 and 410) merged in. Nothing pushed, merged or deployed. No
migration, no new table, no new npm dependency, no CDN script added (the layout's existing Tailwind, Alpine and Font
Awesome tags are unchanged; the page itself uses none of them for the canvas).

Commits: 59848aa3 (spec), 0e5dc2bf (tests and the rules library), 54df2903 (the canvas page), 4012475a (opening zoom
and larger box text, from the coordinator's note), a89d76c1 (this file), 26e44feb (merge of the 411 release 17b0dbb0,
with the page access switch kept on the canvas page), fdee16a7 (the bot's readable zoom on opening and on a chosen box,
box spacing as the bot's), c5183e6b (the switch moved into the Levels and roles panel, boxes 264 px), then this update.

## What changed

- `resources/views/org-chart/index.blade.php`: the old Alpine forms are gone; `/org-chart` is a canvas in the site's
  flow-editor way (plain JS, boxes as positioned elements in a transformed layer, SVG lines, pointer pan, wheel and
  pinch zoom, minimap). Same route, same access (CEO, Owner, Admin, Manager as in 389; staff 404). Every name, title,
  team and page name is set with `textContent`/`createTextNode`; the data comes in one `<script type="application/json">`
  (`@json`, so `<` is escaped). No `innerHTML`, `insertAdjacentHTML`, `document.write` or `eval` (a test checks).
- `public/js/org-chart-lib.js` (new, plain browser script, `window.OrgChartLib`): the bot's `lib/org-canvas.ts` rules
  ported: layout (264 x 120 as the bot's now, gaps 32/80, a parent with 4+ leaf children stacks them in one column), moves (never under
  itself or below itself, only as a change), drop target, rights (all / strictly below the own box / none), level
  choices, team picker rows and body, levels panel rows and body, people helpers, the opening view and the zoom for a
  chosen box.
- `app/Http/Controllers/OrgChartPageController.php`: the page gets `pages` (`TeamPages::pickerList`, spec 411's list,
  pages without a Facebook id included) and `rights` `{boxes, org, levels, below, level}` worked out by `ChartEditor`
  (what the person may change; the server still decides every write). Write routes and answers unchanged.
- Writes go through the routes the page already had, which call `OrgChartStore` + `ChartEditor`, the same services as
  the identity API. A 409 shows "Someone else changed the chart. Reload." with a Reload button and keeps what was
  typed; a refusal shows the site's own sentence (`message`) in the panel, or above the canvas.
- Spec 411 amendment 3 kept on the canvas page (the merge's one conflict): "Page access follows the org chart", the same
  title and sentence, at the top of the Levels and roles panel with an On/Off state, for the CEO and the Owner only. Its
  markup is a `<template>` the server renders for them alone (an Admin's or a Manager's page doesn't contain it), the
  switch sends `PUT /org-chart/page-access` {on} and shows the server's sentence on a refusal; the server still checks.
  First built as a card above the canvas (26e44feb); moved into the panel (c5183e6b) because the card pushed the canvas's
  bottom controls below the fold at 1440 x 900.
- Tests updated for the new page (texts only): `SiteIdentity/OrgChartPageTest` D_5/D_6, `Org389/OrgChartPageTeamsTest`
  (two), `Org411/PagesWithoutFacebookIdTest` (the label is now "no Facebook id", as the bot's).

## Behaviours matched with the bot's 104

- Drag a box onto another: "Move X under Y?" / "The box and every box under it move together. Who sees which pages
  follows the new place." / "Keep it", "Move the box"; then saves. A drop on itself, below itself, on its own parent or
  on nothing snaps back with no question. Drawing from a box's bottom "+" to another box moves that box under it.
- "+" under a box adds a child; "Add a box" (top bar) adds at the top of the chart ("Under the company (top)"); "Levels and roles".
- Box panel: Title + Rename; Under + Move under ("Or drag the box onto another box on the chart."); Level + Set level;
  Person: Fill (people in no box), "Move this person to…" + Move person, Empty the box ("Take X out of Y?"); Team (only
  on a team-level box): Team name, "All pages (includes pages added later)" (only the top: CEO/Owner), Search pages,
  "N selected of M", Select shown / Clear shown, each page with "in team X" and "no Facebook id", Save team / Remove
  team, `pages_held` → the server's sentence + "Move them" (sends `confirm_move`); Add a box under this one; Remove the
  box ("Remove the box X?").
- Levels and roles panel: rename, Up/Down, Remove (off while a box or role uses the level), Team level radio, New level
  name + Add level, Save levels; Roles and levels with one select per role, Save roles; others see the levels read-only
  with "Only the CEO and the Owner change levels and roles."
- Controls a person can't use are not shown or are off: an Admin edits boxes but not teams or levels; a Manager drags
  and edits only strictly below their own box and gives only levels below their role's level.
- Zoom in / Zoom out / Fit to screen, minimap (from 768 px), pan, wheel and pinch zoom; Escape closes; `#box-<id>` opens
  that box (391's link from the accounts screen).
- Phone (390 px): the canvas pans and zooms with the finger, toolbar labels become icons, the panel is a bottom sheet
  (75svh, scrolls).
- Opening view, ported from the bot's `openingView` (`lib/org-canvas.ts`, 4b013055): the chart opens fitted (the canvas
  less 15% each side, never above 100%) only while the smallest box text stays 12 px or more on screen
  (`READABLE_ZOOM` = 12 / 14); otherwise at that zoom on the first-row box nearest the chart's middle, centred across,
  72 px from the top. Fit to screen still shows the whole chart.
- Choosing a box (click, a panel, `#box-<id>`) centres it at `READABLE_ZOOM` or more (`focusZoom`), as the bot's.
- Box card as the bot's: 264 px wide; title and person 16/24 px, level badge, team line and "No team yet" 14/20 px; the
  rows spread over the card's height (the bot's grid), so a box with no team line has the gap between title and person.

## Screenshots and side-by-side differences

`C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/2fb52c53-4be0-43eb-aa8a-499578a21e95/scratchpad/shots413/`:
canvas-wide-1440, box-panel-wide-1440, team-pages-picker-1440, levels-panel-1440, page-access-on-1440 (the switch
turned on, then off again), move-confirm-1440, canvas-phone-390, box-panel-phone-390, team-pages-picker-phone-390,
levels-panel-phone-390. Re-taken after the merge and this pass.

Seeded as the bot's shots (made-up people and pages, scratch SQLite, local PHP server, headless Chrome): 20 boxes,
levels CEO / Manager / Team Leader (team level) / Staff, teams Glow (3 pages), Kusina (2), Bahay (All pages, vacant
leader), 9 pages of which Lakad Shoes and Sapatos Outlet have no Facebook id, two people in no box. Requests to other
hosts never left the computer: Tailwind's CDN was answered with the site's own built CSS, unpkg and cdnjs with empty
files. Against the bot's re-taken shots104 (with its readable zoom), the canvas and the box panel at 1440 now match to
a few pixels: same opening zoom and position, same box size, text and spacing.

Visible differences from shots104:
1. Layout around the page (not this page): the site's own sidebar (the CEO's full nav, no icons) and header; icons from
   Font Awesome are blank in the shots because cdnjs was not reached, which also leaves the phone header without its
   menu and search icons. The local disk's storage banner was swapped for the spacer it stands in for.
2. Team pages picker: pages that Bahay holds through "All pages" show "in team Bahay"; the bot shows nothing on them.
   It's the site's own holder data (`TeamPages::pickerList`), and picking one does get the `pages_held` question.
3. "Page access follows the org chart" at the top of the Levels and roles panel (site only: the switch is the site's).
4. "Not in a box" list under the canvas: "Active people of the company who are in no box yet. Put them in a box from
   the box's panel." Kept; the bot gets it too.
5. No animated moves (the bot animates boxes for 150 ms after a change).
6. The panel shots press Fit to screen before clicking Ana's box (it is off screen at the opening zoom); the box is then
   centred at the readable zoom, as on the bot.
## Tests

Full suite with `C:/tools/likha-prun.sh ... 12` (base: a `git archive` of d3cb7de2 with its own copy of vendor; a first
try with vendor linked to this worktree ran this worktree's code and was thrown away).

| Run | Units | Tests | Failures |
| --- | --- | --- | --- |
| Base d3cb7de2 | 419 | 11,168 | 10 |
| Head 4012475a | 420 | 11,174 | 11 |

Failing in both (known): ExampleTest, ItemTableFitScriptTest, SequencePoolThroughputTest BP_2_H,
AstraReplayCommandTest S_31_3, AstraAddressRulesTest S_26_18, MarketingSummaryPerfTest S_395_1 and S_395_3,
Read395PinTest data-marketing and daily-ceo.
Base only: CompanyMove FreezeSentinelTest (passes on head).
Head only, both under parallel load and both pass alone on head: Chatblast BigBroadcastTest S_167_1 (timing; 10 tests
OK alone) and TestFromAdTest S_217_4_1 (a `tempnam()` "file created in the system's temporary directory" warning from
the runner's temp folder; 4 tests OK alone). Neither touches the org chart.
No new failure from this work.

After the merge and the second pass (head c5183e6b; the full suite was not run again):

| Group | Tests | Result |
| --- | --- | --- |
| `Org389`, `Org411`, `Org413`, `Google391` | 85 | OK, 1,828 assertions |
| `SiteIdentity` | 168 | OK, 5,512 assertions |
| `SiteRead/Pages` | 108 | OK, 1,645 assertions |
| `tests/js/org-chart.test.cjs` (node) | 12 | pass |
| `npm run build` | | passes |

New: `tests/Feature/Org413/OrgChartCanvasTest.php` (7 tests, 302 assertions: data per role, texts, no old form, no
canvas for an unreadable chart, text never HTML, every write, refusals identical to the identity API, stale 409, the page
access switch for the CEO and the Owner only, the node tests) and `tests/js/org-chart.test.cjs` (12 node tests).

## Not done, and decisions

- No separate pages route: the pages come with the page and are refreshed from each write's answer.
- Team section only on a team-level box (the old page let any box without a level "Make a team"); set the level first.
- Level choices for a Manager follow the role's level (the site's rule), where the bot looks at the box's level.
- A deactivated person shows "Vacant (left)".
- People and Roles links go to `/owner/users` (people managers) and `/roles/index` (CEO/Owner).
- Opening a box keeps box text at 12 px or more (done, as the bot's).
- The page access switch sits in the Levels and roles panel rather than above the canvas (the coordinator's call left to
  me); say if it should be a card above the canvas instead (26e44feb has that version).
