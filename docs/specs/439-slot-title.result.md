# 439 — Result

Branch `feat/439-slot-title`, from e089e17e. No migration, no new table, no new setting row, no new API field in the
org part: the title lives on the slot box, as every box title.

## Storage
- A slot's title is its box's `title` (1 to 80 characters, trimmed, no line breaks or control characters: the rule of
  every box title, `OrgChart::TITLE`).
- No title (the field saved empty or only spaces) is kept as `"no_title": true` in the slot's meta
  (`org.boxes.<slot>`, beside `slot`), while the box keeps a stored title: its level's name (`Team Leader`,
  `Marketing Staff`), what a new slot gets. Why not an empty stored title: every version before 439 refuses an empty box
  title when it reads the chart, so a way back would make that company's chart unreadable (page access by the chart
  included). Checked: a chart saved by 439 with an untitled slot is read by e089e17e's `OrgChart` (`yes`), it shows the
  level's name there, and its next write drops the key (a one-off check script, not committed, that loads e089e17e's `OrgChart.php` under
  another namespace; output below). Only a slot may carry `no_title` (`parseOrg`, else unreadable).
- Every answer gives the title as shown: `chart.boxes[].title` is `""` for an untitled slot (`OrgChartStore::view`), so
  the page and the bot draw the person's role there with no change to `cardView`. The org part (`org.boxes`) is as in
  435: `no_title` is never in it.

```
new stored slot: [{"id":"59c43951951c","title":"Marketing Staff","parent_id":"4e2fc7c37fb6","user_id":21},{"level":"staff","team":null,"slot":"member","no_title":true}]
base version reads it: yes
base version shows title: Marketing Staff
base version's next write keeps: {"level":"staff","team":null,"slot":"member"}
```

