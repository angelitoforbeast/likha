# 411 Org chart API and pages: result

Branch `feat/411-org-chart-api-and-pages`, from d3abd4b1. Nothing pushed, deployed or run on a server; no seed run;
`org:seed-one-team` unchanged and not run. No new table, no migration.

Amendments from the coordinator, built here (saved, not committed, in the main checkout):
- `C:/mira/mira/projects/likha/handoff/411-org-chart-api-and-pages/AMENDMENT-1.md`: team pages on Marketing Summary,
  CPP and the bot's reads of them.
- `C:/mira/mira/projects/likha/handoff/411-org-chart-api-and-pages/AMENDMENT-2.md`: `POST chart/team-pages/claim`.
- `C:/mira/mira/projects/likha/handoff/411-org-chart-api-and-pages/AMENDMENT-3.md`: "Page access follows the org
  chart", a per-company switch (off by default).

Commits: c464584a (spec), d74c9c17 (pages without a Facebook id), e550d2f4 (chart routes), 68fcca49 (tests),
274804b2 (orders-table check once per connection), fc202ec2 (amendment 1), f2a4a6d8 (amendment 2), acbba6d7 (scan-allow
entries and this file), 50bae047 (amendment 3), then this update.

## 1. The company's page list for teams

`TeamPages::companyPages($co)` (used by the `/org-chart` picker, `GET chart/pages`, the team validation and
`visibleKeys`/`visibleTo`) is now:

- the Facebook-id pages as before (`AdPages::pageList`: active Botcake pages with a page id, the company's), plus
- **the company's order pages**: `macro_output.PAGE` of the last 30 days, company-scoped by `OrderPages::scope`, with
  at least 5 orders. This is the Page Settings grid's own count (`PageSettingsGrid::orderCounts`, the same statement and
  the same 10-minute cache per company as `/chatblast/page-settings`; the method was made public with an optional
  company). Order pages are the pages the company really sells through, and the only place a page without a Facebook
  page id has a name (Marketing Summary, CPP and the order pages all group by it).
- Junk is left out (`TeamPages::orderPage`): blank or whitespace, invalid UTF-8, over 255 characters, control
  characters, no letter or digit (`--`), test or dummy rows (`test`, `test2`, `TEST PAGE`, `Dummy Shop`; a word match,
  so `Testosterone Plus` stays), placeholders (`Page 12345`, `Page (no page id)`), the company's "all pages" name, fewer
  than 5 orders in 30 days, nothing in the last 30 days.
- One entry per key (`Company::pageKey`); a page that has a Facebook id is listed once, with its lowest id.

`TeamPages::pickerList($chart, $co)`: `[{key, name, facebook_page_id|null, team_box_id|null}]`, sorted by name. The
`/org-chart` picker shows "no Facebook page id" under such pages. `visibleKeys`/`visibleTo` match pages without an id
by key; `visibleIds()` still returns Facebook ids only.

**Counts per company: not available.** There is no local copy of real data: this worktree's database settings point to
an unreachable server, and the local MySQL container holds only synthetic seeded data. Not measured on production
(no server work in this task). To count on a copy:
`php artisan tinker --execute="foreach(['likha','incepxion'] as \$co){\$p=App\Support\OrgChart\TeamPages::companyPages(\$co);\$i=App\Support\OrgChart\TeamPages::companyPageIds(\$co);echo \$co,' ',count(\$p),' pages, ',count(array_diff_key(\$p,\$i)),' without a Facebook id',PHP_EOL;}"`

## 2. New routes (identity API, `/api/gateway/site/identity/...`)

