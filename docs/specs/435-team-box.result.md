# 435 — Result

Branch `feat/435-team-box`, from 5dd926e2. No migration, no new table, no new setting row: the Team box lives in the
chart's own row (`company.<co>.org_chart`, its `org.boxes` part), as levels and teams do.

## Storage
- A Team box is a box (`boxes[]`: id, title, parent_id, `user_id: null`) whose meta is
  `{"level": <team level>, "team": {"name", "pages", "commission"}, "kind": "team"}`. It holds the team, so the team id
  is the Team box id, as a team's first box is today.
- Each filled slot is a box directly under the Team box with meta `{"level": <level>, "team": null, "slot": "leader" | "member"}`
  (leader: the team level; member: the level below it). Its title is the level's name ("Team Leader", "Marketing Staff").
  An empty slot is no box. A slot box whose person left shows as an empty slot that keeps its box.
- Because slot people sit in real boxes under the box holding the team, every rule that asks "the team at or above
  this box" (page access, scope, Team filter, places, roster, commission, the bot's reads) reads them as today. The one
  rule added: a leader slot stands at its Team box (`OrgChart::placeOf`), so a Team Leader's line up, team and "last held"
  pages are the Team box's, as a Team Leader box's are its own.
- Checked on every write (`OrgChart::parseOrg`): `kind` only "team", with a team of its own, never joined, no person;
  `slot` only under a Team box, no team, no box under it; at most 2 leader slots and 6 member slots.

## Changes (file:line)
- `app/Support/OrgChart/OrgChart.php`
  - :32-38 doc of the two new meta keys.
  - :144-151 `addBox` refuses a box into a Team box or a slot (`newBox` is the old body).
  - :181-183 `reparent`: a slot stays (`SLOT_STAYS`), nothing goes into a Team box or a slot.
  - :198, :215 `put` / `move`: no person in the Team box itself (`TEAM_BOX_PERSON`).
  - :248-249 `remove`: a Team box goes with its slots (`plainCard`), then as any box (the boxes under it move up).
  - :437-442 `meta`: adds `kind`, or `slot` + `team_box`, only on those boxes.
  - :733-958 the Team box section: constants and refusal texts, `membersFull`, `defaultTeamName` (:757),
    `isTeamCard`, `slotOf`, `slots`, `placeOf` (:798), `notIntoCard`, `plainCard`, `addTeamCard` (:831),
    `setSlot` (:852), `toTeamCard` (:895, the conversion).
  - :1042 `setBoxLevel`: a slot's level is refused. :1099-1101 `setTeam`: no team on a slot; a Team box keeps its team
    until it goes. :1162-1163 `joinTeam`: never joins a Team box.
  - :1276-1281, :1331-1356 `parseOrg`: the rules above.
- `app/Support/OrgChart/OrgChartStore.php`
  - :86 `orgView` lists slot boxes' meta. :146-168 `teams`: a Team box's entry adds `kind`, `slots`, `max_leaders`,
    `max_members`; its `leaders` are its leader slot boxes. :185-186 `leaderBoxes` skips Team boxes and slots.
  - :206-209 `add`: `kind` ("person" default, "team"). :237-335 `KIND_SHAPE`/`CARD_SHAPE`/`SLOT_SHAPE`,
    `addTeamCard` (:249), `slot` (:293, PATCH `slot`), `placed` (:326, the refusal of a person already placed).
  - :427 `PATCH_KEYS` + `slot`; :469 patch routes `slot`. :492-495 `moveBox`: no drop into a Team box/slot, a slot stays.
  - :640-641 `team`: "Remove team" (`team: null`) on a Team box removes it with its slots.
- `app/Support/OrgChart/TeamRoster.php:72` staff count skips leader slots; :112-113 the 417 roster form is refused on a
  Team box (its people are picked in the slots); :230-232 `release` on a Team box removes it.
- `app/Support/OrgChart/ChartEditor.php:62-67` a Team Leader in a leader slot edits under the Team box (as a Team Leader
  box with members edits under itself); :80-93 `mayEdit` also lets in the Team Leader of a Team box (`ledCard`, even
  with no members yet); :96-108 a slot change needs the rights of a team change on its Team box.
