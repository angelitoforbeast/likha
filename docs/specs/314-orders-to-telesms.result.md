# Result: spec 314 New orders are sent to TeleSMS

**Status:** partial (plan sent; waiting for the reviewer's go)
**Date:** 2026-11-28
**Branch / PR:** `feat/314-orders-to-telesms` / none yet
**Preview or run link:** none (nothing is deployed in this job)

## Summary

Plan written: `docs/plans/314-orders-to-telesms.md`. No code yet.

## Progress

- Stage 0 (spec and result committed): done, 80a6ba98.
- Stage 0b (plan): done, b335bcd9. The reviewer answered "go": all 14 rulings accepted; production is MySQL 8.0 on both sites; keep `ALGORITHM=INSTANT` with no fallback (the migration fails if the server refuses); A1 one test that `failed()` / `retryUntil` still give `gave_up` after a worker restart mid-backoff; A2 the `updateField`/`bulkUpdate` proposed task names the two columns.
- Stage 1 (config, migration, stories): done, e93f0192. Red: `test_migration_adds_and_drops_the_two_nullable_columns` — `FileNotFoundException` (no migration yet). Green: 2 passed (8 assertions).
- Stage 2 (service, job, Upload to macro path): done. Red, watched with `TelesmsOrders` not present and the hook not wired: `test_s_314_1_1_an_upload_insert_queues_one_job_after_commit_and_a_2xx_marks_the_row_sent_with_the_time` — "Failed asserting that 0 is identical to 1." (no job pushed); the other 11 — `BindingResolutionException` (no service). Green: 12 passed (79 assertions). Note: the service was drafted before these tests were written; the red was watched before the hook and the service were in the tree.
- Stage 3 (Encode order, both sheet imports, test run, TeleSMS down): done. Red, watched with the three new hook lines removed: `test_s_314_1_1_a_likha_import_insert_sends_the_new_row`, `test_s_314_1_1_a_macro_import_insert_sends_the_new_row`, `test_s_314_1_4_a_likha_import_that_rereads_an_existing_row_updates_it_and_sends_nothing`, `test_s_314_1_4_a_macro_import_that_rereads_an_existing_row_sends_only_the_new_one`, `test_s_314_1_1_an_encode_order_run_sends_the_new_row` — "Failed asserting that 0 is identical to 1." (no job pushed); `test_s_314_1_3_the_macro_import_phone_is_normalised_when_sent_and_the_stored_row_is_not_changed` — `ErrorException` (no POST). Green: 24 passed (163 assertions) across `TelesmsOrdersTest` and `TelesmsImportsTest`.
- Stage 4 (retries, pause and probe, refusals): done. Red, watched with `telesms:orders-resume` not present: `test_s_314_3_2_a_401_pauses_sending_queued_orders_wait_and_a_good_probe_resumes_them` and `test_s_314_3_2_a_403_pause_that_outlasts_the_retry_window_gives_up_and_none_is_dropped_before` — `CommandNotFoundException: The command "telesms:orders-resume" does not exist.` The retry, backoff, give-up and refusal code came with stage 2, so those cases (3.1, 3.3) passed on first run apart from one wrong expected value in the test itself (`<b>x</b>` cleans to `bxb`, not `bx`), which I corrected. A1 (worker restart mid-backoff, real database queue and `queue:work --once`) passed. Green: 16 passed (115 assertions).
- Stage 5 (page setting, admin page): done. Red, watched with the stage-5 app changes set aside: `test_s_314_4_1_the_grid_sets_telesms_order_calls_on_or_off_per_page_validated_and_logged` — "Expected response status code [422] but received 200."; `test_s_314_4_2_the_page_shows_per_day_counts_by_reason_and_the_failed_and_given_up_orders` — "Expected response status code [200] but received 404."; `test_s_314_4_2_resend_queues_a_failed_or_given_up_order_again_and_refuses_one_that_is_not` — "received 404". Two existing grid tests list the known columns, so they gained `telesms.order_calls` (`PageSettingsGridTest`: the known-column list and the column-group map). Green: `tests/Feature/PageSettings` and `TelesmsPageTest` together, 154 passed (1285 assertions).

## Case table
(one row per case: case ID | test name | pass/fail with the output line)

## Story changes

## Done-when checklist

## How to run

Tests: `composer test` (all), or `php artisan test tests/Feature/OrderEncode/TelesmsOrdersTest.php tests/Feature/OrderEncode/TelesmsImportsTest.php tests/Feature/OrderEncode/TelesmsFailuresTest.php tests/Feature/OrderEncode/TelesmsPageTest.php tests/Feature/Telesms/TelesmsMigrationTest.php`. TeleSMS is always `Http::fake`d; `phpunit.xml` blanks `TELESMS_URL`, `TELESMS_ORDER_FEED_KEY` and `TELESMS_ORDER_FEED_SINCE`.

Set-up on each site (`likha`, then `incepxion`; same code, same values, each with its own key). Nothing calls TeleSMS until steps 2 to 4 are all done:

1. Deploy, then `php artisan migrate` (adds `macro_output.telesms_state` and `telesms_sent_at` with `ALGORITHM=INSTANT`; see Merge danger for the case where MySQL refuses instant). Workers: the sends run on the database queue `default`, which the Forbeast order sends already use; `telesms:orders-resume` runs from the scheduler every 5 minutes.
2. Env (never in the database, never logged): `TELESMS_URL=<TeleSMS base URL, no trailing path>` (the code adds `/api/v1/voice-notices/orders`) and `TELESMS_ORDER_FEED_KEY=<this site's key from TeleSMS>`. Then `php artisan config:cache`.
3. Go-live: `TELESMS_ORDER_FEED_SINCE=2026-12-01T09:00:00+08:00` (ISO 8601; rows created before it are never sent; empty = off). Optional, with defaults: `TELESMS_ORDER_FEED_MAX_AGE_HOURS=24`, `TELESMS_ORDER_FEED_RETRY_HOURS=6`, `TELESMS_ORDER_FEED_PAUSE_MINUTES=15`, `TELESMS_ORDER_FEED_QUEUE=default`. Then `php artisan config:cache` and `php artisan queue:restart`.
4. Turn a page on: `/chatblast/page-settings`, the page's row, the Botcake cell line "TeleSMS order calls", type `on` (or `off`). Absent = off. The cell's history shows who changed it and when.
5. See the sends: `/order-encode/telesms` (CEO only; also linked from `/order-encode/forbeast`): per order day, sent, skipped by reason, failed by HTTP code, gave up, queued or paused now; below, failed, given-up and stuck orders with Resend.

## Rulings
(Ruling: <decision> — <why> — <cost if wrong>)

Proposed with the plan (the reviewer may overrule any of them before the build):

- Ruling: the go-live is the config key `telesms.order_feed.since` (new `config/telesms.php`, env `TELESMS_ORDER_FEED_SINCE`), compared with the row's `created_at`; URL and key stay in `config/services.php` (`services.telesms.url`, `services.telesms.order_feed_key`) — the spec names the key `telesms.order_feed.since` and puts only the secrets in `services.php` — a different place means one config line moves.
- Ruling: "6 hours after the order" is counted from the row's `created_at` (when Likha got it), not `TIMESTAMP` — a sheet row can carry a `TIMESTAMP` close to 24 h old and would give up at once — cost if wrong: a retry window up to 6 h longer than intended for sheet orders.
- Ruling: a row that fails the go-live, 24-hour, switch or config check gets no state at all; only `skipped:invalid_phone` is written at queue time — a backfill import of old rows then writes nothing to the large table — cost: those rows are not visible on the stats page.
- Ruling: a `TIMESTAMP` that does not parse as `H:i d-m-Y` counts as too old (not sent) — an unknown order time must never call a customer — cost: such orders are not called.
- Ruling: the job re-checks the page switch (`skipped:page_off`), the phone, `CANNOT PROCEED` and the config when it runs; blank config at run time leaves the row `queued` (shown as stuck) — turning a page off should stop calls already queued — cost: one more state name.
- Ruling: `customer_name` empty in both `FULL NAME` and `fb_name` -> `skipped:no_name` (the contract requires it) — cost: no call for nameless orders.
- Ruling: `cod_amount` strips `,`, `₱` and spaces and is sent when it is a number >= 0 with up to 2 decimals; otherwise omitted — sheets write `1,299` — cost: none to the order (the field is optional).
- Ruling: `source` = `ForbeastOrders::site()` when it is `likha` or `incepxion`, else `ForbeastSite::self()` — `external_id` uses the same site name as Forbeast refs, while `source` must be one of the two — cost: none unless `FORBEAST_ORDERS_SITE` is set to something odd.
- Ruling: 404 is retried like 5xx (the TeleSMS endpoint may not be live yet when Likha turns on), other 4xx not in the contract are `failed:<code>` — cost: a wrong URL retries for 6 h then gives up.
- Ruling: the 422 field list is kept in the state itself (`failed:422:customer_phone,ordered_at`, names cleaned, max 8, cut to 191) — only two columns are allowed — cost: none.
- Ruling: Resend skips the go-live and 24-hour checks (a deliberate admin action on one order) and gets a fresh 6-hour window — cost: an admin can trigger a call for an old order on purpose.
- Ruling: the macro import's Google client lines move into `protected function sheets()` unchanged, so its real `handle()` can be tested with a fake sheet — cost: none in behaviour.
- Ruling: `/macro/gsheet/index` will show the two new columns (it prints every attribute of the rows); left as is — it is an admin raw view of the table — cost: two extra columns on that screen.
- Ruling: no index on the new columns; every read filters on the existing `ts_date` index first — an index build on the large table is the slow part of any migration — cost: the stats page scans 14 days of rows (by index range).

## Deferred minors

## Merge danger

## Conflicts with CLAUDE.md

There is no `CLAUDE.md` in the repo root of this worktree.

## Tests

## Open questions

1. Answered by the reviewer: MySQL 8.0 on both sites; keep `ALGORITHM=INSTANT`, no table-copy fallback.
2. **Open (asked the reviewer):** MySQL 8.0 refuses `ADD COLUMN ... ALGORITHM=INSTANT` on a table that has a FULLTEXT index, and `macro_output` gets one on MySQL from `2025_12_16_154659_add_fulltext_gin_indexes_to_macro_output_table.php` (`ft_all_user_input`, never dropped). It is still used: `app/Http/Controllers/Encoder/Tools/AiController.php:199` runs `MATCH(all_user_input) AGAINST (...)`. So unless production lacks that index, the 314 migration will fail with ERROR 1845 at deploy. `migrate` stops there, later migrations don't run, and the feature stays off (`ready()` false). Online rebuild (`INPLACE`) is not a way out either: a table with a FULLTEXT index can't be rebuilt with `LOCK=NONE`, so order inserts would block for the length of the rebuild. Options: (a) keep it as is; the deploy checks `SHOW INDEX FROM macro_output WHERE Index_type='FULLTEXT'` and uses pt-osc/gh-ost or a maintenance window. (b) A small side table `macro_output_telesms` (`macro_output_id` primary key, `state`, `sent_at`, `ts_date`, `created_at`): no DDL on `macro_output` at all, no lock, and `macro_output.updated_at` can't be touched. The spec allows a table "if really needed", and this is the case where it is. (c) Drop the FULLTEXT index: not possible, it is used. Recommendation: (b), about half a day (the service's write/read helpers, the stats query, the migration, the tests' state helper).

## Process suggestions

## Proposed tasks

- Whitelist the columns that `MacroOutputController::updateField` (`:1536-1600`, `field` validated only as `required|string`) and `bulkUpdate` (`:1694-1703`, `update($fields)` straight from the request) may write. Today any column name from the request is written, which now includes the two new columns `telesms_state` and `telesms_sent_at`: a checker user could reset a sent order's state (and a later Resend would call the customer again) or fake a `sent`. Pre-existing; not built in 314.

## Suggested next steps
