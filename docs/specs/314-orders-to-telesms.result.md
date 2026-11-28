# Result: spec 314 New orders are sent to TeleSMS

**Status:** done (pending the reviewer's check; nothing deployed)
**Date:** 2026-11-28
**Branch / PR:** `feat/314-orders-to-telesms` (pushed) / PR not opened: `gh` is not installed on this machine and installing it would be a download. Compare link to open it: https://github.com/angelitoforbeast/likha/compare/main...feat/314-orders-to-telesms . Title and body are ready in the shared notes folder as `314-pr-body.md`
**Preview or run link:** none (nothing is deployed in this job; TeleSMS is faked in every test)

## Summary

Every new order is now sent to TeleSMS for the confirmation call. That covers a new `macro_output` row from Upload to macro (`LiveOrder::insertRaw`), Encode order (`LiveOrder::create`), the Likha sheet import and the Macro sheet import (insert branches only). Each send is one `POST <TELESMS_URL>/api/v1/voice-notices/orders` with the contract body, in its own job (`SendOrderToTelesms`, database queue `default`). The job is dispatched after the order's transaction commits, so creating an order never waits on TeleSMS and never fails because of it. Sending is off unless the site has `TELESMS_URL`, `TELESMS_ORDER_FEED_KEY` and a go-live time, and the page has `telesms.order_calls = on`. A row created before the go-live, or with a `TIMESTAMP` more than 24 h old, more than 1 h in the future or unreadable, is never sent. Retries back off 30 s … 30 min until 6 h after the row was created, then `gave_up`. A 401/403 pauses the site; `telesms:orders-resume` probes every 5 minutes and resumes in batches. 413/422 and other refusals are `failed:<code>` (with the 422 field names). The per-page switch is a known column in `/chatblast/page-settings`. `/order-encode/telesms` (CEO only) shows the counts per day and has Resend.

Per amendment 314-1 the send state lives in a new small table `macro_output_telesms` (one row per sent order, primary key `macro_output_id`, no foreign key), not in columns on `macro_output`. Nothing in 314 writes `macro_output`.

## Progress

- Stage 0 (spec and result committed): done, 80a6ba98.
- Stage 0b (plan): done, b335bcd9. The reviewer answered "go": all 14 rulings accepted; production is MySQL 8.0 on both sites; keep `ALGORITHM=INSTANT` with no fallback; A1 one test that `failed()` / `retryUntil` still give `gave_up` after a worker restart mid-backoff; A2 the `updateField`/`bulkUpdate` proposed task names the two columns.
- Stage 1 (config, migration, stories): done, e93f0192. Red: `test_migration_adds_and_drops_the_two_nullable_columns` — `FileNotFoundException` (no migration yet). Green: 2 passed. (That migration was later replaced, see the fix loop.)
- Stage 2 (service, job, Upload to macro path): done, 5d15da13. Red, watched with `TelesmsOrders` not present and the hook not wired: `test_s_314_1_1_an_upload_insert_queues_one_job_after_commit_and_a_2xx_marks_the_row_sent_with_the_time` — "Failed asserting that 0 is identical to 1." (no job pushed); the other 11 — `BindingResolutionException` (no service). Green: 12 passed (79 assertions). Note: the service was drafted before these tests were written; the red was watched before the hook and the service were in the tree.
- Stage 3 (Encode order, both sheet imports, test run, TeleSMS down): done, 211505a6. Red, watched with the three new hook lines removed: `test_s_314_1_1_a_likha_import_insert_sends_the_new_row`, `test_s_314_1_1_a_macro_import_insert_sends_the_new_row`, `test_s_314_1_4_a_likha_import_that_rereads_an_existing_row_updates_it_and_sends_nothing`, `test_s_314_1_4_a_macro_import_that_rereads_an_existing_row_sends_only_the_new_one`, `test_s_314_1_1_an_encode_order_run_sends_the_new_row` — "Failed asserting that 0 is identical to 1." (no job pushed); `test_s_314_1_3_the_macro_import_phone_is_normalised_when_sent_and_the_stored_row_is_not_changed` — `ErrorException` (no POST). Green: 24 passed (163 assertions).
- Stage 4 (retries, pause and probe, refusals): done, 833c6656. Red, watched with `telesms:orders-resume` not present: both `test_s_314_3_2_*` — `CommandNotFoundException: The command "telesms:orders-resume" does not exist.` The retry, backoff, give-up and refusal code came with stage 2, so 3.1 and 3.3 passed on first run, apart from one wrong expected value in the test itself (`<b>x</b>` cleans to `bxb`, not `bx`), which I corrected. A1 (worker restart mid-backoff, real database queue and `queue:work --once`) passed. Green: 16 passed (115 assertions).
- Stage 5 (page setting, admin page): done, c283696e. Red, watched with the stage-5 app changes set aside: `test_s_314_4_1_...` — "Expected response status code [422] but received 200."; `test_s_314_4_2_the_page_shows_...` — "Expected response status code [200] but received 404."; `test_s_314_4_2_resend_...` — "received 404". `PageSettingsGridTest` lists the known columns, so two of its expectations gained `telesms.order_calls` (the known-column list and the column-group map). Green: `tests/Feature/PageSettings` plus `TelesmsPageTest`, 154 passed (1285 assertions).
- Review (fix loop 1 of 2): an independent read-only review of the diff found 2 majors and 7 minors (below, under Tests). Major 1 (the FULLTEXT index makes MySQL refuse the instant `ADD COLUMN`) went to the reviewer as a question, and the answer was amendment 314-1 (side table), saved as `handoff/314-orders-to-telesms/AMENDMENT-1.md`. Major 2 and the minors were fixed in 555fa8f8 or became moot with the side table. Red for the fix-loop tests (written after the code, so watched by reverting each fix line in the tree, then restoring it): `test_s_314_1_1_the_job_is_dispatched_only_after_the_transaction_commits` — "Failed asserting that 1 is identical to 0." (state written inside the order transaction); `test_s_314_2_3_no_go_live_...` — "Failed asserting that 'queued' is null." (future `TIMESTAMP` sent); `test_s_314_3_2_a_long_pause_resumes_in_batches_until_none_is_left` — "Failed asserting that two arrays are identical." (rows left paused); `test_s_314_3_3_...` data set "200 that is not the contract" — "Failed asserting that two strings are identical." (counted as sent). Green: 49 passed (365 assertions) across the five TeleSMS test files.
- Stage 6 (full suite vs base, result, PR): done. Full suite on base and branch, both 3 known failures, no new ones (numbers under Tests). Result, stories and PR.

## Case table

All rows are from the branch's full `composer test` run (php -d memory_limit=4G vendor/bin/phpunit, 555fa8f8); each test is named after its case.

| Case | Test | Result |
|---|---|---|
| S-314.1.1 | `TelesmsOrdersTest::test_s_314_1_1_an_upload_insert_queues_one_job_after_commit_and_a_2xx_marks_the_row_sent_with_the_time`, `::test_s_314_1_1_the_job_is_dispatched_only_after_the_transaction_commits`, `::test_s_314_1_1_an_encode_order_run_sends_the_new_row`, `TelesmsImportsTest::test_s_314_1_1_a_likha_import_insert_sends_the_new_row`, `::test_s_314_1_1_a_macro_import_insert_sends_the_new_row` | pass |
| S-314.1.2 | `TelesmsOrdersTest::test_s_314_1_2_the_body_follows_the_contract`, `::test_s_314_1_2_fb_name_when_full_name_is_empty_a_non_numeric_cod_and_empty_item_are_left_out_and_long_text_is_cut`, `::test_s_314_1_2_the_incepxion_site_sends_its_own_source_and_ref` | pass |
| S-314.1.3 | `TelesmsImportsTest::test_s_314_1_3_the_macro_import_phone_is_normalised_when_sent_and_the_stored_row_is_not_changed` | pass |
| S-314.1.4 | `TelesmsImportsTest::test_s_314_1_4_a_likha_import_that_rereads_an_existing_row_updates_it_and_sends_nothing`, `::test_s_314_1_4_a_macro_import_that_rereads_an_existing_row_sends_only_the_new_one`, `TelesmsOrdersTest::test_s_314_1_4_an_upload_update_or_the_encode_of_an_uploaded_row_is_not_a_new_order_and_sends_nothing_more` | pass |
| S-314.1.5 | `TelesmsOrdersTest::test_s_314_1_5_the_same_row_queued_twice_gives_one_job_and_a_duplicate_answer_counts_as_sent` | pass |
| S-314.2.1 | `TelesmsOrdersTest::test_s_314_2_1_a_page_without_the_setting_or_switched_off_sends_nothing_and_writes_no_state`, `TelesmsImportsTest::test_s_314_2_1_a_page_that_is_off_sends_nothing_from_either_import` | pass |
| S-314.2.2 | `TelesmsOrdersTest::test_s_314_2_2_an_empty_url_or_key_sends_nothing_and_nothing_errors` | pass |
| S-314.2.3 | `TelesmsOrdersTest::test_s_314_2_3_no_go_live_a_row_from_before_the_go_live_or_an_order_older_than_24_hours_is_not_sent`, `::test_s_314_2_3_an_old_order_is_not_sent_from_the_upload_or_the_encode_path`, `TelesmsImportsTest::test_s_314_2_3_an_old_or_pre_go_live_order_is_not_sent_from_either_import` (all four paths) | pass |
| S-314.2.4 | `TelesmsOrdersTest::test_s_314_2_4_a_phone_that_is_not_ten_digits_after_normalising_is_not_sent_and_is_marked` | pass |
| S-314.2.5 | `TelesmsOrdersTest::test_s_314_2_5_cannot_proceed_when_the_job_runs_is_not_sent` | pass |
| S-314.2.6 | `TelesmsOrdersTest::test_s_314_2_6_a_flow_test_run_creates_no_order_and_sends_nothing` | pass |
| S-314.3.1 | `TelesmsFailuresTest::test_s_314_3_1_an_outage_retries_with_backoff_and_lands_later` (408, 429, 500, 503, timeout, 404), `::test_s_314_3_1_the_backoff_grows_to_30_minutes_and_a_send_that_never_lands_gives_up`, `::test_s_314_3_1_a_worker_restart_mid_backoff_keeps_the_retry_window_and_still_gives_up` (A1) | pass |
| S-314.3.2 | `TelesmsFailuresTest::test_s_314_3_2_a_401_pauses_sending_queued_orders_wait_and_a_good_probe_resumes_them`, `::test_s_314_3_2_a_403_pause_that_outlasts_the_retry_window_gives_up_and_none_is_dropped_before`, `::test_s_314_3_2_a_long_pause_resumes_in_batches_until_none_is_left`, `::test_s_314_3_2_a_paused_send_from_days_ago_still_gives_up` | pass |
| S-314.3.3 | `TelesmsFailuresTest::test_s_314_3_3_a_refusal_is_not_retried_and_keeps_the_status_and_field_list` (422 errors, 422 field list, 422 bare, 413, 400, ignored/disabled, unexpected 200) | pass |
| S-314.3.4 | `TelesmsOrdersTest::test_s_314_3_4_telesms_down_or_a_broken_queue_never_slows_or_fails_the_order` | pass |
| S-314.3.5 | `TelesmsOrdersTest::test_s_314_3_5_writing_the_state_never_changes_updated_at` | pass |
| S-314.4.1 | `TelesmsPageTest::test_s_314_4_1_the_grid_sets_telesms_order_calls_on_or_off_per_page_validated_and_logged` | pass |
| S-314.4.2 | `TelesmsPageTest::test_s_314_4_2_the_page_shows_per_day_counts_by_reason_and_the_failed_and_given_up_orders`, `::test_s_314_4_2_resend_queues_a_failed_or_given_up_order_again_and_refuses_one_that_is_not`, `::test_s_314_4_2_a_stuck_queued_order_shows_and_can_be_resent`, `::test_s_314_4_2_only_the_ceo_sees_the_page` | pass |
| migration | `TelesmsMigrationTest::test_migration_creates_and_drops_the_side_table_and_never_touches_macro_output` | pass |

Output lines from the full branch run (`--log-junit`, every TeleSMS test case, 49 of 49 ok):

```
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_1_an_outage_retries_with_backoff_and_lands_later with data set #0  (0.2s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_1_an_outage_retries_with_backoff_and_lands_later with data set #1  (0.11s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_1_an_outage_retries_with_backoff_and_lands_later with data set #2  (0.18s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_1_an_outage_retries_with_backoff_and_lands_later with data set #3  (0.11s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_1_an_outage_retries_with_backoff_and_lands_later with data set "timeout"  (0.22s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_1_an_outage_retries_with_backoff_and_lands_later with data set "404 (endpoint not live yet)"  (0.11s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_1_the_backoff_grows_to_30_minutes_and_a_send_that_never_lands_gives_up  (0.2s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_1_a_worker_restart_mid_backoff_keeps_the_retry_window_and_still_gives_up  (0.12s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_2_a_401_pauses_sending_queued_orders_wait_and_a_good_probe_resumes_them  (0.19s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_2_a_403_pause_that_outlasts_the_retry_window_gives_up_and_none_is_dropped_before  (0.11s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_2_a_long_pause_resumes_in_batches_until_none_is_left  (0.2s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_2_a_paused_send_from_days_ago_still_gives_up  (0.1s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_3_a_refusal_is_not_retried_and_keeps_the_status_and_field_list with data set "422 with Laravel errors"  (0.18s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_3_a_refusal_is_not_retried_and_keeps_the_status_and_field_list with data set "422 with a field list"  (0.11s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_3_a_refusal_is_not_retried_and_keeps_the_status_and_field_list with data set "422 without fields"  (0.2s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_3_a_refusal_is_not_retried_and_keeps_the_status_and_field_list with data set #0  (0.1s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_3_a_refusal_is_not_retried_and_keeps_the_status_and_field_list with data set #1  (0.19s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_3_a_refusal_is_not_retried_and_keeps_the_status_and_field_list with data set "ignored: disabled"  (0.11s)
ok  OrderEncode\TelesmsFailuresTest::test_s_314_3_3_a_refusal_is_not_retried_and_keeps_the_status_and_field_list with data set "200 that is not the contract (e.g. an HTML page at a wrong URL)"  (0.19s)
ok  OrderEncode\TelesmsImportsTest::test_s_314_1_1_a_likha_import_insert_sends_the_new_row  (0.11s)
ok  OrderEncode\TelesmsImportsTest::test_s_314_1_4_a_likha_import_that_rereads_an_existing_row_updates_it_and_sends_nothing  (0.19s)
ok  OrderEncode\TelesmsImportsTest::test_s_314_1_1_a_macro_import_insert_sends_the_new_row  (0.11s)
ok  OrderEncode\TelesmsImportsTest::test_s_314_1_3_the_macro_import_phone_is_normalised_when_sent_and_the_stored_row_is_not_changed  (0.21s)
ok  OrderEncode\TelesmsImportsTest::test_s_314_1_4_a_macro_import_that_rereads_an_existing_row_sends_only_the_new_one  (0.11s)
ok  OrderEncode\TelesmsImportsTest::test_s_314_2_3_an_old_or_pre_go_live_order_is_not_sent_from_either_import  (0.2s)
ok  OrderEncode\TelesmsImportsTest::test_s_314_2_1_a_page_that_is_off_sends_nothing_from_either_import  (0.11s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_1_1_an_upload_insert_queues_one_job_after_commit_and_a_2xx_marks_the_row_sent_with_the_time  (0.19s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_1_1_the_job_is_dispatched_only_after_the_transaction_commits  (0.11s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_1_2_the_body_follows_the_contract  (0.18s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_1_2_fb_name_when_full_name_is_empty_a_non_numeric_cod_and_empty_item_are_left_out_and_long_text_is_cut  (0.11s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_1_2_the_incepxion_site_sends_its_own_source_and_ref  (0.19s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_1_5_the_same_row_queued_twice_gives_one_job_and_a_duplicate_answer_counts_as_sent  (0.1s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_2_1_a_page_without_the_setting_or_switched_off_sends_nothing_and_writes_no_state  (0.19s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_2_2_an_empty_url_or_key_sends_nothing_and_nothing_errors  (0.11s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_2_3_no_go_live_a_row_from_before_the_go_live_or_an_order_older_than_24_hours_is_not_sent  (0.19s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_2_4_a_phone_that_is_not_ten_digits_after_normalising_is_not_sent_and_is_marked  (0.1s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_2_5_cannot_proceed_when_the_job_runs_is_not_sent  (0.19s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_3_5_writing_the_state_never_changes_updated_at  (0.11s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_1_1_an_encode_order_run_sends_the_new_row  (0.21s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_1_4_an_upload_update_or_the_encode_of_an_uploaded_row_is_not_a_new_order_and_sends_nothing_more  (0.11s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_2_3_an_old_order_is_not_sent_from_the_upload_or_the_encode_path  (0.21s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_2_6_a_flow_test_run_creates_no_order_and_sends_nothing  (0.1s)
ok  OrderEncode\TelesmsOrdersTest::test_s_314_3_4_telesms_down_or_a_broken_queue_never_slows_or_fails_the_order  (0.2s)
ok  OrderEncode\TelesmsPageTest::test_s_314_4_1_the_grid_sets_telesms_order_calls_on_or_off_per_page_validated_and_logged  (0.22s)
ok  OrderEncode\TelesmsPageTest::test_s_314_4_2_the_page_shows_per_day_counts_by_reason_and_the_failed_and_given_up_orders  (0.11s)
ok  OrderEncode\TelesmsPageTest::test_s_314_4_2_resend_queues_a_failed_or_given_up_order_again_and_refuses_one_that_is_not  (0.19s)
ok  OrderEncode\TelesmsPageTest::test_s_314_4_2_a_stuck_queued_order_shows_and_can_be_resent  (0.12s)
ok  OrderEncode\TelesmsPageTest::test_s_314_4_2_only_the_ceo_sees_the_page  (0.2s)
ok  Telesms\TelesmsMigrationTest::test_migration_creates_and_drops_the_side_table_and_never_touches_macro_output  (0.04s)
```

## Story changes

In `qa/stories.md`, slice 314, under amendment 314-1:
- S-314.1.1: "on 2xx the row's state becomes `sent`" now reads "on 202 `accepted` or 200 `duplicate` the send state becomes `sent`". The contract lists those two answers as sent; any other 2xx is `failed:<code>_unexpected` (review finding 5).
- S-314.2.1: "no state written" means no `macro_output_telesms` row.
- S-314.3.5: the state lives in `macro_output_telesms`, and `macro_output` is never written, so its `updated_at` never changes.
- S-314.3.1: the A1 worker-restart condition is added to the text.
The test column of the slice is filled in, and "Last run" is set to the date of the final suite run.

## Done-when checklist

- [x] Cases S-314.1.1–S-314.4.2 pass, each with a test named after it: see the Case table.
- [x] A red line for every feat/fix slice, watched before the code: see Progress (stages 1–5 and the fix loop; how each red was watched is stated, including where code was drafted before its tests).
- [x] `composer test` adds no new failures compared with origin/main: base 90250bd9 (origin/main, separate worktree `../likha-wt314-base` with a copied vendor): 6644 tests, 0 errors, 3 failures, 15 skipped. Branch at 555fa8f8 (code and tests as pushed; only docs change after): 6693 tests, 0 errors, 3 failures, 15 skipped. +49 tests are the new TeleSMS files. No new failures. The 3 failures are the same on both runs and match the known three spec 313 listed: `ExampleTest::test_the_application_returns_a_successful_response`, `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`, `SharedPagesBasePinTest::test_S_42_4_..._render_byte_for_byte_as_at_the_base` (/owner/private). Command, both trees: `php artisan config:clear` then `php -d memory_limit=4G vendor/bin/phpunit --log-junit <file>` (as spec 313 did). Plain `composer test` stopped first at composer's 300-second script limit, and with `--timeout=0` at the 1 GB memory limit (`Allowed memory size of 1073741824 bytes exhausted`, in `LocationList.php:83`) on base and branch alike.
- [x] The migration runs up and down: `TelesmsMigrationTest` (create, second run no-op, rollback drop, `macro_output` columns unchanged). Lock behaviour: per amendment 314-1 there is no DDL on `macro_output`. `CREATE TABLE macro_output_telesms` on an empty new table takes only its own metadata lock, so the large table is never locked or copied.
- [x] `qa/stories.md` has slice 314 with "Last run" filled.
- [x] This result has the set-up steps for each site (How to run).

## How to run

Tests: the full suite as `php artisan config:clear` then `php -d memory_limit=4G vendor/bin/phpunit` (`composer test` stops on this suite at composer's 300-second limit or, without it, at 1 GB of memory), or the TeleSMS files only: `php artisan test tests/Feature/OrderEncode/TelesmsOrdersTest.php tests/Feature/OrderEncode/TelesmsImportsTest.php tests/Feature/OrderEncode/TelesmsFailuresTest.php tests/Feature/OrderEncode/TelesmsPageTest.php tests/Feature/Telesms/TelesmsMigrationTest.php`. TeleSMS is always `Http::fake`d; `phpunit.xml` blanks `TELESMS_URL`, `TELESMS_ORDER_FEED_KEY` and `TELESMS_ORDER_FEED_SINCE`.

Set-up on each site (`likha`, then `incepxion`; same code, same values, each with its own key). Nothing calls TeleSMS until steps 2 to 4 are all done:

1. Deploy, then `php artisan migrate`. It creates `macro_output_telesms` and touches no existing table. Workers: the sends run on the database queue `default`, which the Forbeast order sends already use, and `telesms:orders-resume` runs from the scheduler every 5 minutes.
2. Env (never in the database, never logged): `TELESMS_URL=<TeleSMS base URL>` (the code adds `/api/v1/voice-notices/orders`) and `TELESMS_ORDER_FEED_KEY=<this site's key from TeleSMS>`. Then `php artisan config:cache`.
3. Go-live: `TELESMS_ORDER_FEED_SINCE=<ISO 8601, e.g. 2026-12-01T09:00:00+08:00>`. Rows created before it are never sent; empty = off. Optional, with defaults: `TELESMS_ORDER_FEED_MAX_AGE_HOURS=24`, `TELESMS_ORDER_FEED_RETRY_HOURS=6`, `TELESMS_ORDER_FEED_PAUSE_MINUTES=15`, `TELESMS_ORDER_FEED_RESUME_BATCH=500`, `TELESMS_ORDER_FEED_QUEUE=default`. Then `php artisan config:cache` and `php artisan queue:restart`.
4. Turn a page on: in `/chatblast/page-settings`, find the page's row and the line "TeleSMS order calls" in its Botcake cell, and type `on` (or `off`). Absent = off. The cell's history shows who changed it and when.
5. See the sends at `/order-encode/telesms` (CEO only; also linked from `/order-encode/forbeast`). It shows per order day: sent, skipped by reason, failed by HTTP code, gave up, and queued or paused now. Below that it lists failed, given-up and stuck orders, each with Resend.

## Rulings
(Ruling: <decision> — <why> — <cost if wrong>)

Accepted with the plan, still in force:
- Ruling: the go-live is `telesms.order_feed.since` (new `config/telesms.php`, env `TELESMS_ORDER_FEED_SINCE`), compared with the order row's `created_at`; URL and key are in `config/services.php` (`services.telesms.url`, `services.telesms.order_feed_key`) — the spec names that key and puts only the secrets in `services.php` — a different place means one config line moves.
- Ruling: "6 hours after the order" counts from the row's `created_at` (when Likha got it), not `TIMESTAMP` — a sheet row can carry a `TIMESTAMP` close to 24 h old and would give up at once — cost: a retry window up to 6 h longer than intended for sheet orders.
- Ruling: a row that fails the go-live, 24-hour, switch or config check gets no state at all; only `skipped:invalid_phone` is written at queue time — a backfill import of old rows then writes nothing — cost: those rows are not counted on the stats page.
- Ruling: a `TIMESTAMP` that does not parse as `H:i d-m-Y` counts as too old (not sent) — an unknown order time must never call a customer — cost: such orders are not called.
- Ruling: the job re-checks the page switch (`skipped:page_off`), the phone, `CANNOT PROCEED` and the config when it runs; blank config at run time leaves the send `queued` (shown as stuck) — turning a page off should stop calls already queued — cost: one more state name.
- Ruling: `customer_name` empty in both `FULL NAME` and `fb_name` -> `skipped:no_name` (the contract requires it) — cost: no call for nameless orders.
- Ruling: `cod_amount` strips `,`, `₱` and spaces and is sent when it is a number >= 0 with up to 2 decimals; otherwise omitted — sheets write `1,299` — cost: none to the order (the field is optional).
- Ruling: `source` = `ForbeastOrders::site()` when it is `likha` or `incepxion`, else `ForbeastSite::self()` — `external_id` uses the Forbeast ref's site name, while `source` must be one of the two — cost: none unless `FORBEAST_ORDERS_SITE` is set to something odd.
- Ruling: 404 is retried like 5xx (the TeleSMS endpoint may not be live yet when Likha turns on); other 4xx not in the contract are `failed:<code>` — cost: a wrong URL retries for 6 h, then gives up.
- Ruling: the 422 field list is kept in the state itself (`failed:422:customer_phone,ordered_at`, names cleaned to `[a-z0-9_.]`, max 8, cut to 191) — one state column — cost: none.
- Ruling: Resend skips the go-live and 24-hour checks (a deliberate admin action on one order) and gets a fresh 6-hour window — cost: an admin can trigger a call for an old order on purpose.
- Ruling: the macro import's Google client lines moved into `protected function sheets()` unchanged, so its real `handle()` runs in tests with a fake sheet — cost: none in behaviour.

Removed by amendment 314-1:
- The `ALGORITHM=INSTANT` migration and its lock rulings are gone, because there is no DDL on `macro_output`.
- The "no index on the new columns, reads filter on `ts_date` first" ruling is replaced: the side table has its own indexes (`ts_date, state` and `state, updated_at`).
- The `/macro/gsheet/index` extra-columns ruling no longer applies, because `macro_output` gets no new columns.

New in the fix loop:
- Ruling: `macro_output_telesms.created_at` is a copy of the order row's `created_at` (the 6-hour window and the paused give-up read it), `ts_date` is the day of the order's `TIMESTAMP` (the same rule as the `ts_date` trigger on `macro_output`, which the in-memory model doesn't see), and `updated_at` is the last state change — one row holds what the stats page, the retry window and "stuck" need, without reading `macro_output` — cost: none.
- Ruling: stuck = `queued` with no state change for retry hours + 1 (7 h), measured from `updated_at`, not from the order's creation — a just-resent order would otherwise show as stuck at once and a second click would start a parallel job (review finding 6) — cost: none.
- Ruling: only `accepted` and `duplicate` count as sent; any other 2xx is `failed:<code>_unexpected` (visible, resendable, no retry) — a wrong URL that answers 200 with a page would otherwise mark every order sent with no call (review finding 5) — cost: if TeleSMS adds a new success status, those sends show as failed until the code knows it.
- Ruling: a `TIMESTAMP` more than 1 h in the future is not sent, like an old one — a year or day typo in a sheet hides when the order really was (review finding 9) — cost: a sheet with a wrong clock ahead by over an hour gets no calls.
- Ruling: all of `queue()` (settings read, insert, dispatch) runs after the order's commit (`DB::afterCommit`; immediate when there is no transaction) — the order transaction is never lengthened or put at risk (review finding 7) — cost: none.
- Ruling: after a pause, each accepted send resumes the next batch of paused sends (`resume_batch`, 500), and the "has paused" marker is cleared only when none is left; paused sends past 6 h become `gave_up` with no day window (review findings 3 and 4) — cost: none.
- Ruling: a send whose order row is gone when the job runs is `failed:row_gone` (visible) rather than silently skipped — cost: none.

## Deferred minors

None from the review. Findings 1 and 8 (migration) were resolved by amendment 314-1. Finding 2 (an unindexed scan of `macro_output`) is moot, since every TeleSMS read is on the small side table and `macro_output` is read by primary key only. Findings 3–7 and 9 are fixed (Rulings, fix loop). The review's prod check "no `ON UPDATE CURRENT_TIMESTAMP` on `macro_output.updated_at`" no longer matters, because 314 never writes `macro_output`.

## Merge danger

- **Door type:** two-way. One additive migration (new table, `down()` drops it). New code paths are off unless the site's env has the URL, key and go-live time and a page is `on`.
- **Blast radius:** the four order-create paths each gain one line, `app(TelesmsOrders::class)->queue($row)`. It defers all its work to after the commit and catches every error (`report()` only). Worst realistic case once turned on: wrong env values. Either nothing is sent (visible as stuck, or `failed:<code>` on `/order-encode/telesms`), or a wrong go-live time sends orders from the last 24 h at most. The 24-hour check and the `created_at >= go-live` check bound that on every path; both are tested at every path. The Macro import's Google client moved into `sheets()`, same calls, same order. The page-settings grid gains one known column, `telesms.order_calls`.
- **Readers of `macro_output`:** unchanged; see the plan's reader check. No new columns, and no writes.
- **Revert:** first, an empty `TELESMS_ORDER_FEED_SINCE` (or `TELESMS_URL`) plus `config:cache` stops all sends at once without a deploy. Full revert: revert the merge commit, and `php artisan migrate:rollback` drops `macro_output_telesms` (only TeleSMS send history is lost).
- **Both sites:** same code. Each site needs its own `TELESMS_ORDER_FEED_KEY`; the Incepxion release branch is the reviewer's.

## Conflicts with CLAUDE.md

There is no `CLAUDE.md` in the repo root of this worktree.

## Tests

- New: `tests/Feature/OrderEncode/TelesmsTestCase.php` (base), `TelesmsOrdersTest.php`, `TelesmsImportsTest.php`, `TelesmsFailuresTest.php`, `TelesmsPageTest.php`, `tests/Feature/Telesms/TelesmsMigrationTest.php`: 49 tests, 365 assertions.
- Changed: `tests/Feature/PageSettings/PageSettingsGridTest.php`, where the known-column list and the column-group map gained `telesms.order_calls`.
- The `.env` warning (`file_get_contents(...\.env): Failed to open stream`) shows on every test in this worktree, base included. The worktree has no `.env` on purpose; it is a warning, not a failure.
- Review findings (independent read-only review of the diff, fix loop 1):
  1. major: the FULLTEXT index makes MySQL 8.0 refuse `ADD COLUMN ... ALGORITHM=INSTANT` → amendment 314-1, side table.
  2. major: probe, resume and list queries could walk `macro_output` by primary key → moot, all reads are on the side table.
  3. minor: resume did one batch of 500 and cleared the marker → batches until empty.
  4. minor: paused rows outside a 2-day window never gave up → no window.
  5. minor: any 2xx counted as sent → only accepted/duplicate.
  6. minor: stuck was measured from creation, so a just-resent order showed as stuck → measured from the last state change.
  7. minor: state written inside the order transaction → after commit.
  8. minor: migration details (instant drop needs MySQL 8.0.29+, pgsql `lock_timeout` reset, half-added columns) → moot, migration replaced.
  9. minor: future `TIMESTAMP` sent → not sent past 1 h ahead.
- Full suite, base vs branch: base 90250bd9 (origin/main, separate worktree `../likha-wt314-base` with a copied vendor): 6644 tests, 0 errors, 3 failures, 15 skipped. Branch at 555fa8f8 (code and tests as pushed; only docs change after): 6693 tests, 0 errors, 3 failures, 15 skipped. +49 tests are the new TeleSMS files. No new failures. The 3 failures are the same on both runs and match the known three spec 313 listed: `ExampleTest::test_the_application_returns_a_successful_response`, `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`, `SharedPagesBasePinTest::test_S_42_4_..._render_byte_for_byte_as_at_the_base` (/owner/private). Command, both trees: `php artisan config:clear` then `php -d memory_limit=4G vendor/bin/phpunit --log-junit <file>` (as spec 313 did). Plain `composer test` stopped first at composer's 300-second script limit, and with `--timeout=0` at the 1 GB memory limit (`Allowed memory size of 1073741824 bytes exhausted`, in `LocationList.php:83`) on base and branch alike.

## Open questions

1. Answered by the reviewer: MySQL 8.0 on both sites.
2. Answered by the reviewer with amendment 314-1: the FULLTEXT index (`ft_all_user_input`, still used by `AiController.php:199`) makes the instant `ADD COLUMN` impossible, so the state lives in `macro_output_telesms`.

None open.

## Process suggestions

- `composer test` can't run the full suite here: it stops at composer's 300-second `process-timeout`, and with `--timeout=0` at 1 GB of memory (`LocationList.php:83`), on base and branch alike. Spec 313 used `php -d memory_limit=4G vendor/bin/phpunit` too. Putting that in the `test` script (or `process-timeout: 0` and a higher `memory_limit` there) would make the spec's "run with `composer test`" line true and save the next worker two failed runs.

## Proposed tasks

- Whitelist the columns that `MacroOutputController::updateField` (`:1536-1600`, `field` validated only as `required|string`) and `bulkUpdate` (`:1694-1703`, `update($fields)` straight from the request) may write. Today any `macro_output` column name in the request is written. A2 asked that this task name the two new columns `telesms_state` and `telesms_sent_at`. After amendment 314-1 those columns don't exist: the send state is in `macro_output_telesms`, which these endpoints can't reach, so 314 adds no new exposure. The gap stays a pre-existing risk for every other column (e.g. `STATUS`, `PHONE NUMBER`). Not built in 314.

## Suggested next steps

- The reviewer's deploy on each site, then the set-up steps above, starting with one page `on` and watching `/order-encode/telesms` for a day before turning on more.
- Once the TeleSMS endpoint is live, send one real order to it from a test page and check the call, then set the go-live time.
