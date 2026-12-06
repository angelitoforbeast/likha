# 357 — J&T RTS page (/jnt_rts) answers without a gateway timeout

## Why
On the second site, `GET /jnt_rts` gave **504 Gateway Time-out** 5 times on 2026-12-06 (03:20, 04:01, 04:38, 07:41, 13:20 Manila), against 11 successful loads that day. nginx gives PHP 60 s (`fastcgi_read_timeout` default). Ranges that timed out: the default (no params: 2026-11-01 to today), `from=2026-11-01&to=2026-11-30`, and `from=2026-09-01&to=2026-09-30`. So even one month is too slow; a shorter default alone is not enough.

Cause, from a read-only look at production:
- `FromJntController::rtsView` → `rtsFiltered` runs one aggregate on `from_jnts`: `WHERE submission_time BETWEEN ? AND ?`, `GROUP BY sender, item_name, cod`, with `COUNT`, `MIN/MAX(submission_time)` and several `SUM(CASE WHEN LOWER(status) LIKE ... / TRIM(COALESCE(rts_reason,'')) ...)`.
- `submission_time` (datetime) has an index (`idx_from_jnts_submission_time`), and EXPLAIN uses it: type range, about 621,000 rows for 2026-11-01..2026-12-06, "Using index condition; Using temporary".
- But the index holds only the date. For each of those ~620 k rows MySQL does a random lookup into the 2.7 GB table to read `sender`, `item_name`, `cod`, `status`, `rts_reason`, then groups through a temp table. That is what runs past 60 s.
- The DB and PHP workers were otherwise healthy (no saturation, no other long queries). Only this page's query is the problem.

## Stories and cases
**JR1 (P1).** As staff, I open `/jnt_rts` with no dates and the page loads, showing this month's results.
- H: no params → from = 1st of the current month (Asia/Manila), to = today. The page shows that range in its date inputs.
- E: on the 1st of a month the range is that one day, and the page still works.

**JR2 (P1).** As staff, I pick any range of up to about one month (and ideally a few months) and the page answers well under 60 s on the large table.
- H: a one-month range on a seeded table of the production shape answers fast; give the local timing and the EXPLAIN before/after.
- E: **results are identical** (same groups, same counts per bucket, same percentages, same date-range strings) to the current code for the same data and range. Prove it with a regression test on a fixture that covers every status bucket (return/rts, rts_reason set but not delivered/returned, delivered, problem, detain) and NULL/blank sender, item_name, cod.

**JR3 (P2).** A very large range (e.g. a whole year) never holds a PHP worker for minutes. Pick a safe behaviour (cap the range with a clear message, or a time limit on the query that shows a friendly "range too large, narrow it" message) and state it.

## Decisions already made (don't reopen)
| Decision | Reason |
|---|---|
| Fix the query cost with an index that covers the columns the aggregate reads, plus a default of "this month" | The owner approved both; a shorter default alone fails because single months also time out |
| Do not raise the nginx or PHP timeouts | It would only hide the slowness and hold workers longer |
| Same change ships to both sites | Same code on both |

## Constraints
- **Do not change what the page computes.** Same buckets, same rules, same output.
- The index migration must be safe on a live 2.5 M-row, 2.7 GB table on MySQL 8.4:
  - Use online DDL explicitly (`ALTER TABLE ... ADD INDEX ..., ALGORITHM=INPLACE, LOCK=NONE`) through `DB::statement`, so it fails instead of locking if MySQL can't do it online.
  - Guard it so it is a no-op if the index already exists (production has indexes that aren't in the migrations, e.g. `idx_from_jnts_submission_time`; check by name with information_schema, not by assumption).
  - Check the real column types in the migrations (`2025_06_25_072737_create_from_jnts_table.php` and later). If a column is TEXT or too long for the 3072-byte key limit (utf8mb4), choose the smallest correct alternative (a prefix only if the query result stays identical, or reshaping the aggregate so the index covers what it needs) and explain it in the plan. `LOWER(status) LIKE '%x%'` can't use an index; that's fine as long as the rows are read from the index, not the table.
  - Leading column `submission_time` so the range scan stays.
  - In the plan, estimate the index size and say whether dropping the now-redundant `idx_from_jnts_submission_time` is safe (do not drop it unless you show nothing else needs it; ask in the plan).
- No `CREATE TABLE ... AS SELECT`, no table locks, no rewrite of `from_jnts` data.
- **Lean schema:** no new table.
- Laravel conventions of this repo; feature tests in `tests/Feature`.
- Known base test failures on be241b74: `ExampleTest`, `ItemTableFitScriptTest`, `SharedPagesBasePinTest`. Confirm them on base and add no new failures.

## Threat model and risk
- Untrusted: the `from` and `to` query params (validate as dates; a bad date must not 500).
- Trusted: logged-in staff.
- Risk tier: medium. The migration runs on a large live table during deploy.

## Allowed commands
- `composer install`
- `php artisan test` (with filters)
- `vendor/bin/phpunit`
- `php artisan route:list`
- `git add`, `git commit`, `git push -u origin fix/357-jnt-rts-fast`

## Done when
1. Feature tests for JR1, JR2 (including the identical-results regression test) and JR3 pass. The full suite adds no new failures compared with base be241b74.
2. The migration is online (`ALGORITHM=INPLACE, LOCK=NONE`), idempotent by index name, and has a working `down()`.
3. Local timing on a seeded `from_jnts` of at least 500,000 rows with realistic spread (one month ≈ 100–150 k rows): the one-month query before and after, with EXPLAIN before and after showing the rows are read from the index ("Using index") in the result.
4. The result's Merge danger names the migration's expected build time and write impact on a 2.5 M-row table, and how to roll back (drop the index).
5. Branch pushed; no PR needed unless the reviewer asks.

## Out of scope
Other J&T pages (`/jnt/status`, `/jnt/checker`), caching or summary tables, nginx config.

## Budget
Medium job. At most 2 attempts at the same failing step; then stop and report what you tried and what you need.
