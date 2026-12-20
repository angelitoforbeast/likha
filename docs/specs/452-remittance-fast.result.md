# 452 result: J&T Remittance opens fast, cold or warm

Branch `feat/452-remittance-fast` (base fe4be764). Nothing pushed, no server touched.

## Outcome in one paragraph

The index half is done: two company-first covering indexes (a later/ migration) and the page naming them on MySQL.
Locally (2.5 M rows, 3.5 GB table, 1 GB buffer pool), the three reads for Dec 1-20 went from 1.3-1.5 s warm and 3.3 s
cold under production's own plan, or 14 s per read under the local optimizer's plan, to 0.15-0.42 s warm and
0.28-0.53 s cold. Cold page reads went from ~49,500 to 402. The cache half (S3-S5) is **not built**. The spec's
own rule stopped it: one writer of from_jnts (the company move) keeps the source rows' `updated_at` and deletes rows,
and making it bump `updated_at` is not a one-line safe change. Deletes and late commits also defeat a MAX(updated_at)
version on their own (see "Writer list"). The version also changes at least twice an hour, so the cache would rarely hit.

## What changed (files)

| File | Change |
|---|---|
| `database/migrations/later/2026_12_21_452000_add_remittance_indexes_to_from_jnts.php` | New. Two indexes, online, idempotent, 10 s metadata-lock wait, key-size check from the live column types that stops with the reason. |
| `app/Http/Controllers/JntRemittanceController.php` | Each of the three reads names its index through `IndexHint::force` (MySQL only, only when the index exists, only with two or more companies on the server). Constants `SIGNED_INDEX`, `PICKED_INDEX`. SQL otherwise unchanged; no visible change. |
| `tests/Feature/Company/452/RemittanceFastTest.php` | New, 9 tests (below). |
| `tests/Feature/Company/452/base/BaseJntRemittanceController.php` | fe4be764's controller, unchanged except its namespace and name, for the same-output test. |

## Indexes

| Index | Columns | Key bytes (limit 3072) | Size on 2.5 M rows (measured locally) |
|---|---|---|---|
| `idx_from_jnts_remit_signed` | host_scope, signingtime, status, cod, total_shipping_cost | 80 + 5 + 1020 + 1020 + 5 = 2130 | 112.8 MB (~47 B an entry) |
| `idx_from_jnts_remit_picked` | host_scope, submission_time, total_shipping_cost | 80 + 5 + 5 = 90 | 72.6 MB (~30 B an entry) |

Together they take about 185 MB locally. On production (~2.5 M rows, similar values) expect about 190 MB, and up to
~280 MB after page splits. That is about 1 % of the 24 GB pool, and the page touches only the range's part of it.

Why these and not narrower ones:
- The 1020 bytes for status and cod are the most a value may take. That limit only matters for the key-size check.
  An index entry stores a VARCHAR at its real length ("Delivered", "1,250.00"), so the wide-looking key costs ~47 bytes an entry.
  A narrower generated column would save a few bytes an entry and adds risks:
  a CAST of cod in a generated column fails inserts in strict mode on a bad value; a shortened copy fails or truncates
  long values; an `is_delivered` flag can't reuse 409's `rts_flags` (its bit is `%delivered%`, which also matches
  "Undelivered", while the page uses `delivered%`). A prefix index is not allowed (it forces row lookups).
- Existing indexes don't cover the reads. 422's (host_scope, updated_at, id) has no dates. 409's
  `idx_from_jnts_rts_host` has no total_shipping_cost or signingtime. 369's (host_scope, submission_time) has no total_shipping_cost.
- host_scope, not 409's host_default, leads both indexes. MySQL turns the default company's scope
  (`host_scope IN (co, '') OR host_scope IS NULL`) into three ranges, each with the date range (EXPLAIN ANALYZE below).
  host_default = 0 would also mix the default company's own-token rows with the other company's rows in one range.
- Not done (an option for later): `idx_from_jnts_remit_picked` makes 369's `idx_from_jnts_host_submission` (host_scope,
  submission_time) redundant. Dropping it would save ~60 MB, but other pages use it, and the spec says no change to them.

## EXPLAIN (local MySQL 8.0.42, Dec 1-20, both companies; the default company is incepxion as on production)