- `app/Support/OrgChart/OrgChartStore.php:239-241` the Team Leader refusals; :314-330 in `slot()`, a Team Leader of
  this Team box without team rights may only fill an empty member slot with someone not on the chart, or empty a
  member slot (the owner's rule).
- `app/Support/OrgChart/TeamPages.php:243-265` page access reads a leader slot at its Team box.
- `app/Support/OrgChart/RoleAssigner.php:198, 212` the leaders of a Team box are not in its branch (a Team Leader can't
  give roles to themself or the other Team Leader, as today).
- `app/Support/OrgChart/ChartLog.php:104-145` History rows for slots; :246-248 their labels.
- `app/Http/Controllers/SiteIdentity/SiteIdentityController.php:313-314` a write with `kind` or `slot` answers with `org`.
- `app/Console/Commands/OrgTeamBoxes.php` (new) `org:team-boxes`.
- `public/js/org-chart-lib.js`: :141-153 `chartPlaces` (card size, slots not placed, no area/partners for a Team box);
  :483-485 `joinChoices` never offers a Team box; :612 `removeQuestion`; :725 `teamAreas`; :842-843 `boxDrop`;
  :903-908 `personDrop`; :924-1043 the Team box section (`cardView` :967, `addKinds` :990, ...); :1048-1075 the Team
  Leader's rights (`LEADER_MEMBERS_ONLY`, `LEADER_AVAILABLE_ONLY`, `ledCard`, `slotRights`); :1077-1080 exports.
- `resources/views/org-chart/index.blade.php`: :94-114 card CSS; :463-464 `canAdd`; :496 `nodeEl` → `cardEl`;
  :542-573 `cardEl` (:545); :686 slot clicks are not drags; :957-963, :984 a person dropped on a Team box;
  :1163, :1176, :1183 slot panel bookkeeping; :1199-1208 `openBox` routes a Team box and a slot; :1310-1403 `openCard`
  (:1313) and `openSlot` (:1369); :1412-1417 Remove team on a Team box; :1435, :1493-1494 Edit team texts;
  :1636-1660 `openAdd` with Person / Team. Team Leader rights: :599 People not on the chart opens for them; :966 a
  person dropped on their own Team box; :1369 their hint on the Team box panel; :1384-1405 `openSlot` shows only what
  `slotRights` allows.
- Tests: `tests/Feature/Team435/` (`Team435TestCase.php`, `TeamBoxTest.php`, `TeamBoxConvertTest.php`,
  `TeamBoxPageTest.php`, `TeamBoxLeaderTest.php`), `tests/js/org-chart.test.cjs` (8 tests "435-...").

## API (for the bot's copy)
Writes (identity API `chart/boxes...` and the page's `/org-chart/boxes...`, both with `version`):
- `POST boxes` `{"kind": "team", "title"?, "parent_id", "add_key", "team"?: {"name"?, "pages"?}, "confirm_move"?}`.
  `title` defaults to the team name; the team name to the title, else "Team <n>" (n = teams + 1, skipping names in
  use); pages default `[]` (as Make team: names, or "all" for the CEO/Owner). `kind` absent or "person": the old add.
  `user_id` with kind team: 422 `invalid` "Send a Team box as kind "team", title, parent_id, add_key and team {name,
  pages}; it has no person." Other kinds: 422 `invalid` `Send kind "person" or "team".` Pages of another team: 422
  `pages_held` as Make team. Answer `{chart, org}`.
- `PATCH boxes/{teamBox}` `{"slot": {"role": "leader"|"member", "box_id": <slot box>|null, "user_id": <id>|null}}`:
  box_id null + user_id: a new slot; box_id + user_id: change the person; box_id + null: Remove from team (the slot box
  goes, the person is in no box). Bad shape: 422 `invalid` (SLOT_SHAPE). Answer `{chart, org}`.
- `PATCH boxes/{teamBox}` `{"team": {name, pages}}` edits the team; `{"team": null}` (with or without `release: true`)
  and `DELETE boxes/{teamBox}` remove the Team box with its slots; boxes under it move up to its boss.

Reads: `GET chart?org=1` (and the page payload) — old fields unchanged; added:
```json
"boxes": {
  "<teamBox>": {"level": "team-leader", "team": {"name": "North", "pages": ["Beta FB"]}, "kind": "team"},
  "<leaderSlot>": {"level": "team-leader", "team": null, "slot": "leader", "team_box": "<teamBox>"},
  "<memberSlot>": {"level": "staff", "team": null, "slot": "member", "team_box": "<teamBox>"}
},
"teams": [{"box_id": "<teamBox>", "name": "North", "leaders": ["<leaderSlot>"],
  "commission": {"active": false, "rules": [...]}, "kind": "team",
  "slots": {"leaders": [{"box_id": "<leaderSlot>", "user_id": 12}], "members": [{"box_id": "<memberSlot>", "user_id": 21}]},
  "max_leaders": 2, "max_members": 6}]
```
An old-style team's entry is exactly as before (`box_id, name, leaders, commission`); `leader_boxes` lists neither a
Team box nor a slot. `chart.boxes` lists the Team box and its slot boxes as plain boxes.

Refusals (422 `chart_refused` unless said):
- `<Team> already has 2 leaders.` / `<Team> already has 6 members.` (boxes still under the Team box count as members).
- Person already placed (the team form's existing rule, refused, never moved): `<Name> is a Team Leader of the team
  "<Team>". Change that team first.` / `<Name> is a member of the team "<Team>". Change that team first.` /
  `<Name> is in the box "<title>". Take them out of it first.`; another company's or an inactive person:
  `Choose an active person of your company.`
- `Add people to a Team box in its slots.` (a box added/moved/dropped into it, a join, a co-leader drop, the 417 form);
  `A slot holds one person, not boxes or a team.`; `A slot stays in its Team box. Use Remove from team.`;
  `A slot's level follows its Team box.`; `A Team box holds its people in its slots.`;
  `This slot is no longer in the team. Reload.`; `This box is not a Team box.`; teams don't nest:
  `A team can't be inside another team.`
- Rights: 403 `forbidden` `Only the CEO, Owner or the branch's editor can change teams.` (Admins, the team's members
  and another team's Team Leader read only).
- The team's own Team Leader (a person in one of its leader slots, without team rights) may send only
  `{"slot": {"role": "member", "box_id": null, "user_id": <a person not on the chart>}}` (also with `box_id` of a vacant
  member slot) and `{"slot": {"role": "member", "box_id": <a member slot>, "user_id": null}}`. Else 403 `forbidden`:
  - `A Team Leader can only add people who are not on the chart yet.` (the person is in any box or slot);
  - `A Team Leader can only add or remove members.` (a leader slot in any way, or a filled member slot given another
    person: remove, then add).
  Their rename, team name or pages, Remove team and Remove the box stay 403 `forbidden` as before. A Team Leader of a
  Team box with no members now passes the first check (`mayEdit`) of the API and the page, so they can add the first
  member; nothing else of the chart opens to them (no branch).

## UI (for the bot's copy)
- "Add a box": section **Kind** with radios `Person` (default) / `Team`; Team greyed with a hint `Team: <why>` (no team
  rights: the TEAM_RIGHTS text; under a team: `A team can't be inside another team.`). Choosing Team fills the title with
  `Team <n>`; the button reads `Add Team box` (else `Add box`).
- The card: `div.oc-node.oc-teambox[data-kind="team"]`, 456 x 310 (`CARD_W`, `CARD_H`):
  - header `div.oc-band[data-team]` (34 px, the team colour): `span.oc-team-name` (name), `Not connected` chip when so,
    `span.oc-band-pages` (`All pages` / `1 page` / `N pages`), its title the pages line; a fold chevron when boxes hang
    under it. No "+" on the card.
  - `p.oc-slot-head[data-slot-head="leader"]` `Team Leaders · n of 2`, then 2 `button.oc-slot[data-slot="leader"]`;
    `p.oc-slot-head[data-slot-head="member"]` `Members · n of 6`, then 6 `button.oc-slot[data-slot="member"]` (2 columns,
    210 x 44 each). A filled slot: avatar (28 px, initials on the person's colour), then two lines in
    `span.oc-slot-tx` (a column): `span.oc-slot-name` the name (13/18, 600), and under it `span.oc-slot-sub[data-slot-sub]`
    (12/16, normal weight, #64748b, one line with ellipsis) the person's role or title, as a Person box's title line:
    the slot box's title (trimmed) if set, else the person's role (`person_roles` in the page data), else no second line.
    A new slot box's title is the level's name (`Team Leader`, `Marketing Staff`); after the conversion the first
    leader's slot keeps their old box's title and the other slots keep their boxes' titles. In the library this is
    `cardView(org, boxes, card, people, roles).leaders[i].sub` / `.members[i].sub` (null when empty or none).
    Empty: `.empty`, dashed, `+ Add leader` / `+ Add member`, no second line; person left: `.left`, `Left the company`,
    no second line. Each has `data-slot-index` and, when it has a box, `data-slot-box`.
    The card keeps its size (456 x 310, slot 44 px): the two lines are 18 + 16 = 34 px inside the slot's 42 px (44 less
    its border), so no height changed and the size test stands.
  - One line from its boss into its top; boxes under it hang below with lines from its bottom, as today.
- Slot panel (`Team Leader slot` / `Member slot`, sub `<Team> · Team Leaders · n of 2`): **Person** select (who sits
  there, then people in no box; `Choose a person` on an empty slot), hint `People in no box. Someone in another box is
  taken out of it first.`, buttons `Add leader` / `Add member` / `Save` and `Cancel`; when the role is full the refusal
  text; `Remove from team` asks `Remove <Name> from <Team>?` / `<Name> goes back to People not on the chart. The slot is
  empty again.` Without team rights: read-only with the TEAM_RIGHTS text.
  The team's own Team Leader (`slotRights` in the library): an empty member slot (or a vacant member slot box) shows
  the select with only the people not on the chart, hint `People not on the chart yet.`, `Add member` / `Cancel`; a
  filled member slot shows the person read-only, the hint `A Team Leader can only add or remove members.` and
  `Remove from team`; a leader slot (filled or empty) is read-only with that hint. Another team's Team Leader and the
  team's members: read-only with the TEAM_RIGHTS text.
- Team box panel: header `<title>`, sub `Team box · Team Leaders · n of 2 · Members · n of 6`; **Box**: Title, Under, one
  Save; **Team**: name, `Pages: n` and the list, the two labels and one button per slot (`Team Leader: <name|+ Add
  leader>`, `Member: ...`), `Edit team` / `Remove team` (team rights; the team's own Team Leader sees the hint
  `A Team Leader can only add or remove members.` instead, others the TEAM_RIGHTS text); footer `Remove the box`
  (box rights). Remove team asks
  `Remove the team <Team>?`; both removes say e.g. `Ana Oic, Mia Staff go back to People not on the chart. The boxes
  under it move up to Manager 2. The team North is removed and its pages become unassigned.`
- Dragging a person from People not on the chart onto the card: `Drop to add as a member of <Team> (n of 6)`, or
  `<Team> already has 6 members.`; a box dragged onto it: `Add people to a Team box in its slots.` (no drop). The
  team's own Team Leader may drop there too, and the `People not on the chart` button shows for them.
- Edit team on a Team box: sub `Team box`, note `Its Team Leaders (up to 2) and members (up to 6) are picked in its slots.`

## History
Slot rows (kind chart), subject the team's name: `slot_filled` "Added to a team" (after `Ana Oic (Team Leader)` /
`Mia Staff (member)`), `slot_changed` "Changed in a team" (before -> after), `slot_emptied` "Removed from a team".
A Team box made logs `box_added` and `team_made`; removed: `slot_emptied` per person, `team_removed`, `box_removed`.
The conversion adds `team_box_made` "Turned into a Team box", before `Old-style team`, after
`Team box: 2 of 2 Team Leaders, 6 of 6 members, 2 boxes under it`, besides the change's own rows.

## org:team-boxes (not run on any server)
`php artisan org:team-boxes --company=<slug> [--dry-run]`. Each old-style team, in place: the team's first box becomes
the Team box (same id: same team id, pages, commission, saved place, "last held" pages; title = team name); its person
moves into a new leader slot with the box's old title; a joined Team Leader box becomes the second leader slot; the boxes
directly under the leaders become member slots, first 6 in chart order. A 7th+ member box and the boxes that were under
a member box stay boxes under the Team box (still in the team: same answers), and are listed. One chart write (lock and
version), so the other company is never touched; a second run says `Nothing to do.` Dry run output:
```
Company likha: 2 old-style teams.
Team "Team 1" (box <id>, under "Manager 1"):
  - Becomes a Team box (same box id), pages: Alpha FB.
  - Team Leaders (2 of 2): "Team Leader" (Ana Oic), "Team Leader 2" (Bea Oic).
  - Members (6 of 6): "Marketing Staff 1" (Mia Staff), ..., "Marketing Staff" (vacant).
  - Stays a box under the Team box: "Helper" (Enzo Staff) (was under "Marketing Staff 1" (Mia Staff); a slot holds no boxes).
  - Stays a box under the Team box: "Marketing Staff 7" (Joy Staff) (more than 6 members).
Team "Solo" (box <id>, under "Manager 2"):
  ...
Dry run: nothing was written.
```
Without `--dry-run` the last line is `Done. 2 teams are now Team boxes. The chart of likha is now version <n>.`
Errors: `Give --company=<slug> of a company of this server.`, `Company <co> is not active on this server.`,
`The chart of <co> can't be read. Nothing was written.`

Same answers (tested, `TeamBoxConvertTest`): page access for every person with the switch off and on, OrgPlaces team and
level, teams (id, name, commission), each team's people, team pages, held pages, the API's page holders. What does change:
the first Team Leader's box id (now their slot box; the title is kept) and the Team box's title (the team name).

## Tests
- `TeamBoxTest` (8): 435-1 add (default `Team 2`, no pages, kind/limits shape, bad bodies, nesting, same add key, a Person
  box as before); 435-3 pick/change/remove; 435-4 every rule (page access both switch states, roster, staff count,
  commission, OrgPlaces, API teams, role branch); 435-5 limits; 435-6 already placed + every way around the slots;
  435-7 Remove from team / Remove team / release / Remove the box + History rows; 435-8 old-style entries unchanged;
  435-10 exact API JSON, rights (own Team Leader refused a leader slot, members refused, a branch editor above
  allowed), isolation.
- `TeamBoxLeaderTest` (6), the owner's rule for a Team Leader: adds people not on the chart (also as an empty team's
  first member; the History row names them as the actor); refused someone in another box, in another team's slot, or a
  leader elsewhere (`... not on the chart yet.`; the CEO still gets `... is in the box ...`); removes a member; refused
  any leader slot change, a direct swap, rename, team name/pages, Remove team, Remove the box; another team's Team
  Leader, a member and someone not on the chart refused (TEAM_RIGHTS / forbidden), the branch editor still does
  everything; the page opens for an empty team's Team Leader, holds the rights code and its route writes the same.
  Every refusal saves nothing.
- `TeamBoxConvertTest` (3): 435-9 dry run (exact output, nothing written), run (layout, same answers, History, second run,
  other company, boxes under a removed Team box move up), unknown company.
- `TeamBoxPageTest` (2): 435-1/2 the page payload, the card and panel code, the script parses (node --check), the page
  routes write a Team box and a slot; someone without rights is refused.
- `tests/js/org-chart.test.cjs` 8 tests: card size/places, the card's texts, Add a box kinds and name, slot choices and
  body, drops/limits/remove texts, an old-style team as before, the slot's second line (title, else role, none when
  empty; the card size kept), and 435-10 `ledCard` / `slotRights` (own Team Leader, another team's, a member, team
  rights).

Before (the new tests on 5dd926e2's app, lib and page): PHP 12 of 13 fail (S_435_8, old-style unchanged, passes, as it
should); node 5 of 6 new fail (435-8 passes). After: PHP 13 of 13 (417 assertions), node 51 of 51. The second-line
test fails on the lib before that change (18edc869) and passes after (fda29a66).
Team Leader rights, before (the new tests on b6c031ed's app, lib and page): `TeamBoxLeaderTest` 6 of 6 fail, the
changed 435-10 fails, node 435-10 fails; after: Team435 19 of 19 (589 assertions), node 52 of 52, and the Org folders
below all pass.
Org folders after: Org389, Org411, Org413, Org417, Chart419, Chart419b, TeamFilter419, AssignRoles419, Roles419,
Roles4195, Scope419, SiteIdentity, Company415, Owner385, Signup425, CPP all pass. No pinned HTML of an old test changed.
One existing test forbids the text `L.teamCard` on the page (the 417 team card was undone), so the card's library
function is `cardView`.

## Full suite
C:\tools\likha-prun.sh, 12 jobs, 449 units: 11,754 tests, 657,303 assertions, 9 failures, 0 errors, 30 skipped.
Every failure is on the known list for 5dd926e2: ChatbotDataSpeed S_207_9, CopyValuesScreen S_343_4, CopyValuesServer
S_343_3, ExampleTest, ItemTableFitScript widths, Read395Pin S_395_1 (data-marketing, daily-ceo), and the known flaky
SequencePoolThroughput BP_2_H and AstraReplayCommand S_31_3. No new failure. (MarketingSummaryPerf: 2 risky, as before.)

After the Team Leader rights (6a303fbd), same runner: 11,760 tests, 657,472 assertions, 10 failures, 0 errors, 30
skipped, 2 risky. The same 9 as above, plus Org389 TeamPagesTest S_389_B_1 once: a random box id that came out all
digits (`692252613384`) went through a PHP array key in `OrgChart::holders` (unchanged since before 435) and came back
as a number; the test passed 3 of 3 runs again, and the Org389 folder passed in the folder run. A rare existing flake
(an all-digit 12-hex id), not from this change.

## Decisions
- Person already in a place: refused, never moved, with the team form's own sentences (spec 417 `TeamRoster::save`), so
  a slot never empties another team or box silently.
- Rights: who sits in a slot is a team change (CEO, Owner, or a branch editor above the Team box). Admin: read-only (as
  for teams). The owner's ruling for the team's own Team Leader (a person in one of its leader slots): two things only,
  both on member slots: fill an empty member slot with a person not on the chart at all, and empty a member slot (the
  member goes back to People not on the chart). Not a leader slot, not someone from another box or team, not a direct
  swap (remove, then add), not the team's name or pages, Remove team or Remove the box. A Team Leader with no members
  yet can do this too (they pass `mayEdit` through `ledCard`); they still have no branch, so nothing else opens.
- Those refusals are 403 `forbidden` (a rights refusal, like TEAM_RIGHTS) with the two texts above, not 422: the same
  request from a CEO is allowed or refused for a chart reason. Order: the slot must exist (422 NO_SLOT), then the Team
  Leader limits, then the person (`Choose an active person of your company.` 422 stays first for another company's
  person), then "not on the chart". A vacant member slot box counts as an empty member slot.
- Boxes under a Team box stay (from the conversion or older charts), count toward the 6, hang below the card; nothing
  new can be added under a Team box. When the Team box goes they move up to its boss.
- Remove team on a Team box removes the Team box (a Team box without a team is nothing); the dialog says so.
- The 435 "Add a box" Team default name is computed by the server too, so the bot can send no name.
- Not checked in a browser: the card was checked by the node and page tests only (texts, classes, sizes, the script
  parses); no server was run.

## What the bot copy must change (Team Leader rights, on top of the earlier list)
1. Its slot panel: the same `slotRights(org, boxes, card, role, slotBox, me, organize, people)` result: the person
   select is enabled only when `pick`; its options are `choices` (for the team's Team Leader: the people not on the
   chart only, never the current person); `Add member` / `Save` and `Cancel` only when `pick` and the role is not full;
   `Remove from team` only when `remove`; the `hint` text under the select when not null. Hint under the select when
   picking: with team rights `People in no box. Someone in another box is taken out of it first.`, for the Team Leader
   `People not on the chart yet.`
2. `ledCard(org, boxes, me)`: the Team box whose leader slot holds `me` (from `org.boxes[<box>].slot === "leader"` and
   `team_box`), else null. The bot gets this from `GET chart?org=1` as is; the API added no field.
3. Its Team box panel: in place of `Edit team` / `Remove team`, the hint `A Team Leader can only add or remove members.`
   for the team's own Team Leader (others: the TEAM_RIGHTS text); no `Remove the box` for them (as before).
4. A person dropped on a Team box: allowed for its own Team Leader (as for team rights), and the People not on the chart
   list shows for them.
5. Show the server's two new 403 texts as they come (`A Team Leader can only add people who are not on the chart yet.`,
   `A Team Leader can only add or remove members.`).
6. `chart?org=1` now gives a Team Leader of a Team box `unplaced` and `people` (they pass `mayEdit`), also when the team
   has no members.
