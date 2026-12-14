# Spec 380: Company leaks and slow pages after the second company joined

**Project:** Likha / Incepxion site (incepxion.pro and likhaaitech.com: one app, one database, companies `likha` and `incepxion`)
**Stack:** Laravel 11, PHP 8.4, MySQL 8.4 (RDS), Blade + Alpine, PHPUnit (`bash /c/tools/likha-prun.sh` for the full suite)
**Shape:** bug · **Weight:** architectural · **Risk tier:** high (money totals shown to the wrong company; live tables of millions of rows)

> Committed with the work as `docs/specs/380-company-leaks-slow-pages.md`. Names no people and no decision ids.

---

## Why

On 2026-12-14 the second company's data was moved into this app. Since then, some pages mix the two companies' rows, and some pages became very slow.

- **The remittance page** (`/jnt/remittance`, `JntRemittanceController@index`) sums `from_jnts` for both companies. Its three queries never filter `host_scope`. A 15-day range took 50.6 s and examined 3.7M rows, because `DATE(signingtime)`/`DATE(submission_time)` and `LOWER(status)` stop the indexes being used.
- **The company read-scan test** (`tests/Feature/Company/CompanyScanTest.php`, `CompanyReadScan.php`) did not catch it. One `Company::host()` call anywhere in a method marks every table read in that method as filtered.

A read-only sweep of e53f4590 and the nginx and RDS slow logs found:

**Unscoped reads of company data (fix all):**

| # | Where | Table | What mixes |
|---|---|---|---|
| A1 | `JntRemittanceController.php:104,114,124` | `from_jnts` | delivered COD, shipping cost, pickups, SF anomalies (money totals) |
| A4 | `ItemController.php:68` | `ads_manager_reports` | page-name dropdown lists both companies' pages |
| A6 | `LikhaOrderImportController.php:140,160` | `likha_orders` | order list and page dropdown on `/likha_order/view` |
| A7 | `ItemTypeMappingController.php:47,103` | `macro_output` | "unmapped item names" and the item-name list |
| A2 | `JntSupplyController.php:532` | `ads_manager_reports` | spend per `page_key`. Verify first; fix if it can mix |
| A3 | `JntOrderUiController.php:160,488,523` | `macro_output` | filtered only by `PAGE`. Verify that every entry point checks the page belongs to the viewer's company; fix if not |

**Slow pages since the move** (nginx `urt`, RDS slow log, 2026-12-14 15:19–18:19 UTC):

| Route | Worst | Slow statement |
|---|---|---|
| `/jnt/remittance?start_date&end_date` | 50.6 s, plus one 499 | `from_jnts` aggregate on `DATE(signingtime)`, `LOWER(status) LIKE`; 3.70M rows examined |
| `/jnt/hold?…` (`JntHoldController@index`) | 60 s (504) | `macro_output` LEFT JOIN `from_jnts` on waybill with `EXISTS (macro_output_pages … host_scope)`; count, `GROUP BY ITEM_NAME` and label selects each 15–19 s, 9.1–9.2M rows examined |
| `/owner/private/item-summary` (`OwnerPrivateController@itemSummary`) | 24.8 s | `page_settings` `provider=? AND active=? AND key LIKE ? ORDER BY id`: 12–14 s, ~670k rows examined for 6.5k sent. `ads_manager_reports SELECT DISTINCT page_name WHERE host_scope=?`: 8.8 s, 1.32M rows. `macro_output` aggregate: 5.6–7.8 s, 147k–313k rows |
| `/owner/private` | 8.9 s | same family as above |

**Not in this spec** (a separate spec follows): the about 55 other index-defeating filters (`DATE(day)` on `ads_manager_reports`, `whereDate`, `LOWER(TRIM(PAGE))` inside `Company::scope`, and so on). Do not touch `Company::scope` here.

## Stories

Add to `qa/stories.md` under `## Slice 380 – Company leaks and slow pages`.