Bench: a scratch MySQL 8.0.42 instance (the Docker copy of 409 was not available: Docker is stopped). Synthetic
from_jnts in production's shape: 2.5 M rows over 120 days (~21 k submissions a day), 27 % likha (`host_scope =
'likha'`), the rest the default company (NULL, '' or 'incepxion'). ~1.4 KB a row, so 3.5 GB of data against a 1 GB
pool: the table does not fit, as on production. Every production index of from_jnts that matters here was built first.
No customer data.

Before (no new index). The local optimizer chose worse plans than production's:

| Read | Likha | Default company |
|---|---|---|
| delivered | ref `idx_from_jnts_host_submission` (host only), 1.1 M rows, Using where; temporary; filesort | ALL (full scan), 2.27 M rows |
| picked | range `idx_from_jnts_host_submission`, Using index condition (row lookups) | ALL |
| SF groups | range `idx_from_jnts_host_submission`, row lookups | ALL |

Production's own plan (from the spec: delivered by `idx_from_jnts_signingtime`, picked/SF by
`idx_from_jnts_rts_cover`, date only, every row looked up) was also timed, with FORCE INDEX on those indexes.

After, from the real controller code against the bench (`scratchpad/w452/bench452.php`; the statements as sent):

```
from `from_jnts` force index (idx_from_jnts_remit_signed) where `host_scope` = ? and `signingtime` >= ? and `signingtime` < ? and status LIKE 'delivered%' group by `d` order by `d` asc
  type=range key=idx_from_jnts_remit_signed key_len=1112 Extra=Using where; Using index; Using temporary; Using filesort
from `from_jnts` force index (idx_from_jnts_remit_picked) where `host_scope` = ? and `submission_time` >= ? and `submission_time` < ? group by `d` order by `d` asc
  type=range key=idx_from_jnts_remit_picked key_len=89 Extra=Using where; Using index; Using temporary; Using filesort
