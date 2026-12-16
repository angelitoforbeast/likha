# 410 Hold and the live Idle Summary under their limits

Base: `d3abd4b1` (spec 409, live). Work branch: `feat/410-hold-idle-under-limits`.
Save this text as `docs/specs/410-hold-idle-under-limits.md` in your first commit; fill `docs/specs/410-hold-idle-under-limits.result.md` at the end.

## Why

Spec 409 is live. Measured on production right after (company likha, default filters, `scripts/409-site-read-timings.php`, 2 runs):

| Read | Limit | Production after 409 |
|---|---|---|
| rts | 8 s | 0.41 s |
| encoding-timetable | 12 s | 5.8 s avg, 7.6 s max |
| **hold** | **8 s** | **9.5 s avg, 9.5 s max (over)** |
| hold-download | 8 s | 4.1 s |
| supply | 15 s | 7.8 s avg, 8.3 s max |
| checker1-idle-summary as served (warm copy) | 12 s | 9 ms |
| **checker1-idle-summary live** (a team's view or another range) | **12 s** | **`too_slow` (over 12 s)** |

Also: `checker1:idle-warm` took 46 s for the server's company (7,867 orders) and 16 s for likha (3,274 orders), every 10 minutes. 409's result estimated hold ~4 s and the idle live build ~6 s; both estimates were wrong, so this time measure on data shaped like production.

The owner asked for every site page the bot reads to answer inside its limit. Two still don't.

## What to build

1. **hold** under 8 s on production with headroom (aim under 5 s): find where the time goes now (per statement, `EXPLAIN ANALYZE` on a production-sized copy), then fix it. A saved copy of past days is allowed only if every number stays the same as a fresh read (409 rejected copies because closed days still change: a hold clears when its J&T row arrives).
2. **checker1-idle-summary live** under 12 s with headroom, for any team and any range up to its maximum; and the warm build much cheaper than 46 s (it runs every 10 minutes on production). If the live read cannot be made fast enough, warm the views people actually open (each team's default range) and say so in the result.
3. No number on any page changes. Same compare-against-base tests as 409 (copies of the d3abd4b1 classes under `tests/Feature/Company/410/base/`), both companies, several filters, exact JSON.
4. Update `scripts/409-site-read-timings.php` (or add `410-...`) so it also times hold with 3 runs and the idle live read for one team.

## Constraints

- This repo only. Indexes only as migrations in `database/migrations/later/` (run by hand, online). No other schema change.
- Every query bounded as today's; no CTAS, no full-table copies.
- Commit messages: no attribution lines, no personal names; spec number allowed. Never bare `git stash`.
- Never open `.env` files. The local production-sized MySQL copy from 409 is the stopped Docker container `likha409-bench`; start it (do not delete or recreate it).
- Threat model: unchanged read paths, server-side only; risk tier medium (pages staff open daily, production load).

## Done when

1. hold and the idle live read meet their limits locally on the production-sized copy with the same ratio rule 409 used, and the result says how the production estimate was made and how confident it is.
2. The compare tests pass for both companies; the 409 tests still pass.
3. The full suite (`bash /c/tools/likha-prun.sh <worktree> <outdir> 12`) adds no new failures against d3abd4b1.
4. The result lists every new schedule, index and migration, with its expected build time on production.

## Budget

Medium-large job. Two attempts per failing step, then stop and report.
