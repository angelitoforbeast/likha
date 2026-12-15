# Plan 389: teams in the org chart, pages tied to the team

Spec: `docs/specs/389-org-teams-pages.md`. Base `c98e832a` (live). Branch `feat/389-org-teams-pages`.

## 1. Facts this plan stands on (read in the code)

| Fact | Where |
|---|---|
| The chart is one JSON per company in app_settings `company.<slug>.org_chart` (`{v, boxes, adds}`) plus `company.<slug>.org_chart_version`; every change runs in one transaction that locks the version row and refuses a stale version (409 `stale_chart`) | `OrgChartStore::write` |
| A box is exactly `{id, title, parent_id, user_id}`; the stored value is capped at 60,000 bytes (TEXT column) | `OrgChart` |
| **The live bot refuses any extra key.** `RemoteChart::fromAnswer` (bot spec 090) accepts the `chart` object only with exactly 3 keys (`v, version, boxes`) and each box with exactly 4 keys. It reads `$json['chart']` and ignores other top-level keys | bot repo `app/SiteIdentity/RemoteChart.php` (read only) |
| Existing tests pin the exact answers: `{chart:{v,version,boxes}}` for GET chart and for writes, stored keys `['v','boxes','adds']`, the 409 body's chart, and "no identity route beyond the contract" (route count) | `IdentityContractTest`, `ChartApiTest` |
| **The read API's actor is the bot's own user id, not a site user id.** The bot signs Replies/Results/CPP with `$request->user()->getKey()` (its users table); its users carry `site_key` + `site_user_id` | bot `SiteDataController::actor`, `SiteChart` (read only); spec 357 "X-Site-Read-Actor (the Forbeast user id)" |
| The company's pages as the bot's reads know them: page id => page name, active `botcake.page_id` rows whose page is the company's (`AdPages::pageList($co)`, `BotcakeChat::pickerPages()`); spec 388 maps its CPP scope the same way | `AdPages::pageList`, 388 `CppRead::scoped` |
| Page names are compared lower-case, trimmed, inner spaces collapsed (`Company::pageKey`) | `Company` |
| Owner and CEO pass every CEO check through `AccountRoles::isCeoOrOwner`; Admin manages the chart while the identity switch is on (`managesChart`) | `AccountRoles` |
| `roles.access_level` (Spatie roles, global) is not per company and gates nothing; not used here | `RoleController`, migration 372200 |
| `/org-chart` and the identity API answer 404 while `site_identity.enabled` is not `1` | `OrgChartPageController::company`, `SiteIdentityGuard` |
| Spec 388 (CPP read) is on its own branch, not in the base; its `cpp()` uses the same `self::pages()` as Replies and Results | `feat/388-site-read-cpp` |

## 2. Data shape (no new table, no migration)

Everything stays in the one chart row, so one version, one lock and one 409 cover it. A new optional top-level key
`org` is written only when someone edits levels, roles, a box's level or a team (or the seed runs). A chart without
`org` is stored, answered and behaves exactly as today.

```json
{"v":1,
 "boxes":[{"id":"a1b2c3d4e5f6","title":"CEO","parent_id":null,"user_id":7}, ...],
 "adds":[...],
 "org":{
   "levels":[{"id":"ceo","name":"CEO"},{"id":"manager","name":"Manager"},
             {"id":"team-leader","name":"Team Leader"},{"id":"staff","name":"Marketing Staff"}],
   "team_level":"team-leader",
   "roles":{"CEO":"ceo","Marketing - OIC":"team-leader","Marketing":"staff"},
   "boxes":{"b2c3d4e5f6a1":{"level":"team-leader","team":{"name":"Likha","pages":"all"}},
            "c3d4e5f6a1b2":{"level":"staff","team":null}},
   "held":{"page key":"b2c3d4e5f6a1"}
 }}
```

- **Levels**: 2 to 12, ordered, highest first. Ids: the four defaults keep fixed ids (`ceo`, `manager`, `team-leader`,
  `staff`); a new level gets a 12-hex id. Names 1 to 40 characters, no control characters, unique (any case).
  `team_level` names the level whose boxes hold teams (default Team Leader); it can't be the first level.
- **Meaning by position** (so renamed or added levels keep working): the first level sees every page; a level between
  the first and the team level is a manager level (sees the teams under them, may edit under them); the team level and
  the levels below it see their team. "Supervisor" added between Manager and Team Leader is a manager level.
