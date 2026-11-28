# Result: spec 320 Imported orders wait before they go to TeleSMS; the page-restriction write retries on a deadlock

**Status:** done (pending the reviewer's check; nothing deployed)
**Date:** 2026-11-29
**Branch / PR:** `feat/320-import-send-and-restrict-retry` (cut from c9bd4e69, pushed) and `release/incx-320` (cut from acc530cc, pushed) / PR: not opened (the spec asks for none)

## Summary

**Imports.** A row written by either sheet import is no longer judged at the insert. `ImportLikhaFromGoogleSheet::importRow` and `ImportMacroFromGoogleSheet::handle` now call `TelesmsOrders::queueAfterImport()` instead of `queue()`. The row goes in with the same guards and the same `insertOrIgnore` as 314/319, in state `waiting`. Its only job is the 319 backstop job, delayed by `importWaitSeconds()` (90 s). When that job runs, it calls the same `release()` (one conditional UPDATE `waiting → queued`) and the normal send, which reads the row then. So a phone filled or fixed after the insert is the phone that is posted, and a phone still invalid then gives `skipped:invalid_phone`, as in 314. A re-import of the same row is an update and pushes nothing. The sweep in `telesms:orders-resume` still releases a `waiting` row whose job was lost, 2 minutes past the 300 s backstop.

**Recovery.** `php artisan telesms:orders-recheck-skipped --hours=24 [--apply]` (`TelesmsOrders::recheckSkipped`). It takes `skipped:invalid_phone` rows made within `--hours` and keeps those whose order passes `fresh()` (go-live, 24 h age) and whose page is on. For those whose `OrderPhone::website(PHONE NUMBER)` is valid now, `--apply` makes one conditional UPDATE `skipped:invalid_phone → queued` and dispatches the normal send job. It prints counts only.

**Deadlock.** `PageRestriction::restrict()` now runs its read-decide-write (`mark()`) up to 3 times when the write fails with a concurrency error (`QueryException` with SQLSTATE 40001 or "Deadlock found", Laravel's own `DetectsConcurrencyErrors`). Before each retry, the page's settings cache is cleared and the mark is read again. So the worker that lost the race sees the mark the winner stored and writes nothing. `restricted_by` is written only when it changes. `PageSettings::set` is not changed.

## Progress

- Stage 0 (spec, result template): done, 1028867b.
- Tests (red): done, 9bc020b4. The red lines are under Tests.
- Fix: done, 662faa66.
- Revert-proof: done (S-320.1 red with the two import lines set back to `queue()`, green again after restoring them).
- Stories and result: written. Full suite base vs branch: done, no new failures (counts under Tests).
- Incepxion port: done, `release/incx-320` pushed (counts under "Incepxion port").
- result updated: done

## What changed

- `app/Services/OrderEncode/TelesmsOrders.php`:
  - `importWaitSeconds()`;
  - `queueAfterImport()`;
  - `queueNow()` takes the wait of the release job (default: the backstop);
  - `recheckSkipped()`.
- `app/Jobs/ImportLikhaFromGoogleSheet.php` (L462) and `app/Jobs/ImportMacroFromGoogleSheet.php` (L265): `queue($made)` → `queueAfterImport($made)`.
- `app/Console/Commands/TelesmsOrdersRecheckSkipped.php`: new.
- `config/telesms.php`: `order_feed.import_wait_seconds` (env `TELESMS_ORDER_FEED_IMPORT_WAIT_SECONDS`, default 90).
- `app/Services/Chatbot/PageRestriction.php`: `restrict()` retries; the decision and the write moved into `mark()`.
- No migration, no change to `SendOrderToTelesms`, `PageSettings`, the controller or the schedule.

## Rulings

1. **Import wait: 90 s from the insert**, in one setting (`telesms.order_feed.import_wait_seconds`). The floor is 30 s, so the job never runs at the insert. The ceiling is the 300 s backstop, so the sweep (backstop + 120 s) never runs before the release job. The owner ruled that a minute or two costs nothing (calls are Held). 90 s covers the next pass of an import and a staff fix seen in the production case.
2. **The import's release is the 319 backstop job, not a new job type.** The same `SendOrderToTelesms(..., backstop: true)` with a shorter delay calls the same `release()`. So "exactly once" is still the single conditional UPDATE `waiting → queued`, and the sweep, a re-delivered job and Resend of a stuck row behave as in 319. The retry window is still 6 h from the row's creation.
3. **The phone is judged at send time for import rows too.** `queueNow(afterEncode: true)` already skips the insert-time phone check. `send()` gives `skipped:invalid_phone` when `OrderPhone::website()` is still blank, as before.
4. **The recheck command:**
   - Its window (`--hours`, default 24) is on `macro_output_telesms.created_at`, which is the order row's creation (`state, …` index prefix).
   - `fresh()` and the page switch are checked as the spec says, so an order past `max_age_hours` (24 h from its TIMESTAMP) is not called. A re-queued row gets a new 6 h retry window from now, as Resend does, because its own window from the row may be nearly over.
   - It also counts "not fresh or page off", so the counts add up: found = valid now + still invalid + not fresh or page off.
   - `--apply` without the TeleSMS URL or key exits 1 and changes nothing. Otherwise the row would sit `queued` with no send.
   - A row whose `macro_output` row is gone is not counted and not touched.
5. **Deadlock retry: in `PageRestriction::restrict()`, not in `PageSettings::set`.** That is the narrowest place, and `set()` has many other callers (the settings grid, the page values API, sync, tokens), so they are not changed and need no proof.
   - It makes 3 tries with a 20–80 ms random pause between them.
   - It retries only a `QueryException` that Laravel's `DetectsConcurrencyErrors` calls a concurrency error. A `DeadlockException` is not retried: Laravel throws it only from a nested transaction, which MySQL has already rolled back as a whole. Neither production path (`SendStatus::receive`, `BotcakeOutbox::record`) runs inside a transaction.
   - After the last try, it is reported once, as before.
6. **"Unchanged" means no write at all.** As before, there is no write when a dated mark has the same minute, or when a probe comes while the page is held. Now `restricted_by` is also not written when only the date changes. The re-read after a deadlock makes the losing worker's retry a no-op.

## Tests

**Red, watched before the code** (the 3 new files on c9bd4e69 app code): 22 tests, 10 errors, 9 failures, 3 passing. The 3 that pass on base are guards of unchanged behaviour: S-320.5.1, S-320.5.3, and S-320.4.4 "another error is not retried".
- The errors: `Call to undefined method …TelesmsOrders::importWaitSeconds()` (4), `The command "telesms:orders-recheck-skipped" does not exist.` (6).
- The exact symptom, S-320.1.1 (both imports) and S-320.1.2:
  ```
  -'waiting'
  +'skipped:invalid_phone'
  ```
  The row is skipped at the insert, before the phone is filled.
- S-320.2.2: `-'waiting' +'queued'` (no wait).
- S-320.4.1, the lost mark:
  ```
  -    0 => '2026-12-01 03:10:00',
  -    1 => 'date',
  +    0 => null,
  +    1 => null,
  ```
- S-320.4.2: the deadlock was reported (`Failed asserting that an array is empty`).
- S-320.4.3: an extra `restricted_by` write.
- S-320.4.4: `Failed asserting that 1 is identical to 3` (no retry).

**Revert-proof:** the two import lines were set back to `queue($made)` with the rest of the fix in place. `--filter s_320_1` gave 4 tests and 4 failures (`-'waiting' +'skipped:invalid_phone'` on both S-320.1.1, S-320.1.2, and S-320.1.3 "Failed asserting that false is true": the job is not the delayed release). Restored: green.

**Green on the branch:**
- The 3 new files: 22 passed (165 assertions).
- `--filter Telesms tests/Feature`: 103 passed (869 assertions).
- `tests/Feature/PageSettings`: 164 passed (1294 assertions).
- `--filter "Restriction|2022|restrict" tests/Feature`: 19 passed (74 assertions).
- `ChatbotSequenceEngineTest` + `ImportShadowTest`: 32 passed (144 assertions).

**Test changes to fix the harness, not the rule:**
- In S-320.1.1 Likha, the filled phone is `09171234567`: the Likha import's update path only takes an unspaced `09XXXXXXXXX` from column D.
- The recheck output is compared with `\n` line endings, because Windows prints `\r\n`.
- In the deadlock double, the written key is recorded before the forced error.

**Existing tests changed (the intended new rule):**
- `TelesmsImportsTest::test_s_314_1_4_a_likha_import_that_rereads_an_existing_row_updates_it_and_sends_nothing`: 2 jobs pushed (the delayed release and the one send it released), still exactly one POST.
- `TelesmsAfterEncodeTest` S-319.5.4: only its comment changed (the generic `queue()` keeps its at-once behaviour; the imports no longer call it).

**Full suite, base c9bd4e69 vs branch:**

| Run | Tests | Assertions | Failures | Skipped | Time |
|-----|-------|------------|----------|---------|------|
| Base c9bd4e69 (separate detached worktree, the same vendor; removed after) | 6813 | 110604 | 3 | 15 | 19:23 |
| Branch 662faa66 | 6835 (+22, the 3 new files) | 110769 | 3 | 15 | 19:38 |

The same 3 known failures on both, no new ones:
- `ExampleTest::test_the_application_returns_a_successful_response`
- `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`
- `SharedPagesBasePinTest::test_S_42_4_… with data set "/owner/private"`

## Cases

See `## Slice 320` in `qa/stories.md`. In brief:
- S-320.1.1 (×2), 1.2, 1.3;
- S-320.2.1–2.3;
- S-320.3.1–3.6;
- S-320.4.1 (×2), 4.2, 4.3, 4.4 (×2);
- S-320.5.1–5.3.

That is 22 tests. S-319.5.4 is marked superseded for the sheet imports.

## Merge danger

- **Timing.** Every sheet-import order now reaches TeleSMS about 90 s after its insert, instead of seconds. If the release job is lost, it goes about 7–12 minutes after the insert, through the sweep. A bulk import of N rows pushes N delayed jobs on the `database` queue (`telesms.order_feed.queue`), all due about 90 s later. That is the same count as before, only later.
- **Stats.** An import row with a bad phone is `waiting` for 90 s, then `skipped:invalid_phone`, instead of `skipped:invalid_phone` at once. /order-encode/telesms counts it under "waiting" in that window.
- **Rollback.** Old code does not release a `waiting` import row. Use the 319 runbook: `UPDATE macro_output_telesms SET state='queued', updated_at=NOW() - INTERVAL 8 HOUR WHERE state='waiting'`, then Resend from /order-encode/telesms. A queued `SendOrderToTelesms` payload is the same class and fields as 319, so going forward or back is safe for jobs.
- **Conflicts.** Expect them with any branch that touches:
  - the two import lines (`ImportLikhaFromGoogleSheet` ~L462, `ImportMacroFromGoogleSheet` ~L265);
  - `TelesmsOrders::queueNow`;
  - `PageRestriction::restrict`.

  A new import path that makes a `macro_output` row must call `queueAfterImport()`, or it is judged at the insert again.
- **Recheck window is 24 h from the order's TIMESTAMP.** `fresh()` refuses an order whose TIMESTAMP is more than `max_age_hours` (24) old. The 52 Incepxion orders from the 2026-11-29 02:14 import can only be recovered while their TIMESTAMP is under 24 h old: before about 2026-11-30 02:00 Manila, or earlier for rows with an older TIMESTAMP. After that, the command counts them as "not fresh or page off" and does nothing. The owner keeps that rule (S-320.3), so a late deploy means those orders are not called.
- **Deadlock retry.** A worker can now spend up to about 0.2 s more on a restriction write under contention. It still never throws out of `note()`.

## Set-up after deploy

No migration and no env change (the new setting has a default). On **Incepxion**, after `release/incx-320` is deployed, run from the app directory (the deployer, as the app user):

```
php artisan telesms:orders-recheck-skipped --hours=24
```

Check the counts. "valid now" should be about 52, and found = valid now + still invalid + not fresh or page off. Then:

```
php artisan telesms:orders-recheck-skipped --hours=24 --apply
```

Expect "re-queued" equal to the dry run's "valid now". A second `--apply` should print `re-queued 0`. Then check /order-encode/telesms: the re-queued orders move to sent within a minute (the queue worker must be running). It must run before the orders pass 24 h from their TIMESTAMP (see Merge danger). On Likha, the dry run is optional (no known skipped batch).

## Incepxion port

- Worktree `C:/mira/mira/projects/likha-incx320`, branch `release/incx-320` from acc530cc (Incepxion's live line: 319 on f17d3a93), with vendor copied by robocopy.
- None of the files 320 touches differ between acc530cc and c9bd4e69. That covers TelesmsOrders, both import jobs, PageRestriction, PageSettings, config/telesms.php, the TeleSMS test bases, the controller, SendOrderToTelesms, OrderPhone, OrderIdentity and ImportShadow; only `qa/stories.md` differs. The 4 commits (spec, tests, fix, docs) cherry-picked clean, with no adaptation needed.
- Counts on `release/incx-320`:
  - The 3 new files: 22 passed (165 assertions).
  - `--filter Telesms tests/Feature`: 103 passed (869 assertions).
  - `tests/Feature/PageSettings`: 164 passed (1293 assertions).
  - `--filter "Restriction|2022|restrict" tests/Feature`: 19 passed (74 assertions).
- After deploy, Incepxion runs the recovery command under "Set-up after deploy".
