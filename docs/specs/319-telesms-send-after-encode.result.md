# Result: spec 319 Send the order to TeleSMS after the encode result, not at row creation

**Status:** done (pending the reviewer's check; nothing deployed)
**Date:** 2026-11-29
**Branch / PR:** `feat/319-telesms-send-after-encode` (cut from 15236184, pushed) / PR: not opened (the spec asks for none)
**Preview or run link:** none (nothing is deployed; TeleSMS is faked in every test)

## Summary

An order made by the encode flow is no longer posted when its `macro_output` row is made. Its `macro_output_telesms` row is now `waiting` (same guards and the same `insertOrIgnore` on the primary key as 314). It is released to the send job only when the encode result is final: when the encode is done and Astra does not run (PROCEED, or Astra off), or when Astra is done. A backstop job, 300 s after the row, releases it if no result ever comes. The 5-minute `telesms:orders-resume` also releases any `waiting` row 2 minutes past the backstop, in case the backstop job itself was lost. The release is one conditional UPDATE `waiting → queued`. Only its winner dispatches a send job, so the result hook, the backstop, the sweep, a second hook and Resend can never start a second send chain. The body is read when the job runs, as in 314, so it carries the row as the encode and Astra left it.

**Where the 75% came from.** The spec points at `LiveOrder.php` ~L59 and ~L266. ~L266 is `insertRaw`, the "Upload to macro" **Insert**, not an update path. That row has no PROVINCE, CITY, BARANGAY or ADDRESS at all: the flow's later "Encode order" step writes them (`Runner::uploaded` → `LiveOrder::encodeRow`, then `RunEncodeAstra` → `FlowEncode::afterAstra`). ~L59 is `LiveOrder::create`, the older Encode order run. Its row already has the encode's place, but Astra on the spot (`RunSpotAstra`) can still change it. The two merge paths (`Upload` Update → `appendRaw`, `Runner::live` linked → `update`) never queued anything. With this change, the open row they merge into stays `waiting` until an encode of that row is final (S-319.4).

**The "result final" points.** Each path has a single one, and it is already marked in code by spec 315's `EncodeWait::wake` (and `RunSpotAstra::finish` for the older run). `TelesmsOrders::encoded($o)` is called at:
- the end of `Runner::uploaded`;
- the end of `Runner::live`;
- `FlowEncode::afterAstra` (success, failure, busy, skipped and "not queued" all land there);
- `RunSpotAstra::finish`.

It releases the row unless `OrderVars::state` says the encode or Astra is still queued or running, or Astra on the spot is still queued. It never throws into the encode.

## Progress

- Stage 0 (spec, result template, plan): done, 141d0b15.
- Tests (red): done, 5929b1ec. The red lines are under Tests.
- Fix: done, 704f1f82.
- Revert-proof: done (S-319.1 red with the fix reverted, green again after restoring it).
- Stories and result: written, bc83c5ae. Full suite base vs branch: done, no new failures (counts under Tests). result updated: done.

## What changed

- `app/Services/OrderEncode/TelesmsOrders.php`:
  - New state `WAITING = 'waiting'`.
  - `queueAfterEncode()` (the `queue()` guards, state `waiting`; the only job is the delayed backstop; the phone is judged at send time).
  - `release()` (conditional `waiting → queued`, then the send job; the retry window is still 6 h from the row's creation).
  - `encoded()` (the result hook) and `backstopSeconds()`.
  - `probe()` also sweeps late `waiting` rows (`released` count).
  - `problems()` and `redispatch()` treat a `waiting` row like a `queued` one for "stuck" (hours, far past the backstop), and Resend of a stuck waiting row releases it.
  - `dispatch()` can push the delayed backstop.
- `app/Jobs/SendOrderToTelesms.php`: a `backstop` flag (4th constructor argument, default false). A backstop job only calls `release()`, and its `failed()` does nothing, because the send chain it released owns the `gave_up`.
- `app/Services/OrderEncode/LiveOrder.php`: `create()` and `insertRaw()` call `queueAfterEncode()`.
- `Runner.php` (2 calls), `FlowEncode.php` (1), `app/Jobs/RunSpotAstra.php` (1): the hook.
- `app/Http/Controllers/OrderEncodeTelesmsController.php`: `waiting` counts under "waiting", and a stuck `waiting` row can be resent.
- `app/Console/Commands/TelesmsOrdersResume.php`: prints the released count.
- `config/telesms.php`: `order_feed.backstop_seconds` (env `TELESMS_ORDER_FEED_BACKSTOP_SECONDS`, default 300, floor 30).
- No migration: `state` is a free `string(191)`.

## Rulings

1. **Backstop delay: 300 s from the row's creation**, in one setting (`telesms.order_feed.backstop_seconds`). The encode and Astra usually finish within a minute (the production evidence shows 1–36 s), and calls are Held on TeleSMS, so 5 minutes costs nothing and leaves room for a slow Astra (up to 120 s HTTP plus the queue).
2. **Sweep grace: 120 s after the backstop**, in `telesms:orders-resume` (every 5 minutes). So a lost backstop job still goes out within about 7–12 minutes of the row, and a live backstop job always runs first.
3. **An encode failure (`Runner::fail`) does not release.** The flow may queue the row again (a stale or failed state lets `FlowEncode::start` re-encode it), so the backstop sends it.
4. **The phone of a waiting row is judged at send time, not at insert.** The Encode order step can correct an invalid flow phone from the chat (S-319.5.3). A phone that is still invalid is `skipped:invalid_phone` when the job runs, as in 314. Before this change, an Upload row with an invalid flow phone was marked `skipped:invalid_phone` at once and never sent, even when the encode fixed the phone.
5. **Exactly once means one send chain.** A send that TeleSMS did not answer (timeout, 5xx) is still retried by its own job, as in 314. That retry is the only resend; the backstop and the sweep never add a second chain (S-319.3.3).
6. **Only the two encode-flow paths wait.** The sheet imports and any other `queue()` caller are unchanged (sent at once).
7. **Stuck stays hours, not minutes.** A `waiting` row shows as stuck only past the same time as `queued` (retry hours + 1, so 7 h). Before that it is counted under "waiting" and never listed as a problem.

## Tests

**Red, watched before the code** (`TelesmsAfterEncodeTest`, 21 tests, on 15236184 app code with only the test files added): 12 errors and 6 failures.
- The errors: `Call to undefined method …TelesmsOrders::backstopSeconds()` / `::release()`, `Undefined constant …TelesmsOrders::WAITING`, `Undefined property: App\Jobs\SendOrderToTelesms::$backstop`.
- The failures, all "Failed asserting that two arrays are identical": S-319.1 (3), S-319.2 Astra lost, and S-319.4 (2). On base, the upload's job is due at once, so the POST goes before the encode.
- The exact symptom line, S-319.1.1:
  ```
  -    'customer_phone' => '9171234567',
  +    'customer_phone' => '9181112222',
  -    'province' => 'METRO-MANILA',
  -    'city' => 'QUEZON-CITY',
  -    'barangay' => 'BUNGAD',
  -    'address' => 'Blk 5 Lot 3',
  ```
  The body went out with the upload's phone and no place fields.

**Revert-proof:** `LiveOrder.php` was set back to 15236184 (the fix's two `queueAfterEncode` calls back to `queue`), with the rest of the fix in place. `--filter s_319_1` gave 4 tests and 3 failures, with the same missing `province` / `city` / `barangay` / `address` lines for S-319.1.1, and S-319.1.2 / S-319.1.3 posted before Astra. Restored: 21 passed (131 assertions). S-319.1.4 (an Encode order run that proceeds) is green on both, as expected: that row already has its place and no Astra runs.

**Green:**
- `TelesmsAfterEncodeTest` 21 passed (131 assertions).
- `--filter Telesms tests/Feature` 87 passed (723 assertions).
- `tests/Feature/OrderEncode` 1305 passed (4207 assertions).

**Existing tests changed (the intended new rule, not a regression):**
- `TelesmsTestCase::sendJobs()` loops until no new job appears, because a backstop job pushes the send job. `gpt()` puts the fake TeleSMS back after it swaps the HTTP factory.
- `TelesmsOrdersTest::test_s_314_1_1_an_upload_insert_queues_one_job_after_commit_…`: the state after the upload is `waiting` (was `queued`), and the one job is the delayed backstop.
- `TelesmsOrdersTest::test_s_314_1_1_an_encode_order_run_sends_the_new_row` and `…test_s_314_1_4_an_upload_update_or_the_encode_of_an_uploaded_row_…`: 2 jobs pushed (the backstop and the one send it or the hook released), still exactly one POST.
- `TelesmsOrdersTest::test_s_316_3_3_an_upload_to_macro_row_has_no_place_fields_yet_…` is unchanged and still green. It is now the backstop's body for an upload that is never encoded.

**Full suite, base 15236184 vs branch:** see below.

| Run | Tests | Assertions | Failures | Skipped | Time |
|-----|-------|------------|----------|---------|------|
| Base 15236184 (separate worktree, the same vendor) | 6785 | 110416 | 3 | 15 | 23:13 |
| Branch 704f1f82 | 6806 (+21, the new `TelesmsAfterEncodeTest`) | 110549 | 3 | 15 | 23:13 |

The same 3 known failures on both, no new ones:
- `ExampleTest::test_the_application_returns_a_successful_response`
- `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`
- `SharedPagesBasePinTest::test_S_42_4_… with data set "/owner/private"`

## Merge danger

- **Rollback strands `waiting` rows.** Old code does not know `waiting`. Its send skips the row as "not queued", and its stuck view only looks at `queued`. If this is rolled back after it ran, release them by hand once: `UPDATE macro_output_telesms SET state='queued', updated_at=NOW() - INTERVAL 8 HOUR WHERE state='waiting'`, then Resend them from /order-encode/telesms (they show as stuck). Going forward is safe: an old queued `SendOrderToTelesms` payload has no `backstop` and reads as `false` (`RestoresMissingDefaults`).
- **Conflicts.** Expect them with any branch that touches:
  - `TelesmsOrders::queueNow` / `dispatch` / `probe` / `problems` / `redispatch`;
  - the two `queue($row)` lines in `LiveOrder` (create, insertRaw);
  - the ends of `Runner::live` / `Runner::uploaded`;
  - `FlowEncode::afterAstra` or `RunSpotAstra::finish`;
  - `TelesmsTestCase::sendJobs`.

  A branch that adds a new encode-flow path that makes a row must call `queueAfterEncode()` and `encoded()`, or its orders go at the backstop.
- **Timing.** Every encode-flow order now reaches TeleSMS seconds to 5 minutes later than before (about 7–12 minutes if the backstop job is lost). The owner ruled this costs nothing (calls are Held).
- **Worker and scheduler.** The backstop is a delayed job on the `database` queue (`telesms.order_feed.queue`). A worker that skips delayed jobs, or a stopped scheduler, only delays orders that never get a result. The result hook does not depend on either.
- **Stats.** An Upload row with an invalid flow phone is now `waiting` until its result or the backstop, instead of `skipped:invalid_phone` at once (ruling 4).
- No migration, no env change needed (the new setting has a default).

## Incepxion port

**Branch:** `release/incx-319` at Incepxion's live main f17d3a93 (314 and 316 on an older base, without 312 and 315), pushed. Nothing deployed.

**How:** `git cherry-pick 141d0b15^..944ef93f` (5 commits). Two files conflicted, and only at the hook lines: `app/Services/OrderEncode/FlowEncode.php` (`afterAstra`) and `app/Services/OrderEncode/Runner.php` (`uploaded`). In both, 319's line sits next to spec 315's `EncodeWait::wake`, which Incepxion does not have. The resolution keeps Incepxion's code as it is and adds only the `encoded()` line. `EncodeWait` is not brought in, and nothing from 312 or 315 is.

**Where the encode result becomes final on Incepxion:** the same four points as on Likha. The methods are the same; Incepxion only lacks the 315 wake calls.
- `Runner::live`, after `AddressQuestion::afterEncode` (merged cleanly).
- `Runner::uploaded`, after `FlowEncode::afterEncode`.
- `FlowEncode::afterAstra`, which `astraStep`, `RunEncodeAstra::failed` and the "not queued" path all land in.
- `RunSpotAstra::finish` (merged cleanly).

`OrderVars::state`, which `encoded()` reads, is the same on Incepxion: `astra_queued` without an Astra result means running.

**Tests on release/incx-319:** the test files applied unchanged. No 315 helper was needed and no test setup was adapted.
- `TelesmsAfterEncodeTest`: 21 passed (131 assertions).
- `--filter Telesms tests/Feature`: 87 passed (723 assertions).
- `tests/Feature/OrderEncode`: 1241 passed (3961 assertions).
- **Revert check:** `LiveOrder.php` set back to f17d3a93 gave `--filter s_319_1` 4 tests with 3 failures, the same as on Likha (S-319.1.1 missing `province` and the rest of the place fields; S-319.1.2 and S-319.1.3 posted before Astra). Restored, all pass.

The full suite was not run on this branch (not asked).

**Merge danger (Incepxion):**
- The same as above.
- If 315 is later merged into Incepxion, its `EncodeWait::wake` lines in `Runner::uploaded` and `FlowEncode::afterAstra` go next to the `encoded()` lines. Keep both.

result updated: incx port
