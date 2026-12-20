# 452: J&T Remittance opens fast, cold or warm

## Why
/jnt/remittance with a 20-day range (e.g. 2026-12-01..2026-12-20) on likhaaitech.com:
- Warm (data in the database's memory): 2.6–3.1 s, almost all server time (1 day = 0.17 s, 5 days = 0.76 s).
- Cold (first open after the page sat unused): 41 s (browser gave up; the query finished at 48 s), 11 s on reload; 22.7 s on Dec 19 and 44.7 s on Dec 20.
- Cause (slow query log, EXPLAIN on production): the "delivered" query reads the range through idx_from_jnts_signingtime by date only — 240,706 rows for Dec 1–20, of which 65,334 are the viewed company's and 175,372 the other company's — and looks up every full row for host_scope and status, then a temp table and sort. "Picked" and the shipping-fee check read ~451k rows the same way through idx_from_jnts_rts_cover. from_jnts is 6.3 GB; the 24 GB buffer pool is full, so these rows are pushed out between visits and come from disk.
- Nothing was locked; CPU normal. It is reads, not blocking.

## Stories
- S1 (P1) Likha (host_scope = its token) opens Dec 1–20: same rows and totals as today; the three queries read only Likha's rows of the range, from an index, with no full-row lookups. Target: ≤ 1 s server time warm, and cold a small fraction of today's 41 s.
- S2 (P1) Incepxion, the server's default company (scope: host_scope IN (co, '') OR NULL), opens the same range: same rows and totals as today, only its rows, also from the index.
- S3 (P1) Past Manila days come from a cache of their raw daily numbers; after any change to that company's J&T rows (upload, track sync, any writer), the next open shows the new numbers. Never stale.
- S4 Today (Manila) and any future day are always computed fresh, never cached.
- S5 Fee settings are not cached: a rate change at /jnt/fee-settings shows at once on the next open (rates are applied after the cached raw numbers, as today).
- S6 Before the index is built (it ships in database/migrations/later/), the page works exactly as today, only slower.
- Edge: empty range result; one day; a range that includes today; start only (end empty); missing fee settings still abort 422 as today; SF anomaly rows (per-date expected fee) unchanged; the other company's rows never counted; a NULL or '' host_scope row counts for the default company only.

## Decisions already made (don't reopen)
| Decision | Why |
|---|---|
| Index + cache, nothing else on this page | The owner approved this pair; cancelling a query when the page closes is out of scope |
| The index ships in database/migrations/later/, online (ALGORITHM=INPLACE, LOCK=NONE), 10 s metadata-lock wait, idempotent by information_schema, a key-size check that stops with the reason (copy the pattern of 2026_12_16_409000 and 2026_12_17_422000) | Same as every from_jnts index since 357; it is built by hand after the push, and the code works without it |
| Aim for as few and as narrow new indexes as do the job; report each index's estimated size on ~2.5 M rows | The buffer pool is full; a wide index (cod/status are VARCHAR(255) utf8mb4, 1020 bytes each) costs memory. If the company's rows can be read from an existing index (409's host_default column, 422's (host_scope, updated_at, id)) or one narrower index, prefer that; if a VARCHAR column's real max length allows a narrower generated column or a prefix is NOT acceptable (a prefix forces row lookups) — explain the choice |
| For the default company the scope is IN(co,'') OR NULL: verify with EXPLAIN that it is a range on the company AND the date parts; if MySQL can't, use the 409 host_default generated column (already on production) in the index and in the query | A scope that defeats the index brings back the full-range read |
| Cache = Laravel's configured cache store, no new table, no new config the owner must set | Lean schema; no new table without the owner's yes |
| Cache per company per Manila day, holding only raw numbers (delivered count, COD sum, actual ship cost, picked count, picked ship cost, the per-day (shipping fee value, count) groups). Key includes a data version = the latest updated_at of that company's from_jnts rows (cheap through idx_from_jnts_host_updated); a long TTL as a backstop (e.g. 7 days) | Rates must stay live (S5); any write must show at once (S3) |
| Before relying on updated_at: list every code path that inserts or updates from_jnts (uploads, v2 consolidate/winners, track sync, TeleSMS and rider columns, raw DB::table updates, upserts) and whether each bumps updated_at. If some don't, make them bump it only if that is a one-line, safe change in that path; otherwise STOP and report the list before building the cache | A writer that skips updated_at would make the cache stale |
| Measure how often the version changes (count distinct updated_at minutes per hour for a company on the local data, or reason from the schedules) and report the expected hit rate | If the version changes every few minutes the cache helps little; the index is then the main fix, and the owner needs to know |
| Page labels and errors in English; no visible change to the page | Owner's rule |

## Constraints
- Test-first: a test that fails before and passes after for S1–S5 and the edges (sqlite is fine for behaviour; the migration gets a test like 409's: SQL text, key-fit check, idempotent, works when missing).
- Same output: a test that builds fixtures for both companies (incl. NULL and '' host_scope rows, other-company rows in range, rows on range edges 00:00:00 and the next day 00:00:00, COD with commas and blanks, mid-range fee change) and asserts the rows and totals equal today's code's output.
- No change to other pages that read from_jnts.
- Out of scope: stopping a running query when the browser closes; the full-table macro_output customer-list query seen in the same hour; any server work or release.

## Done when
- The three queries (or their replacements) on local MySQL: EXPLAIN shows a range on the company and date parts of the new/used index, "Using index" (no row lookups), for both companies; timings warm and cold (after a buffer-pool flush/restart if possible) before vs after, in the result.
- Cache tests pass: hit for past days, miss after a row of that company changes, today never cached, rate change applies at once, other company's change does not bust this company's key (if the design allows) — state which.
- The updated_at writer list is in the result.
- Full suite via likha-prun.sh adds no new failures (state totals and the failure list).
- Branch feat/452-remittance-fast has the spec, the work and the result committed; nothing pushed.

## Report back (docs/specs/452-remittance-fast.result.md)
What changed (files), each index (columns, key bytes, estimated size), EXPLAIN before/after, timings, the writer list, the expected cache hit rate, test totals, the release steps (push, then `php artisan migrate --path=database/migrations/later/<file>` by hand, expected build time online), the way back (drop index migration down; code works without it), and any story changes.