## Changes (file:line)
- `app/Support/OrgChart/OrgChart.php`
  - :170-172 `rename`: a box given a title has one of its own again (drops `no_title`; so the old
    `PATCH boxes/{slot} {title}` path also works).
  - :886-926 the Spec 439 section: `untitled` (:891), `shownTitle` (:897), `setSlotTitle` (:908) (checks the Team box
    `NOT_A_CARD`, the slot is this Team box's and of that role `NO_SLOT`; empty = none, else `rename`).
  - :1326-1327 `parseOrg`: `no_title` only `true` and only on a slot; :1378-1379 kept in the stored meta.
- `app/Support/OrgChart/OrgChartStore.php`
  - :61-64 `view`: an untitled slot's title is `""`.
  - :245-247 `SLOT_SHAPE` now names `title`; `LEADER_TITLES_MEMBERS`.
  - :308-315 `slot`: `title` is a fourth key; exactly one of `user_id` / `title`; a body with `title` goes to `slotTitle`.
  - :344-371 `slotTitle`: the rights and the write, in the chart's lock and with the version, as every chart write.
- `app/Support/OrgChart/ChartLog.php:81-83` `NO_TITLE`; :130-133 a box title row compares the shown titles (`No title`
  for none), so a slot made untitled logs `box_renamed` `k` -> `No title`.
- `public/js/org-chart-lib.js:1076-1098` `MAX_TITLE`, `LEADER_TITLES_MEMBERS`, `slotTitle`, `slotTitleBody`; :1102 exports.
- `resources/views/org-chart/index.blade.php:1405-1416` `openSlot`: the **Title** section.
- Tests: `tests/Feature/Team439/SlotTitleTest.php` (7), `tests/js/org-chart.test.cjs` (2 tests "439-...").

## Rights (439-3)
- With the rights of a team change on the Team box (CEO, Owner, a branch editor above it; the same rights a change of
  the slot box has today, `ChartEditor::box` -> `organize`): any slot's title.
- The team's own Team Leader (a person in one of its leader slots) without those rights: the titles of its member slots
  (filled or vacant); a leader slot, their own included: 403 `forbidden`
  `A Team Leader can only change the titles of members.`
- Another team's Team Leader: 403 `forbidden` `Only the CEO, Owner or the branch's editor can change teams.`; a member
  of the team and someone not on the chart: 403 `forbidden` (the first `mayEdit` check, as for every chart write).
  `PATCH boxes/{slot} {title}` stays as it was (team rights only; the Team Leader 403 `forbidden`).

## API (for the bot's copy)
The endpoint the bot already calls for slots, identity API `PATCH chart/boxes/{teamBox}` (and the page's
`PATCH /org-chart/boxes/{teamBox}`), with `version`:

```json
{"slot": {"role": "member", "box_id": "<slot box>", "title": "Closer"}, "version": 41}
```
- `title`: a string; trimmed; `""` (or only spaces) = no title. `box_id` is required (a filled or vacant slot box of
  this Team box), `role` its role. Send `title` or `user_id`, never both.
- Answer 200 `{chart, org}` as every slot write: `chart.version` the new version (unchanged when the title was already
  that), `chart.boxes[]` the slot box `{"id", "title": "Closer" | "", "parent_id": <teamBox>, "user_id"}`, `org` as in
  435 (the slot's meta `{"level", "team": null, "slot", "team_box"}`, no new key).
- Refusals:
  - 422 `invalid` `Send slot as {"role": "leader" or "member", "box_id": the slot's box or null, and "user_id": a person
    or null, or "title": the slot's title ("" for none)}.` (both or neither of user_id/title, `box_id` null or not an
    id, `title` not a string). The text of this message changed for every slot shape refusal.
  - 422 `chart_refused` `Write a title of 1 to 80 characters, with no line breaks or control characters.` (over 80, a
    line break or a control character); `This slot is no longer in the team. Reload.` (not this Team box's slot, other
    role, gone); `This box is not a Team box.`; 404 `box_missing` (no such Team box).
  - 403 as above; 409 `stale_chart` with `{chart}` (the chart as it is), as every chart write.
- Reads: `GET chart?org=1` gives `chart.boxes[].title` `""` for a slot with no title.
- History: `box_renamed` "Box renamed", subject the slot box's stored title, before/after the shown titles,
  `No title` for none.

## UI (for the bot's copy)
Slot panel (`openSlot`), after the **Person** section, only for a filled slot: section **Title**, a field `Title`
(`input[data-slot-title]`, maxlength 80, the slot's title or empty, placeholder `No title: the role shows`), when it can
be edited the hint `Shown under the name. Leave it empty to show the role.` and a `Save` button
(`[data-save-slot-title]`, enabled once the trimmed value differs). Read only: the field disabled, no Save, and the hint
from `slotTitle` when it differs from the Person section's (the Team Leader on a leader slot sees
`A Team Leader can only change the titles of members.`). Save sends the body above; a refusal shows in the panel's
error place; on success the slot panel opens again with the new title, and the card's second line is the title, else the
person's role (`cardView`, unchanged from 435).

## What the bot copy must change
1. Its slot panel: the Title section as above, from `slotTitle(org, boxes, card, role, slotBox, me, organize)` =
   `{show, edit, value, hint}` (show: the slot box has a person; edit: team rights, or the team's own Team Leader on a
   member slot; hint: `TEAM_RIGHTS` for anyone else, `LEADER_TITLES_MEMBERS` for the Team Leader on a leader slot).
2. Its write: `slotTitleBody(role, slotBox, title)` = `{slot: {role, box_id, title: title.trim()}}` on the PATCH of the
   Team box it already sends for slots; answer `{chart, org}` as its slot writes.
3. Show the server's new 403 text as it comes (`A Team Leader can only change the titles of members.`) and the new
   `SLOT_SHAPE` text.
4. Nothing to change in its card: `cardView` already shows the role when the title is empty, and the API gives `""`.
5. It stores nothing: no `no_title` anywhere on the bot; that key is only in the site's stored chart.

## Tests
- `SlotTitleTest` (7): 439-1 a leader and a member slot titled (trimmed), only that box's title changes (every other
  stored box and the org part equal), one version, one History row (`box_renamed`, `Team Leader` -> `Senior Team
  Leader`, the actor), shown after a reload in the API and in the page data; the same title again: no version; 80 ok,
  81 and a line break refused, nothing saved. 439-2 an empty title: `""` in the chart, History `k` -> `No title`,
  stored title the level's name and `no_title`, the org part as in 435, empty again no version, a new person keeps no
  title, a title again drops the key, the old slot-box rename too. 439-3 rights (branch editor, own Team Leader on
  member slots, refused on leader slots with the text, not through the slot box, another team's leader, a member,
  someone not on the chart; every refusal saves nothing). 439-4 shapes, NO_SLOT / NOT_A_CARD, the exact answer, the
  page route, the page route's 403 text. 439-5 a stale version: 409 `stale_chart` on the API and the page, nothing saved.
  439-6 teams (id), pages, leader boxes, org boxes, slots, page access of 5 people, unplaced, layout: all equal.
  439-1 the page: the Title section's code is there and the script parses (node --check).
- `tests/js/org-chart.test.cjs` 2 tests: `slotTitle` for every right, `MAX_TITLE`, the text, `slotTitleBody`;
  `cardView` with an empty title shows the role, none when no role, a title wins.

Before (the new tests on e089e17e's app, lib and page, d269395a): PHP 7 of 7 fail; node 2 of 54 fail (the 2 new).
After: Team439 7 of 7 (272 assertions); Team435 19 of 19 (589 assertions); node 54 of 54.

## Full suite
C:\tools\likha-prun.sh, 12 jobs, 452 units: 11,794 tests, 628,322 assertions, 11 failures, 0 errors, 27 skipped,
2 risky (MarketingSummaryPerf, error handlers left, as before). Every failure is known: ChatbotDataSpeed S_207_9,
CopyValuesScreen S_343_4, CopyValuesServer S_343_3, ExampleTest, ItemTableFitScript, Read395Pin S_395_1
(data-marketing, daily-ceo), and the known flaky BigBroadcast S_167_1, SequencePoolThroughput BP_2_H, AstraAddressRules
S_26_18, AstraReplayCommand S_31_3. No new failure; every Org*, Chart419*, Team435, Team439, SiteIdentity and Company
folder passed.

## Decisions
- No title is a flag next to a kept stored title, not an empty title, so a way back to an earlier site version never
  makes a chart unreadable (checked above).
- The Team Leader may also title a vacant member slot box (it is a member slot); the page shows the Title only for a
  filled slot, as the story asks.
- A title body never changes the person, and a person body never the title (one or the other per call), so the
  Person Save and the Title Save are two writes, each with its own version.
- Not checked in a browser: the panel was checked by the page test (its code, the script parses) and the node tests; no
  server was run.