(SF groups: same as picked)
default company: where (`host_scope` in (?, ?) or `host_scope` is null) and ... -> the same keys, type=range, key_len 1112 / 89, Using index
```

key_len 89 = host_scope (83) + the date (6): a range on the company and the date parts. key_len 1112 adds the
status prefix. "Using index" on all six: no row lookups. "Using temporary; Using filesort" groups the ≤ 20 day rows.
EXPLAIN ANALYZE, default company, delivered:
`Covering index range scan on from_jnts using idx_from_jnts_remit_signed over (host_scope = NULL AND '2026-12-01' <=
signingtime <= '2026-12-21' AND 'delivered' <= status) OR (host_scope = '' AND ...) OR (host_scope = 'incepxion' AND
...)`: 217,276 index entries read for 183,817 delivered rows, 0.197 s.

Without the FORCE, the local optimizer also picks the new indexes. The hint is kept so production's statistics can't
choose a date-only index again, as they do today. Following 409/410, `IndexHint` names the index only when it exists.

## Timings (local, Dec 1-20, seconds per read; cold = right after a MySQL restart, empty buffer pool)

| Company | Plan | delivered | picked | SF groups | 3 reads | Pages read from disk (cold) |
|---|---|---|---|---|---|---|
| Likha | before, local plan | 13.94 cold / 7.59 warm | 0.20 / 0.19 | 0.19 / 0.19 | 14.3 cold / 8.0 warm | 85,253 (buffer-pool reads, read-ahead not counted) |
| Likha | before, production's plan | 2.20 cold / 0.47 warm | 0.66 / 0.43 | 0.42 / 0.43 | 3.28 cold / 1.33 warm | 49,565 (all pages) |
| Likha | after | 0.12 cold / 0.05 warm | 0.10 / 0.05 | 0.05 / 0.05 | 0.28 cold / 0.16 warm | 402 |
| Default | before, local plan | 13.89 / 14.26 | 13.73 / 13.88 | 13.98 / 14.04 | ~42 | ~94,000 per read |
| Default | before, production's plan | 0.53 / 0.52 | 0.48 / 0.48 | 0.48 / 0.46 | 1.50 / 1.47 | (pages already read by the Likha run) |
| Default | after | 0.20 cold / 0.14-0.17 warm | 0.18 / 0.14-0.17 | 0.11 / 0.11-0.15 | 0.53 cold / 0.42 warm | 938 |

The whole controller (fee-rate reads included), real code on the bench: Likha 242 ms cold, 163-185 ms warm. Default
company 506 ms cold, 383-387 ms warm.

Production estimate: today's 2.6-3.1 s warm for Likha is ~2.1 times the local production-plan time. Scaled the same
way, expect about 0.35-0.45 s warm, within the ≤ 1 s target. Cold, the reads now touch ~8 MB of index
(~400-500 pages) instead of the full rows of ~700 k index hits. Expect a cold first open of roughly 1-2 s instead of
41 s, but the Windows file cache made local "cold" reads cheaper than EBS, so this is an estimate. Check it live with
the slow query log after the release.

## Writer list (every code path that inserts, updates or deletes from_jnts) and the verdict

| Path | What it writes | Bumps updated_at? |
|---|---|---|
| `FromJntController::store` (POST /from_jnt) | `FromJnt::create` | Yes (Eloquent, app clock, Manila) |
| `FromJntController::updateOrInsert` (POST /jnt_update) | `save()` of status/signingtime/logs; `FromJnt::insert` | Yes (`now()`) |
| `ProcessJntUpload` (J&T upload job), new rows | `FromJnt::insert` | Yes, but stamped with `$now` at parse time, before the chunk's transaction commits |
| `ProcessJntUpload`, status updates | raw `UPDATE ... SET status, signingtime, [rts_reason], updated_at = NOW()` | Yes, but on **MySQL's** clock (no DB time zone is set; production's MySQL zone is unknown, see 422's live check 3) |
| `ProcessJntUpload`, status_logs | `$row->save()` | Yes (Eloquent) |
| `SyncFromJntStatusByTrack` (/jnt/track-sync) | `DB::table('from_jnts')->update($upd)` | Yes (`now('Asia/Manila')`) |
| `JntTracker` (jnt:track-sync-auto hourly at :20, chatblast) | status, logs, signingtime, rider columns | Yes (`now('Asia/Manila')`), only when something changed |
| `jnt:backfill-address` | `address` only | No, on purpose. It doesn't matter here: the page doesn't read address |
| `company:move` (`CompanyMove\Copier` / `Writer`) | inserts copies, updates to the source's values, **deletes** rows gone from the source | **No**: copies keep the source row's `updated_at` (often older than the target's newest), and a delete leaves nothing to stamp |
| 2026_01_23 data-fix migration | blanks to NULL | Ran once long ago; n/a |
| Manual SQL (e.g. the duplicate clean-up after the Dec 14 move) | deletes | No |
| v2 pipeline (`ConsolidateAndMergeJntV2Run`, `MergeWinnersToFromJnts2Pipeline`) | from_jnts_2, not from_jnts | n/a |

No writer outside the repo was looked for (none is known).

**Verdict: STOP before the cache, as the spec says.** The company move can't be made to bump `updated_at` with one
safe line: it compares and checksums target rows against the source, so a new stamp would make every row differ.
Its deletes, and any manual delete, can't be seen by MAX(updated_at) at all. Two more gaps remain even with every
writer stamping:
(1) an upload chunk stamps rows at parse time and commits later, so a tracker write with a newer stamp can commit
in between and the upload's rows never move MAX;
(2) writes in the same second as a cached read don't move MAX.
Closing those needs a design change: a settle window like 422's, or a version counter bumped by each writer (and by the
move). The spec rules out improvising one. The upload's `NOW()` could be made the app clock in one line, but that
fix only matters for a cache, so it was not changed.

## Expected cache hit rate (if a cache were built)

Measured from the schedules (the bench's `updated_at` values are synthetic, so they can't be counted). Each company's
version would change:
- at every J&T upload (hourly), which re-stamps every non-final row in the file;
- at every auto track sync (`20 2,4-23 * * *` Manila) that changes a status or rider, nearly always;
- at chatblast tracking and manual track syncs.

So from 04:00 to 23:00 the version changes at least twice an hour, every ~20-40 minutes. A cache entry would only
serve repeat opens inside the same window. The slow case in the spec is the first open after the page sat unused,
which would nearly always miss. With a safe settle window the hit rate drops further. Expected hit rate: low, under ~20 %
of opens, by this reasoning. **The index is the main fix.** It brings the miss path to ~0.4 s warm, so a cache adds little.

## Tests

`tests/Feature/Company/452/RemittanceFastTest.php`. All 9 fail on fe4be764 (no migration, old controller) and pass now:
- S-452.1: each company gets fe4be764's exact rows, totals, rates, start and end, with and without the index. Fixtures
  have NULL, '', the default's token and the other company's rows, edges at 00:00:00 and the next day 00:00:00, COD
  "1,250.50", "" and NULL, a mid-range fee change per company, and a row today. Ranges: 20 days, one day, start only,
  an empty range, a range ending today, today only, and no dates.
- S-452.1: the other company never counts; NULL/'' count for the default only (explicit numbers).
- S-452.1: missing fee settings still answer 422 "Missing fee_settings ...".
- S-452.1: SF anomalies use each day's own expected fee.
- S-452.2: for both companies, each of the three statements is `SEARCH ... USING COVERING INDEX idx_from_jnts_remit_*
  (host_scope=? AND <date>>? AND <date><?)` on every branch of the scope (sqlite plan).
- S-452.6: off MySQL no hint is sent (the statement is today's).
- S-452.6, the migration: not in a plain `migrate`; up builds both with their columns; a rerun does nothing; down drops
  both; a second down does nothing; up again; the SQL text is `CREATE INDEX ... ALGORITHM=INPLACE LOCK=NONE`.
- S-452.6: up does nothing when a column or the table is missing.
- S-452.6: the key-size check gives 2130 / 90 bytes for production's types and stops with the reason for a key over
  3072, a TEXT column, or a missing column.

On the bench MySQL, the migration ran through `artisan migrate --path` (37 s from cold, 20 s warm). Rollback, a direct
rerun of `up()` (0.007 s, nothing to do), `down()` twice and migrate again all worked.

Vendor: a real copy (robocopy of likha-wt450's vendor), not a junction. `App\Http\Controllers\JntRemittanceController`
autoloads from `C:\mira\mira\projects\likha-wt452\app\...`, and the 452 tests, which exist only in this worktree, ran
against this worktree's controller and migration.

Full suite (`likha-prun.sh`, 12 jobs): 460 units, 12,020 tests counted, 7 units non-zero, 10 failures. **None is
new.** Each failing file was rerun alone here and on unchanged fe4be764 (likha-wt450):
- The same failures on both: `ChatbotDataSpeedTest` S_207_9, `ExampleTest`, `ItemTableFitScriptTest` (the 3 known),
  `CopyValuesScreenTest` S_343_4, `CopyValuesServerTest` S_343_3, and `Read395PinTest` S_395_1 data-marketing and
  daily-ceo (both fail on the base as well; they look date-dependent).
- `AstraReplayCommandTest` S_31_3: passes alone (timing-flaky).
- `MarketingSummaryPerfTest` S_395_1 / S_395_3: skipped/risky without MySQL, as on the base.

## Release steps

1. Push `main` with this branch merged. The code alone changes nothing: without the indexes `IndexHint` sends no hint
   and the page reads as today.
2. On the server (Likha and Incepxion share the Incepxion server; the old Likha server is frozen):
   `php artisan migrate --path=database/migrations/later/2026_12_21_452000_add_remittance_indexes_to_from_jnts.php`.
   It runs online (INPLACE, LOCK=NONE; uploads and track syncs go on) and waits at most 10 s for the metadata lock. If
   a long report holds the table it fails, and you run it again. Expected build: 20-37 s locally for both on 2.5 M rows / 3.5 GB.
   Production's table is 6.3 GB and busier, so expect about 1-3 minutes, a few minutes at most from disk.
3. Check: `SHOW INDEX FROM from_jnts WHERE Key_name LIKE 'idx_from_jnts_remit_%'` (2 indexes, 5 + 3 columns), then
   EXPLAIN one delivered read per company (expect `type=range`, `key=idx_from_jnts_remit_signed`, `Using index`), then
   open /jnt/remittance Dec 1-20 cold and watch the slow query log.

## Way back

Run `php artisan migrate:rollback --path=database/migrations/later/2026_12_21_452000_add_remittance_indexes_to_from_jnts.php`.
It drops both indexes online. The code keeps working without them. `IndexHint` asks once per database connection,
and the page is a web request with its own connection, so the next open after the drop sends no hint. A request
already running at the drop could fail once. Or revert the controller commit: the indexes alone are harmless.

## Story changes

- S1, S2, S6: built as written.
- S3, S4, S5 (the cache): **not built**, stopped by the spec's writer rule (above). What's needed to go on:
  the owner's call on how the company move and deletes should invalidate (e.g. a version counter row the move and each
  writer bump, or no cache at all, given the low expected hit rate).
- The "rate change applies at once" story (S5) holds today without a cache: rates are read on every open.
