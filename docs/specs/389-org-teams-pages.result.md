# 389 result: teams in the org chart, levels, pages tied to the team

Branch `feat/389-org-teams-pages`, from `c98e832a` (what is live). Not pushed, merged or deployed. No migration, no new
table, no `.env` change. Plan: `docs/plans/389-org-teams-pages.md`.

Commits, oldest first:
- `0584bde4` docs(specs): the spec;
- `11ac4f09` docs(plans): the plan;
- `c9111541` feat(org-chart): levels, role map and teams in the chart, who edits what, the page visibility helper;
- `f1ba0cb8` test(org-chart): stories A, B, C, D.1, D.3;
- `2f41d9f6` feat(site-read): an optional signed `site_user` narrows Replies and Results to the person's team pages (D.2);
- `d674e87e` feat(console): `org:seed-one-team` (E.1);
- `716a9515` feat(org-chart): the /org-chart page (E.2);
- `460f3755` fix(org-chart): the bot's import onto an empty chart keeps the levels and role map edited before it;
- `178a79bb` test(owner): the 385 CEO allow list names the two new lines;
- this result file, slice 389 in `qa/stories.md` and the screenshots.

## Data shape

Still one JSON per company in `app_settings` `company.<slug>.org_chart` with its version row
`company.<slug>.org_chart_version` (spec 379), written by `OrgChartStore` under `lockForUpdate`, 409 `stale_chart`.
The stored JSON gains one optional top-level key, `org`, next to `v`, `boxes`, `adds`. It is written only when someone
first changes a level, a role's level, a box's level or a team; until then the stored chart is byte-for-byte what 379
writes, and the defaults are answered.

```json
{
  "v": 1,
  "boxes": [ {"id": "…", "title": "…", "parent_id": null, "user_id": 12} ],
  "adds": [ "…" ],
  "org": {
    "levels": [ {"id": "ceo", "name": "CEO"}, {"id": "manager", "name": "Manager"},
                {"id": "team-leader", "name": "Team Leader"}, {"id": "staff", "name": "Marketing Staff"} ],
    "team_level": "team-leader",
    "roles": { "CEO": "ceo", "Marketing - OIC": "team-leader", "Marketing": "staff" },
    "boxes": {
      "<box id>": { "level": "team-leader", "team": { "name": "Likha", "pages": "all" } },
      "<box id>": { "level": "team-leader", "team": { "name": "Glow", "pages": ["Glow Skin PH", "Pet Haven"] } },
      "<box id>": { "level": "staff", "team": null }
    },
    "held": { "<page key>": "<box id>" }
  }
}
```

- **Levels**: highest first, 2..12, names 1..40 characters, unique (case ignored). New levels get a 12-hex id; an id
  never changes, so renaming or reordering never touches the boxes. Exactly one level is the team level (not the top).
  Levels strictly between the top and the team level are Manager levels.
- **Roles**: account role → level id. Mappable roles: CEO, Admin, Data Encoder, Data Encoder - OIC, Marketing,
  Marketing - OIC (the canonical names of `AccountRoles`; no role is renamed). Owner is never mapped: above every level.
  A role mapped to no level = no team rule.
- **Box meta** (`org.boxes`): a box's level and, on a box of the team level only, its team: a name and either `"all"`
  (every company page not listed by another team, so pages added later too; one such team per company) or a list of
  the company's page names (company spelling, sorted). A page is in at most one team. No team inside another team.
- **held**: where a page was last held when its team stopped holding it (a team removed or the page moved off a box
  that is then removed), so the spec's "Managers above where it was last held" still see a page in no team.
- A page is named by its name (`Company::pageKey`: lower, trimmed, spaces collapsed), as the site's other page rules
  do; the company's pages are `AdPages::pageList` (the company's active Botcake pages with a Facebook page id).

## The rule (one place: `App\Support\OrgChart\TeamPages`)

`TeamPages::visibleTo($userId, $co)` (names), `visibleIds()` (Facebook page ids) and `visibleKeys()` return `null` for
"every page, as today", or the list:
- identity switch off, chart unreadable, Owner or CEO role, role on no level, role on the top level, person in no box,
  box with no level, or no team reachable from the box → `null` (as today);