| Case | Type | Given / When / Then |
|---|---|---|
| S-380.1 | negative | One Likha and one Incepxion delivered `from_jnts` row on the same date with different COD. A Likha user sees only the Likha totals on `/jnt/remittance`, and an Incepxion user only theirs, for every total on the page (delivered COD, shipping, pickups, anomalies) |
| S-380.2 | happy | With one company's data only, remittance totals are identical to e53f4590's for the same range (same numbers, same rows) |
| S-380.3 | edge | Rows with `host_scope` NULL count as the default company, exactly as `JntRows::scope` treats them |
| S-380.4 | edge | A range covering month and day boundaries (start Nov 30, end Dec 1, rows at 23:59:59 and 00:00:00) gives the same rows as the old `DATE()` filter |
| S-380.5 | negative | Same two-company setup for A4, A6 and A7: each list or dropdown shows only the viewer's company. A2 and A3 get the same test if they can mix |
| S-380.6 | happy | `EXPLAIN` of each rewritten remittance query uses an index range (type `range` or `ref`), not `ALL`. The test asserts the plan on the test database, or the result records the production `EXPLAIN` taken read-only |
| S-380.7 | happy | `/jnt/hold` for a 15-day range finishes under 5 s on a production-sized copy, or the result shows the production `EXPLAIN` before and after with rows examined cut by at least 10×. Same totals as before for one company |
| S-380.8 | happy | `/owner/private/item-summary`: the `page_settings` lookup and the `ads_manager_reports` distinct page names no longer scan hundreds of thousands of rows (index, or a cached per-company list that refreshes when page settings change). The page shows identical numbers |
| S-380.9 | negative | **The read-scan test catches the remittance shape:** a method with `Company::host()` plus an unscoped `DB::table('from_jnts')` is flagged. Each statement that reads a company table must carry a scope helper on its own chain. `CompanySetting::` and `CompanyConfig::` no longer count as row scopes. The table list is built from `CompanyMove\Catalog` (every `host`, `pages`, `page_ids` table) instead of a hand-written regex, with a test that fails when a Catalog company table is missing from the scanner. Re-run it: any newly flagged site is either fixed in this spec (if it mixes money or lists people see) or listed in the result for the follow-up, never silently allow-listed |
| S-380.10 | happy | **Two-company route test:** seed `from_jnts`, `macro_output`, `likha_orders` and `ads_manager_reports` for both companies with different values. Call the routes above as a Likha user, then as an Incepxion user, with `DB::listen`, and assert that no query on those tables lacks a `host_scope` or page predicate |

## Constraints

**Decisions already made** (settled with the owner; don't reopen them unless something is actually broken):

| Topic | Decision |
|---|---|
| Scope | Fix every leak listed, the four slow pages, and the scan gap. The broader index sweep is a follow-up spec |
| Totals | A page shows only the viewer's company. Numbers for one company must not change |
| Indexes | Allowed if `EXPLAIN` shows they are needed. Each new index is its own migration with an online `ALGORITHM=INPLACE, LOCK=NONE` (fail if MySQL can't do it online), and the result states the table size and expected build time. Index migrations are released separately, off-peak, by the reviewer |
| HR attendance tables | Not in this spec (needs a decision on whether the devices are shared) |

**Threat model.**
- **Untrusted:** query parameters (dates, page names, filters).
- **Trusted:** repo, config.
- **High risk:** totals shown across companies, and statements on tables of millions of rows. Never run unbounded statements against production; production access is read-only and goes through the reviewer.

**Rules**
- Don't start other Claude Code sessions; use subagents inside this session.
- Talk only to the reviewer. Plan first, then build.
- No `Co-Authored-By`, `Claude-Session` or "Generated with Claude Code" lines. Comments, commits and branch names name no people or decision ids.
- Bug shape: for each leak and each slow page, write the failing test first (the two-company test, or the `EXPLAIN` assertion). Show it red, then fix.
- Use the existing scope helpers (`JntRows::scope`, `Company::scopeHost`, `Company::scope`, `OrderPages::scope`); no new scoping style.
- Rewrite `DATE(col) BETWEEN a AND b` as `col >= a 00:00:00 AND col < (b + 1 day) 00:00:00`. Keep `DATE()` only in `SELECT` and `GROUP BY`. Drop `LOWER(status)` only after confirming the column collation is case-insensitive (state it in the result).
- Base: `main` at e53f4590 or later. Branch `fix/380-company-leaks-slow-pages`. Another branch (379) is changing `AccountRoles`, `OwnerUsersController` and adding `SiteIdentity`. Don't touch those files, and expect a merge on `tests/Feature/Company/scan-allow.php`.

## Budget
- Attempts: at most 2 tries at the same step; then stop and report.
- Size: medium to large. If the scan rework flags more than about 30 new sites, stop and report the list before fixing them.

## Done when
- [ ] Cases S-380.1–S-380.10 pass, each with a test named after its id, with a red line per fix in the result.
- [ ] Full suite: no new failures beyond the known list in `docs/specs/372-company-data-move.result.md`.
- [ ] The result lists:
  - every index migration (table, size, online or not);
  - the `EXPLAIN` before and after for each slow statement;
  - the newly flagged scan sites and what was done with each.
- [ ] `qa/stories.md` is updated; the result is filled in.

## Out of scope
- `Company::scope`'s `LOWER(TRIM(...))` and the other ~55 index-defeating filters (follow-up spec).
- HR attendance tables (`zk_*`, `hr_employee_schedules`).
- Any change to the move tool.
- Deploying.

## Report back
Fill in `docs/specs/380-company-leaks-slow-pages.result.md`, commit it with the work, and message the reviewer. Push the branch only.

The result carries:
- the green output;
- the accepted findings;
- **Merge danger**: door type, blast radius, how to revert. Code and index migrations are listed separately, so they can be released apart.
