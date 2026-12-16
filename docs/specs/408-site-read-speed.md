# 408 Site reads fast enough for the bot pages

## Why
The bot (incepxionbot.com) shows pro pages through GET /api/gateway/site/reads/page/{key} (SitePageReadController, PageReadLimits; default 4,000 ms, 2,000 rows, 1 MiB). Four reads answer 503 too_slow at their time limit, so the bot shows no data:
- encoding-timetable: 4 s default limit (EncodingTimetableRead.php:38-46), 503 at 4.1 s for the default 14 days.
- checker1-ai-logs: 4 s default; Checker1AiLogsRead.php:52-57 + app/Services/Checker1/AiCheckerLogs.php:16-72 group 90 days of ai_checker_logs by batch_id with no index on batch_id/created_at.
- hold: HoldRead 8 s whole-time limit (HoldRead.php:42-50); the pro /hold page itself takes ~40 s.
- supply: SupplyRead 15 s; the pro /jnt/supply page itself returned 504 today.
Data and logic stay on pro; the bot only displays.

## Do
1. encoding-timetable read: limitMs 12,000 (bot waits 12 s). First check with EXPLAIN-level reasoning/tests why it is slow; if a missing index or a DATE() on an indexed column is the cause, fix that instead of / as well as the limit.
2. checker1-ai-logs: add index on ai_checker_logs (batch_id, created_at) — check the query's actual WHERE/GROUP BY first and pick the index that serves it — as a migration in database/migrations/later/ (the folder for long index builds run by hand with migrate --path); read limitMs 8,000 (bot waits 10 s).
3. hold and supply: find why the reports are slow (HoldRead / the /hold controller's report; SupplyReport / /jnt/supply). Make both fast for the default filters without changing the numbers shown — prefer the existing patterns in this repo: company-scoped queries (scopeParts / company columns), id-bounded reads, chunkById, covering indexes in later/, or a precomputed copy refreshed by a scheduled warm job with a lock (like stock:warm) served to both the pro page and the site read. Target: default view under 8 s cold for hold and under 15 s for supply, and the pro pages themselves faster. If only a precomputed copy can do it, build it with a "built at" time shown, and say so in the result.
4. Tests for each (numbers equal before/after on fixtures; the read answers within limits on fixtures; migration up/down).

## Done when
- Tests above pass; full suite adds no new failures vs 1ba46439 (known flaky: ExampleTest, ItemTableFitScriptTest, SequencePoolThroughputTest, AstraReplayCommandTest).
- Result docs/specs/408-site-read-speed.result.md: per read — cause found (evidence), change, expected time, any new index (table, columns, estimated build time on a large table, run by hand via migrate --path), any new scheduled job, whether any number shown changes (must be none), head sha (40 hex).

## Threat model
Read-only reads for a signed bot actor; no new endpoints. Tier medium (production DB load: no CTAS, no full-table rewrites; index builds online/INPLACE).

## Budget
Medium-large. 2 attempts per failing step; stop and report what blocks you. Report the result summary and head sha.