- not a person of the company, or deactivated → `[]`;
- a box at or below a team → that team's pages (the team holding the box or the nearest team above it);
- a box above teams (Manager levels) → every team under it, plus pages in no team last held under it.

Nothing on the site's own pages calls it yet (out of scope); it is used by the site-read scope (below) and the answers
of the API and page.

## API additions (identity API, spec 379; no new route)

The 379 contract pins the route list, so nothing is added there. The bot's parser (`RemoteChart::fromAnswer`) takes
`chart` as exactly `{v, version, boxes}` and each box as exactly 4 keys, so `chart` is never changed: the new data is a
sibling key `org`.

- `GET chart` → unchanged (`{"chart": …}`). `GET chart?org=1` → `{"chart": …, "org": …}`; its own ETag.
- `PATCH chart/boxes/{id}` takes one more pair of keys: `{"level": "<level id>"|null}` or
  `{"team": {"name": "…", "pages": "all"|["…"]}|null}` (+ `"confirm_move": true`). Those answer `{chart, org}`; every
  379 call still answers `{chart}` only. Bad bodies: 422 `invalid` "Send exactly one of title, parent_id, user_id, level
  or team."; a rule broken: 422 `chart_refused` with the message; pages of another team without `confirm_move`:
  422 `pages_held`.
- `PUT chart` takes `{"mode": "levels", "levels": [{"id"?, "name", "team"?}], "version"}` and
  `{"mode": "roles", "roles": {"<role>": "<level id>"|null}, "version"}` (Owner and CEO only) → `{chart, org}`.
  `mode: "import"` is unchanged.

`GET chart?org=1` (made-up data):

```json
{
  "chart": { "v": 1, "version": 14, "boxes": [
    { "id": "1f0c2a9b7d3e", "title": "Chief Executive", "parent_id": null, "user_id": 3 },
    { "id": "5b8e1c0d9a2f", "title": "Team Glow", "parent_id": "1f0c2a9b7d3e", "user_id": 41 },
    { "id": "77a0d3c2b1e4", "title": "Marketing Staff", "parent_id": "5b8e1c0d9a2f", "user_id": 57 } ] },
  "org": {
    "edited": true,
    "levels": [ {"id": "ceo", "name": "CEO"}, {"id": "manager", "name": "Manager"},
                {"id": "team-leader", "name": "Team Leader"}, {"id": "staff", "name": "Marketing Staff"} ],
    "team_level": "team-leader",
    "roles": { "Admin": null, "CEO": "ceo", "Data Encoder": null, "Data Encoder - OIC": null,
               "Marketing": "staff", "Marketing - OIC": "team-leader" },
    "boxes": {
      "1f0c2a9b7d3e": { "level": "ceo", "team": null },
      "5b8e1c0d9a2f": { "level": "team-leader", "team": { "name": "Glow", "pages": ["Glow Skin PH", "Pet Haven"] } },
      "77a0d3c2b1e4": { "level": "staff", "team": null } },
    "pages": [
      { "name": "Glow Skin PH", "page_ids": ["5001"], "team_box_id": "5b8e1c0d9a2f" },
      { "name": "Lakad Shoes", "page_ids": ["5005"], "team_box_id": null },
      { "name": "Pet Haven", "page_ids": ["5007"], "team_box_id": "5b8e1c0d9a2f" } ],
    "actor_pages": null
  }
}
```

`actor_pages` is the signed actor's own pages by the rule (`null` = every page). A 422 `pages_held`:

```json
{ "error": "pages_held", "message": "\"Pet Haven\" is in the team \"Glow\". Move it to this team?",
  "held": [ { "page": "Pet Haven", "box_id": "5b8e1c0d9a2f", "team": "Glow" } ] }
```

### Site read (spec 360/357): `site_user`

