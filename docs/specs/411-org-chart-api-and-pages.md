# 411 Org chart for the bot's editor: pages without a Facebook id, and the API writes for levels, roles and teams

Base: `d3abd4b1` (live). Work branch: `feat/411-org-chart-api-and-pages`.
Save this text as `docs/specs/411-org-chart-api-and-pages.md` in your first commit; fill `docs/specs/411-org-chart-api-and-pages.result.md` at the end.

## Why

The owner wants the org chart edited like a flow builder on the bot (the site's front end), stored here as today (spec 379/389: one chart JSON per company, OrgChartStore, ChartEditor). The chart decides what each person sees: a team's pages are the pages that team handles, the pages its people see, and the pages that count for its incentive (one list). Two gaps:

1. **Pages without a Facebook page id cannot be put in a team.** The team picker lists `AdPages::pageList` = active Botcake pages *with* a Facebook page id (389 result). The company also sells through pages that have no Facebook page id (they appear in the company's orders/ad data by name only). They must be pickable, kept by name (`Company::pageKey`), exactly like the others.
2. **The bot cannot edit levels, the role map or teams.** The identity API (`routes/api.php`, spec 379: `GET/PUT /chart`, boxes, moves) has no writes for 389's levels, role map, box level and team pages, and no list of the company's pages for a picker. The `/org-chart` page does these through `OrgChartPageController` and `ChartEditor`.

## What to build

1. **The company's page list for teams** (one function used by the `/org-chart` page picker and the API): every active page of the company, each `{key, name, facebook_page_id|null, team_box_id|null}`, sorted by name. Pages with a Facebook id as today; plus the company's pages that have none. Find the source the site already uses for page names (e.g. the pages the Marketing Summary / CPP / order pages group by, page settings or nav pages) — choose the one that names the company's real selling pages, say which in the result, and make sure junk values (blank, test rows) are not listed. A page with no Facebook id is matched by key wherever team visibility applies (`TeamPages::visibleKeys`/`visibleTo`); `visibleIds()` keeps returning Facebook ids only.
2. **Identity API writes and read**, same auth, signing, actor rules, company scoping, locking, version/409-stale and error shape as the existing chart routes, each running the same `ChartEditor` rules as the `/org-chart` page (CEO/Owner anything in the company; a Manager only their own subtree):
   - `GET /chart/pages` — the list of item 1.
   - `PUT /chart/levels` — body as the page's levels save.
   - `PUT /chart/roles` — body as the page's role-map save.
   - `PATCH /chart/boxes/{box}` also accepts `level` and `team` (`{"name": ..., "pages": "all" | [keys]}` or `null`), plus `confirm_move: true` to move pages held by another team (otherwise the existing `pages_held` 422 with the `held` list).
   Update the shared contract doc (`docs/specs/379-site-accounts-api.md` or the contract file it names) with these routes.
3. **Likha's teams**: no seed run here; the owner places people in the editor. Leave `org:seed-one-team` as it is.

## Constraints

- No new table; the chart stays in its app_settings rows. No change to existing response fields (379/389 contract tests must pass unchanged).
- Never pick a company by an id ≥ 1e9; company by its slug as the rest of the code does.
- Commit messages: no attribution lines, no personal names; spec number allowed. Never bare `git stash`. Never open `.env` files (copy from `C:/mira/mira/projects/likha-wt409` with cp if needed).
- Threat model: the API is signed and called only by the bot; inputs (titles, names, page keys) are untrusted text: validate lengths and keys against the company's list; never trust a page key not in item 1. Risk tier: medium-high (access rules: who sees which pages).

## Done when

1. The `/org-chart` page picker lists pages without a Facebook id; assigning one to a team makes it visible to that team only (test).
2. Each new API route: happy path, Manager outside subtree refused, stale version 409, `pages_held` then confirm, wrong company refused (tests).
3. Existing 379/389 tests unchanged and passing; full suite (`bash /c/tools/likha-prun.sh <worktree> <outdir> 12`) adds no new failures vs d3abd4b1.
4. Result lists the page source chosen with counts per company from a local copy if available, and the exact request/response shapes of the new routes.

## Budget

Medium job. Two attempts per failing step, then stop and report.
