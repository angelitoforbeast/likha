# 455 — Overall Summary opens fast

## Why
After spec 453 (see docs/specs/453-summary-overall-ids.md and its result), GET /summary/overall/data works but is slow: 19 s and 47 s in production, 12.3 s measured in-process for 30 days (4.2 s for 7 days) at low load. The owner wants it fast. Measured per step, 30 days, Likha company (SummaryOverallController::data):

| Step | ms |
|---|---|
| Order-id paging `SELECT mo.id, mo.ts_date ... ORDER BY ts_date, id LIMIT 2000` (49 pages, first ~500 ms, avg ~104) | 5,089 |
| INSERT INTO _mo_norm by id (49) | 1,168 |
| CREATE _jnt_agg (from_jnts by waybill, GROUP BY) | 1,625 |
| Items aggregate (LEFT JOIN _jnt_agg, money-cast per row) | 1,539 |
| Shipped aggregate per page_key | 1,252 |
| Shipped aggregate per day_key + page_key (All Pages) | 1,193 |
| Order aggregate | 209 |
| Ads aggregate | 160 |

Each keyset page re-evaluates the company clause (`EXISTS(macro_output_pages ...) OR (NOT EXISTS ... AND LOWER(TRIM(COALESCE(PAGE,''))) IN (<100+ names>))`) and sorts across the whole remaining date range.

## Target (done when)
1. **Cold** (nothing cached) 30-day All Pages request: total SQL time at most half of the 453 baseline, measured the same way in a test-sized fixture by counting/timing is not possible — so instead: (a) the id step reads each day of the range once — one id SELECT per day with `ts_date = ?` (equality on the ts_date index, no ORDER BY over the range), at most one day's ids held in PHP, inserted in chunks of `$moNormBatch`; prove with a DB::listen test that the number of id SELECTs equals the number of days in the range (plus nothing), and no statement in the id step has ORDER BY; (b) the shipped aggregate runs ONCE (day_key + page_key level) and the page-level numbers are rolled up from it in PHP — every page-level number must equal what the old separate query gave (sums, counts; any average such as delay must be a weighted average by the same denominator; COUNT DISTINCT must not be double-counted across days — if a page-level distinct count can't be rolled up exactly, keep that one query and say so); (c) COD is cast to a number once, on insert into _mo_norm (a new numeric column, safe cast that never fails on dirty text in MySQL strict mode — read the existing $castMoney / $codClean helpers and the comment about strict mode, and reuse the same cleaning), and later queries read the numeric column instead of re-casting cod_raw. Results byte-for-byte equal to before for the existing SummaryOverall tests (they have 840 assertions).
2. **Warm**: the whole JSON response of data() is cached (Laravel Cache, the app's default store) for 10 minutes, keyed by company, the logged-in user's access flags that change the output (read the code: $isCEO etc.), and every request parameter (dates, page, item, and any other). The page's existing **Refresh** button bypasses the cache and stores the fresh result (send a `fresh=1` param from the page JS, resources/views/summary/overall.blade.php; read how Refresh calls the endpoint). A second open of the same range within 10 minutes answers from cache. Test: second call runs no macro_output SQL; Refresh call does; two companies never share an entry; a non-CEO never gets a CEO's cached numbers if the output differs by role.
3. **Pre-warm**: a scheduled command `summary:warm` (routes/console.php, like the existing supply jobs — read them) that, for each active company on the server, computes and caches the page's default request (last 30 days, All Pages, All Items, the default user flags of a CEO) every 10 minutes, with `withoutOverlapping()` and `onOneServer()` if the other jobs use them, so the owner's first open of the day is instant. It must run as each company (Company::as) and log one line with ms per company. Test the command fills the same cache key the page reads.
4. One-company path and the company isolation tests stay green; no row of another company leaks into a company's numbers or cache.
5. Tests: the related folders green — tests/Feature/SummaryOverall*, Company/453, Company/368b/B, 368g, 368h, 368i, ControllerSmokeTest — plus new tests for 1–4 that fail on the old code (show it). Full suite: no new failures (C:\tools\likha-prun.sh runs plain phpunit which would load the other worktree's classes; use a copy with the bootstrap like C:\Users\Forbeast\AppData\Local\Temp\claude\2e760ef270dbe960\a4a4c79e-cc36-40fa-9909-6277e4ca57f2\scratchpad\tools\prun453.sh, retargeted to likha-wt455).

## How to run tests
vendor/ is a junction to another worktree; always run: `bash "C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/a4a4c79e-cc36-40fa-9909-6277e4ca57f2/scratchpad/tools/t455.sh" <phpunit args>`.

## Constraints
- Files: the controller, the blade/JS of the page (only the fresh param on Refresh, and optionally a small "as of HH:MM" note showing when the cached numbers were computed — English), a new console command, routes/console.php, tests, docs. No migrations, no new real tables or indexes, no change to the encoder write path.
- Keep the 368h rule: macro_output_pages is read only in a plain SELECT, never inside CREATE/INSERT ... SELECT.
- All values bound; never interpolate request values. Page text in English.
- No real customer or employee names/phones in tests. Never open .env.
- Commits conventional (perf(summary)/feat(summary)/test(summary)/docs(specs)), no Co-Authored-By, Claude-Session or "Generated with" lines, no mention of Mira, Arnel, Angelito or any assistant.
- Threat model: endpoint is CEO/Owner-only; cache keys must include company and role flags so no data crosses companies or roles.
- Budget: large job; 2 attempts per failing step, then stop and report what you need.

## Report back
Write docs/specs/455-summary-overall-fast.result.md and commit it. Reply with: head sha, commits, files, test counts (any red named), the SQL statement list of one 30-day request in the test fixture before vs after (counts per step), and the risks for live MySQL (the per-day id SELECT plan; the cast; cache size per entry in KB).