Replies and Results accept one more signed parameter, `site_user=<site user id>`. Absent: exactly as before. Present:
digits only (else 422 `filters`); an active person of the read's company (else 403 `actor`); their pages by the rule
narrow the read: the listed pages that are theirs, or all of theirs when no list was sent (more than the 360 list cap:
422 `filters`); none left: 403 `actor`. A person who sees every page reads as before. It only ever narrows; the cursor
and the Results copy key are bound to the effective list, as in 360. Nav takes no parameter, so `site_user` there is
422 as before.

## Who edits (`App\Support\OrgChart\ChartEditor`)

| Who | Boxes (379 changes) | Box level | Teams and their pages | Levels, role map |
|---|---|---|---|---|
| Owner, CEO | all of the company | all | all, incl. "all pages" | yes |
| Admin (while the 379 Admin switch is on) | all, as 379 | no | no | no |
| Manager (role on a Manager level, in a box) | boxes strictly under their own box | under their box, only levels below their own | under their box; pages free or held inside their subtree; never "all pages" | no |
| Team Leader, staff, anyone else | no (403 `forbidden`) | no | no | no |

Another company's chart: 404 as in 379 (the company is the server's / the signed site's). The /org-chart page opens for
Owner, CEO, Admin (as 379) and Managers; it 404s for everyone else, as before.

## Decisions made here (for review)

1. **The bot's actor is not a person (spec contradiction, D.2).** The spec says the read scope uses the helper "for the
   signed actor". The actor of a site read is the bot's own user id (`X-Site-Read-Actor`), not a site user id, so it
   can't say who is reading. I added the signed `site_user` parameter instead. It is inert until the bot sends it (a bot
   spec), and it is its own commit (`2f41d9f6`) so it can be dropped if another way is chosen. **CPP (spec 388) is not
   merged on main**, so CPP is not covered: when 388 merges, its `cpp()` needs the same three lines after
   `self::pages(...)` (`[$refusal, $pages] = self::teamScope($p, $pages); if ($refusal !== null) return …`).
2. **No new identity route**: 379's contract test pins the route list; levels and roles go through `PUT chart` modes,
   reads through `?org=1`.
