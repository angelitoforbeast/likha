# 422 Send the J&T waybills to TeleSMS automatically: result

Branch `feat/422-waybills-to-telesms`, base `ae487ce9`. Commits: spec `d163f79b`, tests `9aea1e23`, code `f768ebc2`,
this result (head). Nothing deployed, merged or run on a server. The feed is OFF for every company until switched on.

## What changed

| File | What |
|---|---|
| app/Services/Telesms/WaybillFeed.php (new) | The feed: switch, cursor, read, batches, POST, failures, page figures. |
| app/Console/Commands/TelesmsSendWaybills.php (new) | `telesms:send-waybills` (with `--company`, RunsForCompany). One run for one company. |
| routes/console.php | Base entry `telesms:send-waybills` every 5 minutes, `withoutOverlapping(10)`, `runInBackground()`; the same per active company in the per-company block (`--company=<slug>`). |
| app/Http/Controllers/OrderEncodeTelesmsController.php, routes/web.php | `POST /order-encode/telesms/waybills` (`on` = 1/0), CEO or Owner (the page's own check), logs `TELESMS_WAYBILLS_SWITCH` (company, on, user id). The page gets `waybills` (WaybillFeed::view()). |
| resources/views/order-encode/telesms.blade.php | Section "Send J&T waybills to TeleSMS": On/Off, Turn on / Turn off, Last successful send, Rows sent today, Copied up to, Last error, Last rejected rows. |
| config/telesms.php | `waybill_feed`: start_days 60 (env TELESMS_WAYBILL_FEED_START_DAYS), batch 500, batches_per_run 20, max_bytes 1,900,000, settle_seconds 120 (env TELESMS_WAYBILL_FEED_SETTLE_SECONDS), timeout 30 s, max_run_seconds 240. |
| app/Support/CompanySetting.php, database/company_move/settings.php | `telesms_waybills.enabled` and `telesms_waybills.state` are per-company keys (marked `company` for a company move). |
| database/migrations/later/2026_12_17_422000_add_host_updated_index_to_from_jnts.php (new) | Index `idx_from_jnts_host_updated (host_scope, updated_at, id)`. |
| tests/Feature/Company/fixtures/schedule-one-company.json | The pinned one-company schedule gains the one new base entry (regenerated with the test's own dump; diff is only that entry). |

## The contract as sent

`POST {company TeleSMS url}/api/v1/jnt-waybills`, `Authorization: Bearer <company order_feed_key>` (both through
`CompanyConfig::get`, as `TelesmsOrders`), `Content-Type: application/json`, body `{"sent_at": "Y-m-d H:i:s" (Manila),
"rows": [...]}`. Each row has the 23 contract fields in the contract's order. `cod` is a number (`"1,250.50"` → 1250.5,
not numeric → null); `submission_time`, `signingtime` and `source_updated_at` are `Y-m-d H:i:s` as stored (Manila);
every other field is a string or null (blank → null). A row with no waybill number is not sent (the contract needs one)
but the cursor passes it.

## The switch and where it is

- Page: **/order-encode/telesms** ("Order encode: confirmation calls (TeleSMS)"), CEO or Owner, the section at the top of
  the list. It is the page that shows whether the company's TeleSMS URL and key are set ("Not set up on this site").
- Stored per company in app_settings: `telesms_waybills.enabled` ('1'/'0', missing = off). The server's own company
  writes the plain key (as every CompanySetting key); another company writes `company.<slug>.telesms_waybills.enabled`
  and reads only its own row (never the server company's switch or cursor, as AiFollowups does).
- Turning it on the first time sets the cursor to now − `start_days` (60) days. Off then on again goes on from the
  cursor. Off: the command does nothing.
- A company with no TeleSMS URL or key sends nothing even when on (the page says "Nothing is sent until the TeleSMS URL
  and key are set."). Another company never borrows the server's env URL/key (CompanyConfig rule).

## The cursor

`telesms_waybills.state` (JSON, per company): `cursor_at` (updated_at, `Y-m-d H:i:s`), `cursor_id`, `last_ok_at`,
`day` + `sent_today`, `last_error` {at, status, reason}, `rejected` {at, count, first (up to 5: waybill_number,
reason)}.

- Each batch reads the company's rows with `(updated_at, id) > (cursor_at, cursor_id)` and `updated_at <= upper`, in
  `(updated_at, id)` order, at most 500. The cursor moves to the last row of the batch only after a 200; the state is
  saved after every successful batch, so a crash loses at most the batch in flight (re-sent; TeleSMS upserts by waybill).
- A changed row gets a later `updated_at` (the J&T upload sets `NOW()`, the trackers `now('Asia/Manila')`), so it is
  sent again.
- `upper` = the earlier of the app clock (Manila) and MySQL `NOW()`, minus `settle_seconds` (120). Rows of the last
  2 minutes wait one run, so rows an import is still committing with an earlier `updated_at` are not passed over. If the
  MySQL clock is not Manila (see the live checks), this still never skips a row; it only delays rows stamped in Manila.
- Up to 20 batches a run; no new batch after 240 s (runs are 5 minutes apart). A body over 1.9 MB is halved until it
  fits (each POST < 2 MB).

Failures (S-422.2), all keep the cursor and end the run; the next run tries the same rows:

| Answer | Recorded reason (`last_error`, never the key or phone numbers) |
|---|---|
| 401 / 403 | "TeleSMS refused the key (HTTP 401); check the TeleSMS order feed key. Tried again at the next run." |
| 422 and other 4xx | "TeleSMS refused the batch (HTTP 422): <TeleSMS message, one line, digit runs of 7+ masked as [number], 200 chars>" |
| 404 / 408 / 429 / 5xx | "TeleSMS did not take the batch now (HTTP 503); will try again at the next run." (404 = receiver not deployed yet, as the order feed treats it) |
| timeout / no answer | status null, "TeleSMS did not answer (timeout); will try again at the next run." |
| 200 with `rejected` | `rejected` {count, first 5 with masked reasons}; the cursor moves on. |

Each failure also logs one `TELESMS_WAYBILLS_FAILED` warning (company, result, status, the masked reason).

## Company isolation (S-422.4)

The rows are read with `JntRows::scope` (the site's from_jnts company scope, `host_scope`) on every statement, and each
read is split per host_scope value of the company: the server's own company `NULL`, `''` and its slug; another company
its slug. A test checks the feed reads exactly the rows `JntRows::scope` gives for each company. With one company on the
server, rows tagged with another (inactive) company's slug are not sent (stricter than `JntRows::scope`, which adds no
clause then).

## Migration and expected time

`database/migrations/later/2026_12_17_422000_add_host_updated_index_to_from_jnts.php`, not run by a plain `migrate`:

```
php artisan migrate --path=database/migrations/later/2026_12_17_422000_add_host_updated_index_to_from_jnts.php
```

`CREATE INDEX idx_from_jnts_host_updated ON from_jnts (host_scope, updated_at, id) ALGORITHM=INPLACE LOCK=NONE`,
lock_wait_timeout 10 s, skipped if the index exists. Key ~96 bytes. Expected time: spec 409's from_jnts index (~1.4 KB
key) built in 7.1 s on 2.56 M rows locally and "tens of seconds, a few minutes at most" on production; this key is ~15
times narrower, so expect well under a minute on production (~2.5 M rows), online. Not measured on a MySQL copy here (see
deviations). Until it exists the command reads nothing and writes "The from_jnts index idx_from_jnts_host_updated is not
built yet ..." as the last error.

## EXPLAIN (test DB, sqlite, two companies; from `WaybillFeedLoadTest`)

```
likha#0: SEARCH from_jnts USING INDEX idx_from_jnts_host_updated (host_scope=? AND updated_at=? AND id>?)
likha#1: SEARCH from_jnts USING INDEX idx_from_jnts_host_updated (host_scope=? AND updated_at>? AND updated_at<?)
likha#2: SEARCH from_jnts USING INDEX idx_from_jnts_host_updated (host_scope=? AND updated_at=? AND id>?)
likha#3: SEARCH from_jnts USING INDEX idx_from_jnts_host_updated (host_scope=? AND updated_at>? AND updated_at<?)
likha#4: SEARCH from_jnts USING INDEX idx_from_jnts_host_updated (host_scope=? AND updated_at=? AND id>?)
likha#5: SEARCH from_jnts USING INDEX idx_from_jnts_host_updated (host_scope=? AND updated_at>? AND updated_at<?)
incepxion#0: SEARCH from_jnts USING INDEX idx_from_jnts_host_updated (host_scope=? AND updated_at=? AND id>?)
incepxion#1: SEARCH from_jnts USING INDEX idx_from_jnts_host_updated (host_scope=? AND updated_at>? AND updated_at<?)
```

Every read is an index range in the ORDER BY's order: no `USE TEMP B-TREE FOR ORDER BY`, no table scan. Pairs: the
cursor's own second after its id, then later seconds; likha (server's company) has three pairs (NULL, '', 'likha').

## Load and the order feed (S-422.5)

- Per batch: 2 (another company) or 6 (server's company) index-range reads of at most 500 rows each, then one POST.
- The command runs in its own process (`runInBackground`), not on a queue: the order feed's `default` database queue and
  its workers are never used (test: `Queue::assertNothingPushed`). The scheduler is not held while it runs.
- `withoutOverlapping(10)` per company (the mutex includes `--company`).

## Cases

| Story | Test (tests/Feature/Telesms/Waybills/) | Result |
|---|---|---|
| S-422.1 | WaybillFeedSendTest::sends_the_rows_after_the_cursor_in_order_per_the_contract_and_moves_the_cursor_after_a_200 (URL, Bearer, JSON, sent_at, field list and types, order by (updated_at, id), cursor, changed row re-sent, nothing new = no call) | pass |
| S-422.1 | ...::batches_of_500_and_at_most_20_batches_per_run_so_a_backlog_drains_over_runs (10,501 rows: 20×500, then 500+1) | pass |
| S-422.1 | ...::a_row_written_in_the_last_two_minutes_waits_for_the_next_run | pass |
| S-422.1 | ...::a_body_over_the_size_limit_is_sent_as_smaller_batches_each_under_2_MB | pass |
| S-422.1 | ...::a_row_without_a_waybill_number_is_passed_over_without_holding_the_cursor | pass |
| S-422.1 | ...::scheduled_every_5_minutes_without_overlap_in_the_background_and_per_company | pass |
| S-422.1 | ...::the_switch_off_or_no_url_or_key_sends_nothing | pass |
| S-422.2 | WaybillFeedFailuresTest::a_401_stops_the_run_keeps_the_cursor_and_records_the_error_without_the_key (also: not in state, not in logs; next run re-sends) | pass |
| S-422.2 | ...::a_422_stops_the_run_keeps_the_cursor_and_records_a_short_reason_without_phone_numbers | pass |
| S-422.2 | ...::a_429_a_5xx_or_a_timeout_keeps_the_cursor_and_the_next_run_tries_again (and 200 then timeout keeps the first batch) | pass |
| S-422.2 | ...::rejected_rows_are_recorded_with_count_and_first_reasons_and_do_not_hold_the_cursor | pass |
| S-422.3 | WaybillFeedSwitchTest::off_by_default_and_the_page_shows_the_switch_off | pass |
| S-422.3 | ...::turning_it_on_the_first_time_starts_60_days_back_and_the_page_shows_the_last_send_rows_today_and_last_error (and the count resets the next day) | pass |
| S-422.3 | ...::turning_it_off_stops_the_sends_and_on_again_keeps_the_cursor | pass |
| S-422.3 | ...::the_start_is_a_config_value | pass |
| S-422.3 | ...::only_a_ceo_or_owner_sees_or_changes_the_switch | pass |
| S-422.4 | WaybillFeedCompanyTest::each_company_sends_only_its_own_rows_to_its_own_telesms_with_its_own_key | pass |
| S-422.4 | ...::a_company_with_no_url_or_key_sends_nothing_even_switched_on | pass |
| S-422.4 | ...::the_server_companys_switch_and_cursor_are_never_another_companys | pass |
| S-422.4 | ...::the_feed_reads_exactly_the_rows_the_site_company_scope_gives | pass |
| S-422.5 | WaybillFeedLoadTest::every_read_uses_the_host_updated_index_in_order_without_a_sort (EXPLAIN above) | pass |
| S-422.5 | ...::the_index_migration_builds_online_on_mysql_and_twice_is_harmless | pass |
| S-422.5 | ...::without_the_index_nothing_is_read_or_sent_and_the_page_says_why | pass |
| S-422.5 | ...::the_feed_puts_no_job_on_any_queue | pass |

Red check: with the tests committed and app/, config/, routes/, resources/, database/ put back to the base (git stash),
24/24 error; at head 24/24 pass.

## Test commands and outputs

This worktree's `vendor/` is a junction to likha-wt421's vendor. Composer's optimized classmap and Laravel's inferred
base path then point at **likha-wt421** (its `app/`, `routes/`, migrations), so a plain `vendor/bin/phpunit` here tests
the other worktree's code. Every run below used a bootstrap (outside the repo) that sets `APP_BASE_PATH` to the current
directory and puts a PSR-4 loader for `App\`, `Database\`, `Tests\` of the current directory in front of composer's:

```
php -d memory_limit=2G vendor/bin/phpunit --bootstrap <scratch>/wt-bootstrap.php tests/Feature/Telesms/Waybills
OK (24 tests, 186 assertions)    Time: 00:35
```

Regression set (63 units in parallel, the same bootstrap), on the base `ae487ce9` (a detached worktree) and on the
branch: every folder and file of tests/Feature/Company, tests/Feature/CompanyMove, tests/Feature/OrderEncode/Telesms*Test.php
(the order feed), tests/Feature/Telesms.

| | Base ae487ce9 | Branch |
|---|---|---|
| Tests | 1,410 (1,263 + CompanyMove 147 rerun alone) | 1,434 (= base + 24 new) |
| Failing units | none (CompanyMove: the PHP process died at 42%, exit 127; rerun alone below) | first run: BackgroundPerCompanyTest (2, the pinned schedule fixture, fixed by adding the new entry) and 368d (1, `OneCompanySqlTest::test_S_368d_C3_one_company_id_routes_send_todays_sql`, 404 on a `Storage::fake` file, a parallel-run flake: passes alone and on rerun) |
| Rerun | CompanyMove alone: OK (147 tests, 2471 assertions) | BackgroundPerCompanyTest: OK (8 tests, 130 assertions); 368d: OK (118 tests, 977 assertions); CompanyMove: OK (147 tests, 2473 assertions) |

No new failure compared with the base.

## Deviations

1. The TeleSMS URL and key are not set on any page on this site (env, or company config rows written by
   `company:import-config`). The switch is on /order-encode/telesms, the page that shows whether they are set.
2. The switch and state are CompanySetting keys (the per-company setting precedent of `ai_followups.enabled`,
   `nexus_stock_*`), not CompanyConfig rows like the URL/key: a CompanyConfig row of the server's own company is ignored
   while APP_COMPANY_ROWS is off, so a page switch stored there would do nothing on such a server. Another company reads
   only its own rows (CompanySetting would otherwise fall back to the server company's switch and cursor; found by a test).
3. The read is split per host_scope value (each statement still carries `JntRows::scope`) so that each is an ordered
   index range; with one company on the server this sends only NULL/''/own-slug rows, not rows tagged with another slug.
4. 404 is "try later" (as the order feed: the receiver may not be deployed yet); 403 is treated like 401; other 4xx
   like 422. Every failure ends the run and the next run tries the same rows, so "stop" and "try later" differ only in
   the recorded reason.
5. Added a 2-minute settle window and the min(app clock, MySQL NOW()) upper end (not in the spec) so rows are never
   skipped by the cursor.
6. The command refuses to read without the index (records why) instead of scanning from_jnts.
7. No MySQL EXPLAIN or build time measured: the local Docker MySQL copy of spec 409 was not reachable (Docker not
   running), and no database credentials were opened. The EXPLAIN is the sqlite test DB's; MySQL is a live check below.

## What to check live before switching it on

1. Build the index on each server (Likha and Incepxion share the Incepxion server now; the old Likha server is frozen):
   the `migrate --path=...later/2026_12_17_422000...` line above; check `SHOW INDEX FROM from_jnts WHERE Key_name =
   'idx_from_jnts_host_updated'`.
2. EXPLAIN one read per company on MySQL, read-only, e.g. for the server's company:
   `EXPLAIN SELECT id, updated_at, waybill_number FROM from_jnts WHERE (host_scope IN ('<server co>', '') OR host_scope IS NULL)
   AND host_scope IS NULL AND updated_at > '2026-10-18 00:00:00' AND updated_at <= NOW() ORDER BY updated_at, id LIMIT 500`
   and for the other company `... WHERE host_scope = '<co>' AND host_scope = '<co>' AND updated_at > ... ORDER BY updated_at, id LIMIT 500`.
   Expect `key = idx_from_jnts_host_updated`, `type = range`, no "Using filesort".
3. `SELECT @@global.time_zone, @@session.time_zone, NOW()`: if NOW() is not Manila time, the J&T upload's status
   updates are stamped in another zone; nothing is skipped, but Manila-stamped rows then wait up to that offset.
4. How many rows the first run has to copy: `SELECT COUNT(*) FROM from_jnts WHERE updated_at > NOW() - INTERVAL 60 DAY`
   per company (bounded query). At 10,000 rows a run (every 5 minutes) that many rows take that many/120,000 hours.
5. The TeleSMS receiver (its own spec) is live at `/api/v1/jnt-waybills` and accepts the company's order feed key (one
   test POST from TeleSMS's side, or watch the first run's last error on the page: 404 means not deployed yet).
6. Each company's TeleSMS URL/key resolve (the existing "Not set up on this site" line on /order-encode/telesms as each
   company's CEO).
7. Then switch it on per company on /order-encode/telesms and watch "Last successful send", "Rows sent today" and "Last
   error" for the first runs.
