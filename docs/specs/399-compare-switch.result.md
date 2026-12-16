# 399 result: an off switch for the order-encode compare jobs

Branch `fix/399-compare-switch`, built on `473ff2ca` (live). Not pushed, merged or deployed.

Commits, oldest first:
- `904abc4a` docs(specs): the spec;
- `b7022bd7` feat(order-encode): the switch, the guard in both commands, the tests;
- this result file and slice 399 in `qa/stories.md`.

## What changed

| Where | What |
|---|---|
| `app/Services/OrderEncode/CompareSwitch.php` | The app_settings row `order_encode.compare_enabled`, read and written through `AppSetting::get/set` (the plain key: one row for the server, not in `CompanySetting::KEYS`, so both companies follow it). No row, or any value but `0`: on (today's behaviour). `0`: off. If app_settings cannot be read, on. |
| `order-encode:compare`, `order-encode:compare-final` | First line of `handle()`: when off, print "Order encode compare is switched off." and exit 0. Nothing else is read, not even `Schema::hasTable`. On: unchanged. The `--company` runs (RunsForCompany) go through the same guard. |
| `order-encode:compare-switch on\|off\|status` (new) | `on` writes `1`, `off` writes `0`, `status` writes nothing; each prints "Order encode compare is on." / "… off.". Any other word: "Write on, off or status.", exit 2, nothing written. Same style as `site-identity:switch`. |
| Schedule | Unchanged. The jobs still start every 10 and 15 minutes and stop at the guard (one app_settings read). |

To stop them on the server (one database, both companies): `php artisan order-encode:compare-switch off`. Way back:
`php artisan order-encode:compare-switch on`.

## Tests

- `tests/Feature/OrderEncode/CompareSwitchTest.php`: 5 tests (S-399.1 x2, S-399.2, S-399.3 x2). S-399.2 records every SQL
  statement of both commands with the switch off and asserts none names `order_encodes`, and that a stale shadow order
  and a ready final order stay untouched.
- `tests/Feature/OrderEncode` (whole folder, the new file included): 1569 tests, 11831 assertions, OK (2:35); 63
  PHPUnit deprecation notices, none from the new test (it has no data provider).
- `tests/Feature/Company/CompanyScanTest.php`: 6 tests OK (the new read goes through `AppSetting::get`, a plain key).
- Full suite not run (per the brief).

## Investigation: why the compare queries hold the database (report only, no fix here)

Read from the migrations and the code; no production query was run for this report, so the row counts are the last
known ones (about 525k order_encodes rows on 2026-12-14, migration 372300's comment) and the plans are reasoned, not
EXPLAIN output. Confidence labels per finding.

### Indexes on order_encodes

From `2026_11_04_100000_create_order_encodes_table` and `2026_12_14_372300_index_order_encodes_lookups`:

- PRIMARY (id);
- `order_encodes_source_unique` (spreadsheet_id, tab, row_number);
- `order_encodes_page_created` (page, created_at);
- `order_encodes_compare_state` (compare_state);
- `order_encodes_macro_mode_id` (macro_output_id, mode, id);
- `order_encodes_psid_mode_id` (psid, mode, id).

Nothing on `mode` first, nothing on `status`, nothing on `created_at` first, and `final_compare` is JSON (cannot be
indexed as is).

### The queries

`order-encode:compare` (every 10 min) runs two statements over the whole table:

1. `UPDATE order_encodes SET compare_state='sheet_not_done', compared_at=? WHERE mode='shadow' AND <company scope>
   AND (compare_state IS NULL OR compare_state='waiting') AND created_at < now-48h`
2. `SELECT * FROM order_encodes WHERE mode='shadow' AND <company scope> AND (compare_state IS NULL OR
   compare_state='waiting') AND status='done' AND row_number IS NOT NULL AND created_at BETWEEN now-48h AND now-15m
   ORDER BY id`

`order-encode:compare-final` (every 15 min) runs `chunkById(200)` of
`SELECT id FROM order_encodes WHERE <company scope> AND mode IN ('import','shadow') AND macro_output_id IS NOT NULL
AND status='done' AND final_compare IS NULL AND id > ? ORDER BY id LIMIT 200`, then per-row updates by id (cheap).

`<company scope>` is `Company::scope(…, 'page')`. With two active companies on the server (`hidesUnowned()`), it is
`LOWER(TRIM(COALESCE(page,''))) IN (<the company's page keys>, '')` for both companies; with one company it was
nothing at all (the query unchanged).

### Findings

1. **No predicate in these queries is both selective and usable by an index.** (high)
   - `compare_state IS NULL OR = 'waiting'`: import and live encodes never get a `compare_state` (only this command
     writes it, and only for shadow rows; `ImportShadow`, `FlowHook`, `FlowEncode`, `Upload` create rows without it).
     So `compare_state IS NULL` is nearly the whole table and the `compare_state` index is no help: MySQL reads every
     row.
   - `mode='shadow'`: the selective one (shadow rows are a small part of the table), but no index starts with `mode`.
   - `created_at` window (statement 2: the last 48 hours): selective, but the only index with `created_at` is
     (page, created_at), and its first column is wrapped in a function (finding 2).
   - compare-final: `final_compare IS NULL` is the selective one (only the not-yet-compared rows), but it is JSON with no
     index. `macro_output_id IS NOT NULL` and `status='done'` match most rows. So each 200-row chunk walks the primary key
     from the last id until it has found 200 open rows; when the open rows are few and spread out (orders still
     waiting for the Macro import, up to 72 hours), one run walks most of the table.
2. **`LOWER(TRIM(COALESCE(page,'')))` defeats `order_encodes_page_created`.** (high) A function on the column makes the
   page condition non-sargable, so MySQL cannot range-scan (page, created_at) for "this company's pages, last 48 hours",
   which is the one index that could have made statement 2 cheap. It is evaluated row by row after a full read.
   But on its own a plain page match would not fix it: one company's pages are a large share of the table, so the page
   filter is not selective; it is useful only together with `created_at` (statement 2) or `mode`.
3. **Every row read is a wide row.** (medium-high) order_encodes keeps `input`, `outputs`, `steps`, `usage`, `sheet`,
   `compare` JSON in the row. A full scan reads the whole clustered index (all of that) through the buffer pool, pushing
   out the pages the site needs; statement 2 also returns `SELECT *` of the due rows.
4. **Statement 1 is an UPDATE over a full scan.** (high for the mechanism, medium for it being the main 504 cause) Under
   InnoDB REPEATABLE READ an UPDATE with no usable index locks every row (and gap) it examines, not only the ones it
   changes, until it commits. For minutes, every app insert or update of order_encodes (the encoder, FlowHook,
   ImportShadow, the import, compare-final's own row updates) waits behind it; requests that write an order queue up
   and time out at the proxy: the 504s.
5. **Twice as many runs since the second company.** (high) The schedule has the base entry plus a `--company` entry per
   other active company (routes/console.php ~321-328 and ~479-480). With two companies: compare twice every 10 minutes,
   compare-final twice every 15, so at :00 and :30 four full scans start together. `withoutOverlapping(30)` is per
   command and company: a run longer than the interval is skipped, but one stuck past 30 minutes lets the next start.
6. **Why from about Dec 15.** (medium, inferred) The scope changes from "no condition" to the `LOWER(TRIM(…)) IN` form,
   and the per-company entries (in the schedule since 368c, Dec 11) start running, only when a second company is
   active on the server (its rows moved in around Dec 14-15). The code alone cannot date the activation; the
   `company.<slug>.active` app_settings row's `created_at` on the server would. The table also keeps growing (525k on Dec 14). A full scan that took tens of
   seconds with one company and run once becomes several concurrent ones, each with a row-by-row function, and crosses
   into minutes. A read of the slow query log on the server (diagnostician) would confirm `Rows_examined` and the times.

### Proposed fix (spec 400, about 3 hours with tests; index build online)

1. **One composite index for the compare:** `order_encodes_compare_open (mode, compare_state, created_at)`. Statement 1
   becomes a range read of `mode='shadow' AND compare_state IS NULL/'waiting' AND created_at < …`, statement 2 of the
   same with the 48-hour window: only the open shadow rows (hundreds to a few thousand), with the page function applied
   to those few. Added like 372t: `ALGORITHM=INPLACE, LOCK=NONE`, `lock_wait_timeout` 5 s, skipped if present. Build
   time on ~550k wide rows: a few minutes, no table lock.
2. **The UPDATE by id:** select the ids through that index first, then `UPDATE … WHERE id IN (…)` in chunks of 500, so no
   statement locks more than the rows it changes.
3. **An index for compare-final's open rows:** a virtual generated column `final_open` = `IF(final_compare IS NULL AND
   macro_output_id IS NOT NULL, 1, NULL)` with index (final_open, id) (adding a virtual column is instant on MySQL 8;
   the index is built online). The chunk query becomes `WHERE final_open = 1 AND id > ? ORDER BY id LIMIT 200`, reading
   only open rows; the company scope and `status`/`mode` filters stay as they are on those rows. (Alternative without a
   schema change: bound the scan with `id >= <first id of the last 4 days>`, but rows left open while the switch is off
   would be skipped, so the column is safer.)
4. **Optional, wider:** a stored, indexed `page_key` column (written with `Company::pageKey` / `sqlKey`, as other tables
   already do) so `Company::scope` on order_encodes can be a plain `page_key IN (…)`. It helps every order_encodes page
   that scopes by company; for these two jobs points 1-3 are what matters. Needs a backfill of ~550k rows in id chunks,
   so it is a separate, bigger spec (about half a day).
5. While 400 is built and checked: keep the switch off; turn it on after 400 is live and one run of each command
   finishes in seconds (slow query log empty for order_encodes).