3. **`org` is a sibling of `chart`**, never inside it (the bot's strict parser). `GET chart` without `org=1` is unchanged.
4. **Admin** keeps every 379 box change but gets no level, team, levels or roles rights (the spec names only CEO, Owner
   and Managers).
5. **A company's pages** = `AdPages::pageList` (active Botcake pages with a Facebook page id of the company). A page
   without a Facebook id can't be put in a team.
6. **A box with a team** can't be removed or moved to another level until its team is removed ("Remove the team from
   this box first.").
7. **"All pages"**: only Owner and CEO set it, one team per company, = every company page not listed by another team.
8. **Lenient where the spec is silent**: a person in a box with no level, or in a box with no team above or below, sees
   every page; an unreadable chart answers "every page" (today's behaviour) rather than nothing.
9. **Seed**: the team box is named after the company (`Company::name`), placed under the first box holding an active
   CEO or Owner (else the first top-level box, else the top). The command prints user ids, not names.

## Tests

New, all passing (2026-12-16):
- `tests/Feature/Org389/LevelsTest.php` (A.1, A.2), `TeamPagesTest.php` (B.1, B.2, B.3, D.1),
  `ManagerEditTest.php` (C.1 x2, C.2, C.3), `ChartApiOrgTest.php` (D.3 x2), `SeedOneTeamTest.php` (E.1 x2),
  `OrgChartPageTeamsTest.php` (E.2 x2): 16 tests, 485 assertions;
- `tests/Feature/SiteRead/SiteReadTeamScopeTest.php` (D.2 x2, each on both sites): 4 tests.

Existing tests unchanged and passing: `tests/Feature/SiteIdentity` (379, 140 tests), `tests/Feature/SiteRead` (360/357,
172 tests incl. the new 4; `SiteReadLimitsTest::test_357_12` failed once in that run and passed alone: it is timing
based), `tests/Feature/Owner385` (28 tests; its CEO allow list gained two entries, see Full suite). 388 is not on main, so
its tests are not in this branch.

## Full suite

Parallel run (`likha-prun.sh`, 405 units, 10,701 tests) on `716a9515` plus the import fix, 2026-12-16. Five units had a
failure:
- `ExampleTest`, `ItemTableFitScriptTest`: known, fail on main too;
- `AstraReplayCommandTest` (NightRun): known parallel-only;
- `SequencePoolThroughputTest::test_BP_2_H` ("7.96 steps/s", wants 8.0): timing under parallel load; passed alone
  (18 tests, 19,254 assertions);
- `Owner385\CeoComparisonGrepTest` (new, caused by 389): two lines of `OrgChart.php` name "CEO" (the default name of the
  top level and the default role map). Fixed in `178a79bb` the way that test asks: both lines listed in
  `tests/Feature/Owner385/ceo-allow-385.php` with their reason (who sees every page is decided by `isCeoOrOwner` first).
  Owner385 then 28 tests OK. This is the one change to an existing 379/360/357/388/385 test file.

No other failure. After the fixes: `tests/Feature/SiteIdentity` 140 OK, `tests/Feature/Org389` 16 OK,
`tests/Feature/Owner385` 28 OK.

## Screenshots (made-up data)

Rendered by the app's own controller and view in a test with made-up people and pages, opened in a browser.
`docs/specs/389-desktop-levels.png` (levels editor and role map), `389-desktop-team-pages.png` (a team box with its
page list, search, multi-select and which team holds each), `389-desktop-move-confirm.png` (the move confirmation;
the answer was a stand-in with the app's `pages_held` shape, as no database server runs locally),
`389-desktop-manager.png` (a Manager: no levels editor, edits only below their box), `389-phone-levels.png`,
`389-phone-team-pages.png`. An error from the server shows in place under its box (checked with the stand-in too).

## Release steps (write-up only; nothing was run)

1. Deploy as usual (both servers, the usual deploy checks). No migration, no config, no data change.
2. Nothing changes for anyone at deploy: no team exists, so the rule answers "every page" for all; `site_user` is not
   sent by the bot yet; `GET chart` answers as before.
3. On the owner's word only, on Likha: `php artisan org:seed-one-team --company=likha --dry-run`, show the plan, then
   the same without `--dry-run`. People printed as "outside the team: not moved" are placed by hand on /org-chart.
   (The identity switch `site_identity.enabled` must be on for the rule to apply; it is the 379 switch.)

## The way back

- Undo the effect without a deploy: on /org-chart set "Marketing - OIC" and "Marketing" (or every role) to "No level",
  or remove the teams: everyone sees every page again.
- Revert the commits: no migration to undo. The old code reads a stored chart with `org` fine (it ignores the key) and
  drops it at its next write; the teams are then lost, the boxes stay.

## Spec review notes

- Every story has a test named after it; D.2 covers Replies and Results, not CPP (388 not on main; see decision 1).
- The site's own pages are not filtered (out of scope). Nothing changes for people not placed.
- Deviations: the `site_user` parameter instead of the signed actor; Admin's narrower rights; the lenient cases in
  decision 8. Each needs the owner's ruling.

## Correctness review notes

- Untrusted input: box ids (12-hex), level ids (regex), names (length, trimmed), pages (must be company pages; another
  company's page or an unknown page is refused, not ignored), `site_user` (digits, active person of the company), all
  checked inside the chart lock with the editor's rights re-checked on the current chart.
- A Manager's rights are computed from the chart being changed (in the lock), so a Manager moved out of their box
  between read and write is refused, and 409 still applies.
- Every new query is bounded: page lists come from `AdPages::pageList` (company scoped), people by id list, the seed's
  people `limit 2000`; no query selects by id >= 1e9.
- The 379 `chart` shape is pinned by `ChartApiOrgTest` (keys of the chart and of each box, the stored keys).
- Found in review and fixed (`460f3755`): the bot's import (only allowed onto an empty chart) built a fresh chart and
  dropped levels and a role map edited while the chart was empty; it now keeps them (tested in `ChartApiOrgTest`).
- Risk left: the site's own pages don't use the rule yet, so a person in a team still sees every page on the site;
  only the bot's reads (once it sends `site_user`) are narrowed. That is the spec's scope, but it should be said to
  the owner before the seed runs.
