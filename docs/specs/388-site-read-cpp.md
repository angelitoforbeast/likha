# 388 / 091: CPP on the bot's Sites screens, one per company

## Why
The owner wants the bot (incepxionbot) to show the site's data, starting with CPP (/ads_manager/cpp), separately per company: the Likha site's CPP on the Likha site screen and Incepxion's on the Incepxion one. Today the bot shows only Replies and Results from each site, through the site's signed, view-only read API (site spec 357, page scope in 360; bot spec 075 Sites screens, 089, 090). CPP is the next screen. View only: no edits, no snapshot saving.

## Read first
- Site: docs/specs/357-site-read-api.md (+ result), 360-site-read-page-scope.md (+ result); routes/api.php (`/gateway/site/reads`), app/Http/Middleware/SiteReadGuard.php, app/Http/Controllers/SiteReadController.php; app/Http/Controllers/CPPController.php (`index`, `data`; ignore `saveSnapshot`) and its view/JS; App\Support\Company (each company's rows: never pick a company or rows by id >= 1e9; use the helpers).
- Bot: docs/specs/075*, 089*, 090*; app/SiteReads/* (SiteReader, ReadGuard, LimitedSink, Outcome), app/Http/Controllers/SiteReads/SitePageController.php and SiteDataController.php, app/Http/Middleware/EnsureSiteReader.php, routes for the Sites screens, resources/js/pages/sites/{index,replies,results}.tsx, resources/js/lib/site-look.ts, resources/js/components/site-shell/site-sidebar.tsx, app/Roles/RouteMap.php.

## Decisions already made
| Decision | Why |
|---|---|
| Same pattern as Replies/Results: site adds `GET /api/gateway/site/reads/cpp` behind SiteReadGuard (same signing, actors, rate limits, 405 for other methods, same error shape and codes); bot adds a CPP screen + data route under the existing Sites screens. | Proven, reviewed path. |
| Per company: the read answers with the data of the site's own company only (the company of the host the request is signed for, as Replies/Results do). The bot shows it under that site. No cross-company data, ever. | The owner: "per company". |
| Same numbers as the site: the read reuses CPPController's own calculation (extract a shared service if needed; the site page must render exactly as before — pin it with a test). Same filters the site page has (date range, and any page/item filters it supports), validated with a 422 `filters` on bad input. | One source of truth. |
| Page scope as spec 360: the read limits rows to the pages the signed actor may see, exactly as Replies/Results do. | Same access rule. |
| View only. No snapshot, no edits, no writes on either side. | First step. |
| Bot access: the same rule as the existing Sites screens (EnsureSiteReader and the 090 rules when site accounts are on). The CPP item appears in the site's sidebar next to Replies/Results where those appear. | No new access model. |
| Bounded: every query has a bound using an existing index, a row cap (answer 503 `too_large` rather than a partial list), and the 357 time limits. Show EXPLAIN for the main queries in the result. | Live tables, millions of rows. |

## Stories (cases become tests)
- S-388.A.1 Signed read for Likha with a date range returns Likha's CPP rows and totals equal to CPPController's numbers for the same filters (test with made-up rows for two companies; Incepxion rows never appear).
- S-388.A.2 Same for Incepxion's host: only Incepxion rows.
- S-388.A.3 Bad filters → 422 `filters`; unsigned/changed request → 401; actor not listed → 403; POST/HEAD → 405; disabled → 404 `not_enabled` (as 357).
- S-388.A.4 Page scope: an actor limited to some pages gets only those pages' rows (as 360).
- S-388.A.5 The site's /ads_manager/cpp page and /ads_manager/cpp/data answer exactly as before for a CEO and a marketer (pin test).
- S-388.A.6 Too many rows → 503 `too_large`, never partial.
- S-091.B.1 A site reader opens Sites → Likha → CPP: sees the table with the site's columns and totals, the date filter, and loading/empty/error states in the site look. Same for Incepxion.
- S-091.B.2 The bot never stores the CPP answer in props or the database; the screen fetches from the bot's data route, which calls the site read (as Replies/Results).
- S-091.B.3 A user who may not open the Sites screens gets the same refusal as for Replies/Results; the CPP sidebar item is missing for them.
- S-091.B.4 Site answers 4xx/5xx/slow → the screen shows a clear error message, nothing else breaks.
- S-091.B.5 Phone width: the table scrolls sideways; header row stays readable.

## Done when
- The stories have passing tests in their repo; existing site-read tests (357/360) and bot Sites tests pass unchanged.
- Site full suite adds no new failures vs the known list; bot test suite, lint and typecheck pass (or add no new failures vs base — say which).
- Each result file lists: the API contract (path, params, response JSON with a sample of made-up data), release order (site first, then bot; the bot screen must handle the site not having the route yet with the error state), switches needed (e.g. app_settings row or env, none if none), and the way back.
- A screenshot of the bot CPP screen with made-up data (desktop and phone) saved in the bot's docs/specs as 091-*.png, if you can run the app locally; if you cannot, say so.

## Out of scope
Editing, snapshots, other pages than CPP, changes to signing or access models, the site-accounts switch itself.

## Threat model and risk
Untrusted: request path, query, headers, body on the site; the site's answer on the bot (validate shape and size, escape all text). Trusted but checked each request: site identity, signing secrets, actors row. Main risks: cross-company data, page-scope leak, slow queries on live tables, changing the existing CPP page. Risk: high. Separate Spec and Correctness review notes in each result.