All are signed and company-scoped exactly as the other chart routes (`SiteIdentityController::run`: the company's
secret, the actor header, active actor of that company; a wrong company's signature is 401 `unauthorized`). Writes run
in `OrgChartStore::change` (the chart's lock, version check, `stale_chart` 409 with the current chart). Errors are the
usual `{"error": code, "message": text}` (+ extras).

### GET `chart/pages`
- Who: the CEO/Owner, an Admin (manages boxes), or a person who may edit the chart (a Manager in their box). Else 403
  `forbidden`.
- 200, with an `ETag` (304 on `If-None-Match`):
  `{"version": int, "pages": [{"key": string, "name": string, "facebook_page_id": string|null, "team_box_id": string|null}]}`
- 422 `chart_unreadable` when the stored chart can't be read.

### PUT `chart/levels`
- Body: `{"version": int, "levels": [{"id"?: string, "name": string, "team"?: true}]}` (highest first; no id adds a
  level, a missing id removes it, `team: true` moves the team level there).
- Who: the CEO or the Owner; else 403 `forbidden`.
- 200: `{"chart": {"v", "version", "boxes"}, "org": {"edited", "levels", "team_level", "roles", "boxes", "pages", "page_access_by_chart"}}`
  (the same `{chart, org}` as every 389 chart write; `page_access_by_chart` added by amendment 3).
- 409 `stale_chart` `{..., "chart": {...}}`; 422 `invalid` / `chart_refused` (e.g. a level still used).

### PUT `chart/roles`
- Body: `{"version": int, "roles": {"<role>": "<level id>" | null}}`.
- Who: the CEO or the Owner; else 403 `forbidden`. 200: `{chart, org}`. 409 `stale_chart`; 422 `invalid` /
  `chart_refused`.

### PATCH `chart/boxes/{box}` (level and team)
- Body: `{"version": int, "level": "<level id>" | null}` or
  `{"version": int, "team": {"name": string, "pages": "all" | [page key or name, ...]} | null, "confirm_move"?: true}`.
- Page keys and names are checked against the company's page list (unknown: 422 `chart_refused` "Choose pages of your
  company."; names 1-255 characters; at most 2000 pages).
- A page another team holds: 422 `pages_held` `{..., "held": [{"page", "box_id", "team"}]}`; the same body with
  `"confirm_move": true` moves it.
- Who: the CEO/Owner anywhere; a Manager only strictly below their own box (else 403 `forbidden`); a box of another
  company is 404 `box_missing`. 200: `{chart, org}`. 409 `stale_chart`.

### POST `chart/team-pages/claim` (amendment 2)
- Body: `{"facebook_page_id": "<digits, up to 32>" (string or integer), "name": "<1-255 characters>"}`, optional
  `"version": int` (checked when sent: 409 `stale_chart`; without it the claim applies to the current chart, so the bot
  can call it right after connecting a Page).
- Actor: the person who connected the Page (any active person of the company).
- The page: the company's page with that Facebook id (its own name), else the given name (spaces tidied). A page that is
  another company's (by its id or its name's company tag) is 422 `chart_refused` "This page belongs to another
  company."; bad input is 422 `invalid`.
- In the lock: the actor's team is the nearest team box at or above the actor's box.
  - `{"added": true, "team_box_id": "<box>"}`: added to that team's list (kept sorted); the chart version moves on.
  - `{"added": false, "reason": "no_team", "team_box_id": null}`: the actor has no box or no team at or above it.
  - `{"added": false, "reason": "all_pages", "team_box_id": "<box>"}`: the actor's team has "all pages".
  - `{"added": false, "reason": "held", "team_box_id": "<holder box>"}`: a team lists it, or an "all pages" team holds
    it (a company page). Idempotent: a second claim answers `held` and changes nothing.

The contract table in `docs/specs/379-site-accounts-api.md` has the four new rows.

## Amendment 1: team pages on Marketing Summary and CPP

Rule (`TeamScope`, from `TeamPages::visibleTo`): a person in a team sees only their team's pages; a Manager the teams
under them; the CEO, the Owner, people not placed in a team, and everyone while the identity switch is off see every
page as before. Pages are matched by name without case or whitespace, so pages without a Facebook id work.

- `/owner/private` page list; `item-summary` (rows and skipped pages, after its cache; also used by `/item`);
  `data` (one page outside the team: 403; `all`: the team's pages summed, its own cache entry); `breakdown` (matrix
  pages and the item filter; one page outside the team: 403); `page-range-breakdown` (403 outside); `edit-logs` (the
  team's pages); `ad-delivery` (pages kept to the team); `action/logs` (403 outside). `daily` is CEO-only, unchanged.
- `/ads_manager/cpp` (matrix, ad groups, freshness; the view's TOTAL sums the rows shown), `snapshot` (saves the
  person's pages only), `timeline/data` (snapshots, EOD spend and ad pages narrowed in SQL), `timeline/hourly`,
  `timeline/hourly-totals`, `timeline/detail`. `/ads_manager/cpp/data` has no controller method (dead route, as before).
- Bot reads: `cpp_timeline`, `cpp_hourly`, `cpp_hourly_totals` now pass `_team_pages`; `/reads/cpp` filters by name
  (before: Facebook ids only, so a team holding only pages without an id was refused with `actor`). The
  `marketing-summary*` reads were already team-filtered by page key (spec 389) and are unchanged; they now also get the
  pages without a Facebook id through `visibleTo`.

## Amendment 3: "Page access follows the org chart" (per-company switch, off by default)

- Stored as the app_settings row `company.<co>.org_chart.page_access_by_chart` (`TeamPages::BY_CHART`, read and written
  only under the company's own key, like the chart, never the plain key; so one company's switch is never another's).
  Unset or `0` = off = today's rule. Not set for any company by this build, so nobody loses access at release.
- `/org-chart`: a card "Page access follows the org chart" with the sentence "When on, only the chart gives access to
  pages: the CEO, the Owner and people on the top level see every page, a team member sees their team's pages, a Manager
  sees the teams under them, and anyone not placed in a team sees no pages. When off, people not in a team see every
  page." and an on/off checkbox, shown to the CEO and the Owner only. It sends `PUT /org-chart/page-access`
  `{"on": bool}` -> 200 `{"page_access_by_chart": bool}`; a Manager or Admin who may open the page gets 403
  `forbidden`; a non-boolean 422 `invalid`. It is a company setting, not a chart change (the chart version stays).
- Identity API: every `org` answer (`GET chart?org=1` and every chart write's `{chart, org}`, the `/org-chart` page's
  data too) now ends with `"page_access_by_chart": bool`, so the bot follows the same switch.
- The rule when on (`TeamPages::resolve(..., byChart: true)`):
  - role CEO or Owner: every page;
  - a person in a box on the top level (the box's own level, else their role's level, is the first level): every page;
  - a person whose box is in a team or under one: that team's pages; a Manager: the teams under them (and the pages
    they last held, as in 389);
  - anyone else: none: not placed in the chart, or placed in a box with no team at, above or below it (for example a
    box under the CEO with no level). Their role's level does not matter when they are not placed.
  - an unreadable chart: none for everyone but the CEO and the Owner (closed; off it stays "every page" as before).
  - Pages a team member connects join their team (amendment 2) and are seen by the team once the page is in the
    company's list (a connected page has its Botcake page id row, so it is).
- Reads the switch affects (every consumer of `TeamPages::visibleTo` / `visibleIds`); when on, a person with no pages
  gets empty lists on the site and 403 on single pages, and the bot's reads answer 403 `actor`:
  - Site pages (amendment 1): `/owner/private` and its `data`, `item-summary` (and `/item`), `breakdown`,
    `page-range-breakdown`, `edit-logs`, `ad-delivery`, `action/logs`; `/ads_manager/cpp` and its `snapshot`,
    `timeline/data`, `timeline/hourly`, `timeline/hourly-totals`, `timeline/detail`.
  - Bot page reads (`GET /api/gateway/site/reads/page/{key}`, `SitePageReadController::person`, which refuses a person
    with no pages before any read): `order-summary`, `pending-rate`, `encoding-timetable`, `address-search`,
    `purchases`, `macro-orders`, `checker1`, `checker1-idle-summary`, `checker1-ai-logs`, `marketing-summary`,
    `marketing-summary-columns`, `marketing-summary-page`, `marketing-summary-breakdown`, `marketing-summary-daily`,
    `marketing-summary-edit-logs`, `ads_daily_output`, `cpp_timeline`, `cpp_hourly`, `cpp_hourly_totals`, `retrieve`,
    `retrieve_export`, `rts`, `hold`, `hold-download`, `supply` (and their exports).
  - Signed reads `replies`, `results` (`teamScope`, by Facebook id), `cpp` (by name); export downloads
    (`SiteExportController` through `SiteReadController::pagePerson`).
  - Identity API: `GET chart?org=1` `org.actor_pages` (the actor's own list: `[]` for a person not placed).
  - Note: the page reads above refuse a person with no pages even for keys whose data is not by page (e.g.
    `address-search`, `checker1-ai-logs`), because the 389 check runs for every page read. Other site pages (outside
    Marketing Summary and CPP) are not team-filtered on the web and are not changed by the switch.

## Tests

New: `tests/Feature/Org411/PagesWithoutFacebookIdTest.php` (picker, junk rule, team visibility),
`tests/Feature/Org411/ChartPagesApiTest.php` (each route: happy path, Manager outside their part, stale 409,
`pages_held` then confirm, wrong company), `tests/Feature/Org411/TeamPageClaimTest.php` (added, held, idempotent,
no_team, all_pages, stale version, other company's page, wrong signature, untrusted input; SQL narrowing),
`tests/Feature/SiteRead/Pages/TeamPagesOnMarketingPagesTest.php` (per role: staff, Manager, other team, CEO, Owner,
not placed; CPP page and timeline data, bot cpp reads, Marketing Summary routes).

Full suite (`bash /c/tools/likha-prun.sh <worktree> <outdir> 12`) on f2a4a6d8: 418 units, 11,162 tests, 8 units with
a failure. **No new failure against d3abd4b1** once the one real catch was fixed:
- `Company/CompanyScanTest` (no new unfiltered read): the two new `BotcakeChat` lookups (`SiteReadController::cpp`,
  `OrgChartStore::claim`) needed a reviewed reason; added to `tests/Feature/Company/scan-allow.php` (same reason as the
  existing `CppRead::scoped` entry, and the claim's other-company check). Passes now.
- Baseline at d3abd4b1 (409 result): `ExampleTest`, `Item/ItemTableFitScriptTest`, `Chatblast/SequencePoolThroughputTest`,
  `NightRun/AstraReplayCommandTest`, `OwnerPrivate/MarketingSummaryPerfTest` S_395_1 and S_395_3.
- `OwnerPrivate/Read395PinTest` "data-marketing" and "daily-ceo": fail the same way on d3abd4b1 today (checked in a
  temporary worktree of d3abd4b1: the daily page's default dates follow today's date, and the data pin's statement list
  differs on the base too). Not caused by 411. (The CEO's data pin passes: the CEO and the Owner skip the team lookup.)
- Load-only, passing when run alone: `Chatblast/BigBroadcastTest`, `Chatblast/GatewaySendStallsTest`,
  `NightRun/AstraAddressRulesTest`.

Run alone, all passing: `tests/Feature/Org411` (12 tests, 354 assertions), `SiteIdentity` (168), `Org389` (16), `TeamPagesOnMarketingPagesTest` (5 tests, 268 assertions),
`OwnerPrivate/MarketingSummaryReadTest` (17), `Company/CompanyScanTest` (6).

After amendment 3 (50bae047): full suite 418 units, 8 with a failure, again **no new failure against d3abd4b1**. The
same baseline and date-dependent failures as above; under load (the machine was also running other worktrees' suites)
`Company/381` hit PHP's 300 s limit and `MetaAds/CreativePerAdTest`, `Chatblast/BigBroadcastTest`,
`NightRun/AstraAddressRulesTest` failed; run alone they pass (`Company/381`: 94 tests; `CreativePerAdTest`: 9;
`BigBroadcastTest`: 10). Run alone after amendment 3: `Org411` (13 tests, 399 assertions; switch route, chart answer,
claimed page seen with the switch on, unreadable chart), `TeamPagesOnMarketingPagesTest` (7 tests, 364 assertions;
off/on per role, not placed, placed without a team, top-level box), `Org389` (16), `SiteIdentity` (168), `SiteRead`
(323).

## Risks and notes

- Two existing tests were changed, append-only: the 379 `IdentityContractTest::ROUTES` lists the four new routes (the
  test fails on any route outside the contract), and the 389 `ChartApiOrgTest` key list of `org` ends with
  `page_access_by_chart` (amendment 3 asks for the field; the test pins the exact keys). Every other 379/389 test is
  unchanged and passes.
- Amendment 3 interpretation to confirm: when on, a person placed in a box with no team at, above or below it (and not
  on the top level) sees no pages, like a person not placed; an Admin is not CEO level (sees pages only through the
  chart); an unreadable chart closes pages for all but the CEO and the Owner.
- A cache miss of the order counts runs the Page Settings grid's grouped statement inside the request that needs the
  page list (team visibility on reads, the identity routes); cached 10 minutes per company. Not timed on real data.
- `visibleIds()` stays Facebook-ids-only (as the spec says): id-based reads (replies, results,
  `SiteReadController::pagePerson`) still refuse a person whose team holds only pages without an id (`actor`).
- `org:seed-one-team` reads `companyPages`, so it would now see the order pages too; it was not changed or run.
- The web pages read the person's team on each request (identity switch, person, chart, page list); the CEO and the
  Owner skip it.
- A team member's `data?page_name=all` is a new cache entry per team; the CEO's stays the same entry.
