# 405 result: J&T status, saved field keys and staff status read only what they need

Branch `fix/405-small-slow-pages`, built on `1d777893` (live). Not pushed, merged or deployed.

Commits, oldest first:
- `9fb8d0be` docs(specs): the spec;
- `4b80e9bb` perf: the three reads, the two later/ index migrations, the tests;
- this result file and slice 405 in `qa/stories.md`.

## What changed, query by query

Plans below are reasoned from the indexes in the migrations and MySQL 8.4's documented access methods (range, loose
index scan, eq_ref). No production or local MySQL was reachable from this worktree (no credentials outside .env), so
there is no EXPLAIN output here; the tests check the SQL shape on sqlite. Running EXPLAIN on the server after the
indexes are built is the open check (see the end).

### 1. /jnt/status, its copy (`?copy=1`) and the sheet export (ExportJntStatusToGsheet)

Before (in the row query and, for the page, in the paginator's COUNT too):

```sql
... FROM from_jnts j
LEFT JOIN (SELECT waybill, MAX(botcake_psid) AS botcake_psid FROM macro_output GROUP BY waybill) mo
       ON mo.waybill = j.waybill_number
...
```

The derived table is materialised in full first: a GROUP BY over every order (~2.87M rows), on every request and every
page count (up to 625 s).

After: the from_jnts query has no macro_output join. After the fetch, `App\Services\Jnt\JntPsids::attach()` takes the
waybills of the rows fetched (50 for a page, the filtered rows for the copy and the non-paginated statuses, 500 per
chunk for the export) and runs, per 1,000 waybills:

```sql
SELECT waybill, MAX(botcake_psid) AS botcake_psid FROM macro_output WHERE waybill IN (?, ..., ?) GROUP BY waybill
```

`waybill IN (...)` is a range on the existing `macro_output_waybill_index` (2025_08_04 migration); the rows read are
only the orders of those waybills, already in waybill order for the GROUP BY. The COUNT of the page no longer touches
macro_output at all.

Same result: each row gets MAX(botcake_psid) of its waybill, NULL when there is no order or the waybill is NULL (the
join never matched NULL). Waybills are matched as the join compared them: on MySQL with the columns' collation
(utf8mb4_unicode_ci: case and trailing spaces ignored), elsewhere exactly (`JntPsids::key`). A waybill repeated in the
rows is looked up once.

Company: unchanged. The from_jnts rows are still the company's (host_scope); the psid lookup is by those rows' waybills,
as the subquery was (it had no company clause either). The reviewed scan entries for the old subquery
(`ExportJntStatusToGsheet::rowsQuery@macro_output`, `JntStatusController::index@macro_output`) moved to the one new site
`app/Services/Jnt/JntPsids.php::lookup@macro_output`, same SAFE-ROW reason.

`ExportJntStatusToGsheet::rowsQuery()` no longer selects botcake_psid; the new public `sheetRows()` attaches it per
chunk and builds the sheet cells (same 11 columns, same order).

### 2. ChatbotPageCheck: the saved field keys (knownNames, cached 10 minutes per company)

Before:

```sql
SELECT DISTINCT `key` FROM chatbot_customer_values WHERE <company page filter> LIMIT 5000
```

`key` is not a prefix of any index; the only index with page_id is the unique (page_id, psid, key), so MySQL walked it
whole (avg 15.1M rows examined, up to 434 s).

After (`ChatbotPageCheck::storedKeys()`):

```sql
SELECT DISTINCT page_id, `key` FROM chatbot_customer_values WHERE <same company page filter> LIMIT 100000
```

then the keys are made unique in PHP and capped at 5,000 as before. With the new index
`chatbot_customer_values_page_key_idx (page_id, key)`, DISTINCT page_id, key is the index's whole prefix, so MySQL can
read it as a loose index scan ("Using index for group-by"): one dive per (page, key) pair, with the company filter
(`page_id IN (...) OR page_id IS NULL OR page_id = ''`, or `NOT IN (...) OR IS NULL`, or none for one company) as its
range. The pairs are pages x saved keys (thousands, not millions). The 100,000 bound is only a guard.

The company filter is the same `Company::scope(..., 'page_id', null, 'id')` call as before, and the cache keys are
unchanged. Without the index the new read is no slower than the old one (same index walk).

Test changed: `ChatbotPageCheckCompanyTest::test_S_368b_4_one_company_reads_every_field_under_todays_key` asserted that
no query named `page_id`; the read now selects page_id, so it asserts instead that the read has no where clause.

### 3. /api/staff-status: each person's last event (StaffFeedController::status)

Before:

```sql
SELECT user_id, kind, created_at FROM staff_events
WHERE id IN (SELECT MAX(id) FROM staff_events WHERE user_id IN (...) GROUP BY user_id)
```

MySQL turned the IN subquery into a semi-join driven from the outer table: a full scan (~1.6M rows, avg 9.8 s, max
35.6 s, 229 runs a day).

After:

```sql
SELECT e.user_id, e.kind, e.created_at FROM staff_events AS e
INNER JOIN (SELECT user_id, MAX(id) AS max_id FROM staff_events WHERE user_id IN (...) GROUP BY user_id) AS m
        ON m.max_id = e.id
```

With the new index `staff_events_user_id_id_idx (user_id, id)` the derived table is a loose index scan (MAX of the last
column per group: one dive per user); the join is then one primary-key lookup per user (eq_ref). The older
(user_id, created_at) index is in time order, not id order, so MAX(id) could not use it. Same rows as before: the event
with each listed user's highest id. staff_events has no company column; the feed is the server's (unchanged).

## Migrations (both in `database/migrations/later/`, run with `migrate --path`)

| File | Index | Expected time |
|---|---|---|
| `2026_12_16_405000_add_page_key_index_to_chatbot_customer_values.php` | `chatbot_customer_values_page_key_idx` (page_id, key) | ~14.6M rows: a few minutes (estimate 2-6 min; one read of the table plus a sort of ~14.6M short entries) |
| `2026_12_16_405100_add_user_id_index_to_staff_events.php` | `staff_events_user_id_id_idx` (user_id, id) | ~1.6M rows: under a minute (estimate 10-30 s) |

```
php artisan migrate --path=database/migrations/later/2026_12_16_405000_add_page_key_index_to_chatbot_customer_values.php
php artisan migrate --path=database/migrations/later/2026_12_16_405100_add_user_id_index_to_staff_events.php
```

A plain `php artisan migrate` does not run them. Both follow the 381000 later/ pattern: `CREATE INDEX ... ALGORITHM=INPLACE
LOCK=NONE` (writes go on during the build; if MySQL cannot do it online it fails instead of locking), session
`lock_wait_timeout = 5` (gives up instead of queueing behind a long query's metadata lock; just run it again), and an
index of that name or with the same columns is skipped (rerun-safe). down() drops only that index name, online.
They can go before or after the code: the code is correct without them, only slow as today. Best soon after the code,
off the busiest minutes, and the chatbot_customer_values one while no long query holds that table. Note: InnoDB keeps
the writes made during the build in its online log (innodb_online_alter_log_max_size); a very heavy write burst during
the build can make it fail, then run it again.

Way back: revert the code commit; the indexes can stay.

## Tests

New:
- `tests/Feature/Jnt/JntStatusPsidTest.php` (6 tests): page, non-paginated status, copy TSV and sheet export give the
  same psid as the old join for each company (rows of both companies; MAX of two orders, a waybill with no order, an
  order with no psid); one company the same; S-405.2: one macro_output read per request, `waybill in (...)`, none in the
  count or row query; chunks of 1,000, a NULL waybill and a repeated waybill.
- `tests/Feature/Chatblast/ChatbotPageCheckKeysTest.php` (4 tests): each company's keys equal the old read's, one
  company too; the read is `select distinct "page_id", "key" ... where "page_id" in (?)`; the index migration's SQL,
  up twice, down, not in the plain folder.
- `tests/Feature/StaffActivity/StaffFeedApiTest.php` (+2): last_event is each person's highest-id event (also when its
  time is older), none for a person without events; the SQL is the join to the derived MAX(id), no `id in (select`;
  the index migration's SQL, up twice, down, not in the plain folder.

Runs (developer, 2026-12-16, this branch):

| Folder | Result |
|---|---|
| `tests/Feature/Jnt` | 165 tests, 66484 assertions, OK (5 skipped: the MySQL perf tests) |
| `tests/Feature/StaffActivity` | 68 tests, 262 assertions, OK |
| `tests/Feature/Chatblast` | 3271 tests, 158899 assertions: 2 failures, both timing checks under load (`GatewaySendStallsTest` S_383_A_1 "longest gap 63 ms <= 50", `SequencePoolThroughputTest` BP_2_H "7.96 >= 8.0 steps/s"); neither touches the changed code. Rerun alone: `GatewaySendStallsTest` 14 tests OK, BP_2_H OK. 6 skipped, 68 PHPUnit deprecation notices (data providers, none in the new tests) |
| `tests/Feature/Company/368b` | 215 tests, 1910 assertions, OK |
| `tests/Feature/Company/381` | 94 tests, 469 assertions, OK |
| `tests/Feature/Company/CompanyScanTest.php` | 6 tests, 8 assertions, OK |
| `tests/Feature/Checklist` (also reads /api/staff-status) | 292 tests, 1332 assertions, OK |

Full suite not run (per the brief).

## Open

- EXPLAIN on the server after the indexes are built, to confirm the plans above: `Using index for group-by` on
  chatbot_customer_values_page_key_idx and staff_events_user_id_id_idx, `range` on macro_output_waybill_index. If MySQL
  picks the unique (page_id, psid, key) index for the keys read, a FORCE INDEX would be the follow-up (not added now:
  it errors while the index does not exist yet).
- The psid lookup reads macro_output by waybill without a company clause, as the old subquery did (reviewed SAFE-ROW).
  If a waybill could ever belong to orders of both companies, the column would show the higher psid of the two, today
  and after this change alike.