- **Roles**: canonical role name => level id. Owner is never mapped (it sits above every level). Defaults: CEO→ceo,
  Marketing - OIC→team-leader, Marketing→staff; any other role unmapped.
- **Box level and team** live in `org.boxes` by box id, never in the box itself (the bot's parser). A team
  `{name: 1-80 characters, pages: "all" | [page names]}` sits only on a box of the team level. Teams don't nest (no team
  box above or below another). A page (by page key) is in at most one team. At most one team has `"all"`, which means
  every company page that no other team lists (so a page added later is in it).
- **held**: the last team box that held a page now in no team, so "Managers above where it was last held see it".
  Set when a page leaves a team without joining another; cleared when it joins a team; when a box is removed its entries
  move to its parent (or are dropped at the top).
- Size: the 60,000-byte cap covers `org` too; a team with "all" stores no list. A realistic Likha chart (tens of boxes,
  a few hundred page names spread over teams) is far below it.

Why not new rows: the levels, role map and teams must change together with the boxes under one version (a stale save
of any of them must be a 409), and the bot already reads this row. Two more app_settings rows would need their own
version or a shared lock.

## 3. Who sees which pages: `App\Support\OrgChart\TeamPages` (the one helper)

`visibleTo(int $userId, ?string $co = null): ?array` returns `null` = "every page of the company, no team rule"
(today's behaviour), or the list of page names. In order:
1. Identity switch off → null (the whole feature off with it).
2. Owner or CEO role → null.
3. Chart unreadable, no `org`, or no team in the chart → null.
4. Role maps to no level → null. Role maps to the first level → null.
5. Not in a box → null.
6. Team pages reachable: the team of the nearest team box at or above their box, plus every team box below their box.
   None at all → null ("not placed in a team yet": nobody loses access until the CEO places them in a team).
7. The union of those teams' pages (an "all" team resolved against the company's page list). A manager level adds the
   pages in no team whose last holder is their box or below it.
8. Only pages of the company's page list are ever returned.

`visibleIds(userId, co)` maps the names to the company's Facebook page ids (for the reads).

## 4. Who edits: `App\Support\OrgChart\ChartEditor`

| Editor | Boxes (379 changes) | Box level, team, team pages | Levels, role map |
|---|---|---|---|
| Owner, CEO | all | all, "all pages" too | yes |
| Admin (as 379) | all | no (403) | no |
| Manager: role maps to a manager level **and** sits in a box | only boxes strictly below their box (add under own box or below; rename, move, fill, empty, remove, move people within it) | boxes below their box; levels below their own; pages not held by a team outside their subtree; never "all" | no |
| Anyone else | 403 (API) / 404 (page, as today) | | |

Every check runs inside the store's lock against the chart it is about to change, so a chart changed in between can't
widen a Manager's reach. A box with a team can't be removed or lose the team level until the team is removed ("Remove
the team from this box first."). Another company's chart: unchanged 379 rule (each actor works only in its own company;
404).

Assigning pages held by another team: the answer is 422 `pages_held` with the list `[{page, box_id, team}]` and a
message naming the team; the same call with `confirm_move: true` moves them. A Manager gets 403 `forbidden` for a page
held outside their subtree (confirmed or not). Page names must be in the company's page list (another company's page is
refused as unknown, 422).

## 5. Every place that changes

