# Spec 320: imported orders wait before they go to TeleSMS; the page-restriction write retries on a deadlock

**Project:** Likha (also Incepxion, same code).
**Shape:** bug, cause confirmed · **Weight:** bounded · **Risk:** medium.

Save this text as `docs/specs/320-import-send-and-restrict-retry.md` in your first commit, with `docs/specs/320-import-send-and-restrict-retry.result.md` beside it. For the result's sections, follow the 319 result's shape: Progress, Rulings, Tests with the red lines, Cases, Merge danger, Set-up after deploy.

## Background
Likha and Incepxion share one Laravel codebase. Each order is posted to TeleSMS for a confirmation call by `app/Services/OrderEncode/TelesmsOrders.php`, which keeps its state in `macro_output_telesms`. Spec 319 (live) makes encode-flow rows 'waiting' until the encode or Astra result is in, with a 5-minute backstop. See `docs/specs/319-telesms-send-after-encode.md` and its result for the design: `queueAfterEncode`, `release`, `encoded`, `backstopSeconds`, and the sweep in `probe()`.

The two Google Sheet import jobs, `app/Jobs/ImportLikhaFromGoogleSheet.php` (~L462) and `app/Jobs/ImportMacroFromGoogleSheet.php` (~L265), still call `queue($row)` right after the insert, which judges the phone at insert time. On Incepxion at 2026-11-29 02:14 Manila, a bulk import created 54 rows that were marked `skipped:invalid_phone` at once. 52 of them have a valid `OrderPhone::website(PHONE NUMBER)` now: the phone was filled or fixed after the insert, so those customers got no call.

Separately, Incepxion logs `SQLSTATE[40001] 1213 Deadlock` 3–15 times an hour since 2026-11-28 21:00, all from `HandleGatewayEvent:122` → `SendStatus:47` → `PageRestriction:81/104` (`restrict()`) → `PageSettings::set` (L167, `lockForUpdate` on page_settings by `LOWER(TRIM(page_name))`). Two workers record the same restriction at the same time, and the mark is lost.

## Stories (add `## Slice 320` to `qa/stories.md`)
- **S-320.1 (P1).** An order row written by either sheet import job gets the 319 treatment. It is 'waiting', released a short time after the insert (one constant or setting, about 60–120 s; record the ruling), and its phone is judged at send time.
  - Case: a row inserted with a blank or invalid phone that is fixed before the release is posted with the fixed phone.
  - Case: a phone still invalid at send time gives `skipped:invalid_phone`.
- **S-320.2.** Exactly once. Nothing is posted twice, whatever combination fires: the delayed release, the backstop, the sweep (`telesms:orders-resume`), retries, or a re-import of the same row.
- **S-320.3.** A command `php artisan telesms:orders-recheck-skipped --hours=24`.
  - It is a dry run by default and acts only with `--apply`.
  - It takes `skipped:invalid_phone` rows whose order is still fresh (the existing `fresh()` rules, go-live, page switch on) and whose phone is valid now, moves them back to queued, and dispatches the normal send.
  - It prints counts only: found, valid now, re-queued, still invalid.
  - It never touches any other state.
  - A second run re-queues nothing.
- **S-320.4.** `PageRestriction::restrict()` does not lose the mark on a deadlock.
  - Retry the transaction a few times at the narrowest place. If you change `PageSettings::set`, prove the other callers are fine. Record the ruling.
  - If the mark would be unchanged, skip the write.
  - Case: a simulated 40001 on the first attempt gives a stored mark and no exception.
- **S-320.5.** Unchanged behaviour:
  - Encode-flow orders keep the 319 behaviour, and all 319 tests stay green.
  - Page switch off means nothing is sent.
  - /order-encode/telesms counts 'waiting' rows as waiting.

**Tests.** Write one failing test per case first, named with its case ID, at the real seam: the import job with fake sheet data, the HTTP fake for TeleSMS, the artisan command, and PageRestriction with a forced deadlock. Watch each red before writing the code. Revert the S-320.1 fix once to prove its test goes red.

## Incepxion port (after Likha is done)
Incepxion's own line is live at acc530cc: 319 on top of f17d3a93, without specs 312, 315, 317 or 318.
1. `git -C C:/mira/mira/projects/likha worktree add -b release/incx-320 C:/mira/mira/projects/likha-incx320 acc530cc`
2. Copy vendor from likha-wt320 with `robocopy.exe <src> <dst> /E /NFL /NDL /NJH /NJS /NP /MT:16`, never a link.
3. Cherry-pick the 320 commits and adapt them.
4. Run the 320 tests, `--filter Telesms tests/Feature`, and the PageSettings and PageRestriction tests there.
5. Push `release/incx-320`.
6. Record the counts under "Incepxion port" in the result.

## Constraints
- **Decided by the owner, don't reopen:**
  - Orders must reach TeleSMS with the right data, even if that takes a minute or two. Calls are manual and held, so the delay costs nothing.
  - The 52 skipped orders are to be recovered by the command after deploy. You don't run it against production.
- No migration unless truly needed, and then additive only.
- Commit messages carry no co-author, session or generator lines. Comments explain the reason and name no people or decision ids. The spec number may appear in commits.
- No commands that start with an environment variable.
- Push only `feat/320-import-send-and-restrict-retry` and `release/incx-320` to origin, plainly with `git push origin <branch>`. Don't deploy, don't open a PR, don't push main.
- Run the full suite on base c9bd4e69 and on the branch, one at a time, not in parallel. For the base, make a detached worktree of c9bd4e69 with vendor copied in, and remove it after.
- At most 2 tries per step. If the work turns out much bigger, stop and write what you found in the result.

## Done when
- S-320.1–5 pass, with the red lines recorded.
- The full suite adds no new failures, with both counts in the result.
- The Incepxion port is pushed, with its counts.
- The result has the rulings, the merge danger and the exact post-deploy command (dry run, then `--apply`), and its Progress ends with "result updated: done". Both branches are pushed.
