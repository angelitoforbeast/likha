# 409 Site reads under their limits on production

## Why
After 408, six site reads still exceed their limits on production (Likha company, default filters, measured alone on prod 2026-12-16 13:00Z): rts 2.55 s (8 s limit; 6.7 s when two run at once), encoding-timetable 6.5 s (12 s; 12.9–14.2 s two at once), hold 21.1 s (8 s), hold-download >15 s (8 s), supply 29.6 s (15 s), checker1-idle-summary >4 s (4 s). The bot shows "The site took too long" for them. The same reports back the pro pages, so the pro pages are slow too. Numbers shown must not change.

## Measured causes (production EXPLAIN)
- OrderPages::rollup part 1 starts with a full scan of macro_output_pages (3.46M rows; no index on host_scope), then looks up each order. Tested: `/*+ JOIN_ORDER(mo, mop) */` hint 4.6 s → 3.5 s; one GROUP BY item, day pass for hold = 3.9 s replacing three statements.
- Each statement re-reads ~550K wide macro_output rows for a 46-day window; checking STATUS per row costs ~8.8 s; index-only count 0.15 s.
- rts: three statements each range idx_from_jnts_rts_cover (submission_time, sender, item_name, cod, rts_flags) without host_scope → row lookups, ~420K rows, filtered 10%.
- timetable: 511,607 of 565,152 staff_events in the window are Checker 1 kinds; each does a PK lookup into macro_output, twice (part 1 and 2).
- hold-download: HoldDownloadReport::holdBaseQuery still uses OrderPages::scope() (EXISTS-OR-NOT-EXISTS), status index chosen over ts_date, 4 statements (count, pages dropdown, paginator count, list).
- supply: 36 statements; holds by item has no upper date bound; order count by item duplicates the by-date rows; every part 1 does the mop full scan. supply:warm item-dates build ran 3 times between 12:22–12:25Z although it should run once at a time; a supply holds statement runs every ~10 min on prod (8–26 s) from an unidentified job.
- checker1-idle-summary: chunks ORDER BY id over ~38 days of order text with scope() and seven LIKE checks on status_logs to find 7 days of status changes; first 2000-row chunk >4 s.

## Do (prefer fixes that help every caller; numbers unchanged)
1. OrderPages::rollup: JOIN_ORDER hint (or equivalent) so part 1 starts from macro_output by date; check every caller still returns identical results.
2. rts: index (host_scope, submission_time, sender, item_name, cod, rts_flags) on from_jnts in database/migrations/later/; one grouped statement; totals and item list computed in PHP from the grouped rows. Target <0.5 s.
3. timetable: group events by ref from the index first, join each order once, both company parts in one join; cache closed order days (a day's event window is D-1..D+3; only the last 4 days live). Target <2 s cold.
4. hold: one GROUP BY item, day per view (by-item = sum of days); covering index on macro_output (ts_date, STATUS, waybill, ITEM_NAME) in later/ if it brings default view <3 s — estimate its build time on a large table and say so; or precomputed closed-day hold counts in a warm job if the index isn't enough. Target <4 s cold.
5. hold-download: move to the rollup form like 408 did for hold; total + pages from one GROUP BY PAGE; reuse total for the paginator. Target <4 s.
6. supply: same rollup fix; order count by item from the by-date rows; holds statement gets an upper bound (reuse hold's result if same window); precompute closed-day per item/date counts (orders, proceed, holds) in supply:warm next to the 408 item dates. Fix supply:warm so the build cannot run concurrently (lock covers all companies/entries) and find which scheduled job runs the supply holds statement every ~10 min (likely a warm/cache job calling SupplyReport) — make it use the precomputed path. Target <3 s cold.
7. checker1-idle-summary: if staff_events `checker.status` events (408 index) carry the same status-change times as status_logs, build the summary from staff_events (prove equality on fixtures and state the evidence); otherwise warm the default 7-day result every 10–15 min with a lock and serve it, and raise its limit to 12 s. Target <1 s.
8. Keep limits as they are except where stated; tests that numbers match the 2f116172 versions side by side (both companies, several filters), as 408 did; query-count / statement-shape tests; migrations up/down.

## Done when
- Tests above pass; full suite adds no new failures vs 2f116172 (known flaky: ExampleTest, ItemTableFitScriptTest, SequencePoolThroughputTest, AstraReplayCommandTest; MarketingSummaryPerfTest S_395_1/S_395_3 also fail on base).
- Result docs/specs/409-site-reads-under-limits.result.md: per read — change, statements before/after, expected time with how you estimated it, new indexes (table, columns, estimated build time on a large table), new/changed scheduled jobs, the 10-min job found, the concurrency fix, any number that could differ (must be none), head sha (40 hex). Also write a read-only timing script (scratch, outside the repo or under scripts/ if the repo has such a place) that times each of the six reads in tinker for one company so the release can measure them on production.

## Threat model
Read-only reads; no new endpoints. Tier medium: production DB load — no CTAS, index builds online, no full-table rewrites.

## Budget
Large. 2 attempts per failing step; stop and report what blocks you. Report the result summary and head sha.