| File | Change |
|---|---|
| `app/Support/OrgChart/OrgChart.php` | optional `org` part: parse/validate, defaults, carried through every change; new pure changes `setLevels`, `setRoles`, `setBoxLevel`, `setTeam`; `remove` keeps `org` consistent; read helpers (team of a box, team boxes, level index) |
| `app/Support/OrgChart/OrgChartStore.php` | every change takes a `ChartEditor` and runs its checks under the lock; new `levels`, `roles`, box `level`/`team` changes; `orgView()` for answers; `seedOneTeam()` for the command |
| `app/Support/OrgChart/ChartEditor.php` (new) | the table in section 4 |
| `app/Support/OrgChart/TeamPages.php` (new) | section 3; the company page list |
| `app/Support/OrgChart/PagesHeld.php` (new) | the move-confirmation refusal |
| `app/Http/Controllers/SiteIdentity/SiteIdentityController.php` | `GET chart?org=1` adds a top-level `org`; `PUT chart` gains modes `levels` and `roles` (CEO/Owner); PATCH box gains `level` and `team`; writes allowed to Managers; the answer of a new change is `{chart, org}`; old calls answer exactly as before |
| `app/Services/SiteIdentity/IdentityError.php` | code `pages_held` (422) |
| `app/Http/Controllers/OrgChartPageController.php` | opens to Managers; passes the editor; new JSON routes for levels and roles; answers carry `org` |
| `routes/web.php` | `PUT /org-chart/levels`, `PUT /org-chart/roles` |
| `resources/views/org-chart/index.blade.php` | levels editor and role map (CEO/Owner), level and team per box, team page picker (search, multi-select, which team holds each), move confirmation, errors in place, phone layout |
| `app/Http/Controllers/SiteReadController.php` | optional signed `site_user` (section 6) on Replies and Results |
| `app/Console/Commands/OrgSeedOneTeam.php` (new) | `org:seed-one-team` (section 7) |
| tests | `tests/Feature/Org389/*` per story |

Not changed: routes of the identity API (the count is pinned), the chart's box shape, migrations, nav rows, roles,
`/login`, any of the site's ~300 pages.

## 6. The read API (decision (a)) — contradiction found, and the proposed way

The spec says the read page scope "uses the helper for the signed actor". The signed actor of a read is the bot's user
id, not a site user id (section 1), so the site can't tell which person is reading from the actor. Treating it as a site
user id would narrow the wrong person.

Proposed (additive, inert until the bot sends it): Replies and Results (and CPP when 388 merges) accept one more signed
parameter, `site_user=<site user id>`. The bot knows it (`users.site_user_id`).
- Absent: exactly as today.
- Present: digits only (else 422 `filters`); must be an active person of the read's company (else 403 `actor`). The
  helper's answer for that person: null → as today; a list → the read uses the requested `pages` ∩ the person's pages
  (no `pages` sent by an exact pair → the person's pages). Empty → 403 `actor`. More than 200 ids without a `pages`
  list → 422 `filters` (send a list). It only ever narrows. The cursor is bound to the effective list.
- 388's `cpp()` needs the same two lines when it merges (noted in the result).

This is my reading, to be confirmed; it is its own commit so it can be dropped.

## 7. The seed command

`org:seed-one-team --company=likha [--dry-run]`, never on deploy.
- Refuses an unknown or inactive company. Works on that company's chart only, through the store (lock + version).
- Writes `org` with the defaults if missing.
- The team box: a box whose team is named "Likha" (any case), else a new box "Likha" at the team level with team
  `{name: "Likha", pages: "all"}`, under the first box held by an active CEO or Owner of the company, else under the first
  box of the first level, else at the top. Refused if another team already holds "all".
- People: every active Marketing - OIC and Marketing person of the company (lowest user id first). If the team box is
  vacant, the first OIC sits in it. Everyone else gets a box "Marketing Staff" (level staff) under the team box. A
  person already in a box inside the team is left there; a person in a box elsewhere is not moved (printed, to place by
  hand), so an existing chart is never rearranged.
- Prints the plan; `--dry-run` writes nothing; a second run prints "Nothing to do."

## 8. Keeping today's behaviour for anyone not in a team

- No `org` stored (every chart today): chart, answers and the helper behave as now; the helper says "all pages" for
  everyone.
- `GET chart` without `org=1` and every old write answer exactly the 379 shapes; the live bot keeps parsing them.
- Unplaced people, people whose role maps to no level, people placed but not under any team: all pages.
- The reads change only when a `site_user` is sent and that person is in a team.
- Identity switch off: the helper says "all pages"; `/org-chart` and the API stay 404.

## 9. Tests (story id in each test name)

A.1, A.2, B.1–B.3, C.1–C.3, D.1–D.3, E.1, E.2 (page HTML/JSON on the CEO and a Manager; screenshots by hand) in
`tests/Feature/Org389/`. Existing SiteIdentity, SiteRead, Owner385 tests run unchanged.

## 10. Risks and what I watch

- Manager reach: every check under the lock on the chart being changed; tests for each change kind outside the subtree.
- Another company's page: names checked against the company's page list at assignment and again when read.
- The bot's strict parser: the `chart` object never gains a key (test pins it with `org` present).
- Size: the 60 KB cap includes `org`; refusal is the existing 422 `chart_too_large`.
