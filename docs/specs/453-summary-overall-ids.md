# 453 — Overall Summary: read the range's orders by matching ids, not every id window

## Why
On likhaaitech.com, GET /summary/overall/data returns 504 after nginx's 60 s for every range (4 of 4 today: 30 days and Nov 1–30), so the page shows "No data for selected filters". With two companies on the server, SummaryOverallController::data (the `$byId` path, about lines 325–385) reads MIN(id)/MAX(id) of macro_output for the date range and walks that whole id span in fixed windows of `$moNormBatch` (2000) ids. The rows moved in from the other server have ids near 1,000,000,000 while the rest are near 2,000,000, so one 30-day range spans ~1e9 ids = ~500,000 windows, almost all empty; each still runs a SELECT. Live numbers: 30 days = 383,453 orders, id lo 2,037,483, hi 1,001,428,539.

## Change
In the `$byId` path only, replace the fixed id stepping with keyset paging over the matching rows: repeatedly `SELECT mo.id FROM macro_output mo <same WHERE as now: date, page, company clause> AND mo.id > ? ORDER BY mo.id LIMIT <batch>`, insert that chunk into _mo_norm exactly as now (INSERT ... SELECT ... WHERE mo.id IN (...)), set the cursor to the chunk's last id, stop when a chunk is shorter than the batch (or empty). Keep: the company clause read only in a plain SELECT (never inside CREATE ... SELECT / INSERT ... SELECT — spec 368h locking rule, see the comment there); `$moNormBatch` as the chunk size; the one-company path unchanged; MySQL and SQLite/pgsql both working (tests run on SQLite). Drop the MIN/MAX bounds query if no longer needed. Update the comment above it to describe the new way in plain words (no spec-of-who references; spec numbers are fine).

## Stories / done when
1. Two companies, orders whose ids sit in two far-apart bands (e.g. ids ~10 and ids ~1,000,000,010) in the range: the data endpoint returns the same totals as before the change, and the number of id SELECTs run is about ceil(matching rows / batch) + 1 — not proportional to the id span. Write a test that fails on the old code (count queries with DB::listen, or set a tiny batch and assert the SELECT count) and passes on the new.
2. Existing SummaryOverall tests all pass (tests/Feature/SummaryOverall* and anything under tests that references SummaryOverallController or summary.overall).
3. A company's user still sees only their company's pages' orders (existing isolation tests stay green; add one case with the two id bands split across the two companies).
4. Range with no orders: empty result, no error.
5. Full suite adds no new failures: run `bash /c/tools/likha-prun.sh` if it fits (about 7 min; read the script first for usage), else the related folders, and say which.

## How to run tests
vendor/ is a junction to another worktree, so plain phpunit would load the OTHER worktree's App\ classes. Always use: `bash "C:/Users/Forbeast/AppData/Local/Temp/claude/2e760ef270dbe960/a4a4c79e-cc36-40fa-9909-6277e4ca57f2/scratchpad/tools/t453.sh" <phpunit args>` (it sets APP_BASE_PATH and a bootstrap that loads this worktree's classes). Prove it once: make the new test fail on the old code before your fix.

## Constraints
- Only app/Http/Controllers/SummaryOverallController.php, tests, and the spec/result docs change. No migrations, no new indexes, no route or UI change.
- Never open .env files. No real customer or employee names/phones in tests.
- Commit messages: conventional (`perf(summary): ...`, `test(summary): ...`, `docs(specs): ...`), no Co-Authored-By, Claude-Session or "Generated with" lines, no mention of Mira, Arnel, Angelito or any assistant.
- Threat model: the endpoint is CEO/Owner-only; inputs are dates, page and item filters already bound as parameters — keep every value bound, never interpolated.
- Budget: medium job; 2 attempts per failing step, then stop and report.

## Report back
Write docs/specs/453-summary-overall-ids.result.md (what changed, test commands and final counts, the before/after SELECT counts from story 1, anything left) and commit it. Then reply with: branch head sha, commits, files changed, test results (counts, any red test named), and any risk you see for the live MySQL (e.g. the ORDER BY id LIMIT plan with the ts_date index).
