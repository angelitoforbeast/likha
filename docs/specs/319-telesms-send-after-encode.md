# Spec 319: send the order to TeleSMS after the encode result, not at row creation

**Project:** Likha (also Incepxion, same code). Sends new orders to TeleSMS for confirmation calls.
**Shape:** bug (cause already confirmed, see Why) · **Weight:** bounded · **Risk tier:** medium (order pipeline timing; no untrusted input added).

Save this text as `docs/specs/319-telesms-send-after-encode.md` in your first commit, with `docs/specs/319-telesms-send-after-encode.result.md` beside it.

## Why
Each live order is posted to TeleSMS 0–3 seconds after its macro_output row is created (`app/Services/OrderEncode/LiveOrder.php` create path ~L59 and update path ~L266 → `TelesmsOrders::queue`). The encode is still running then. Its later steps (the encode Runner, then Astra through `FlowEncode::afterAstra` when the row is not PROCEED) write or correct PROVINCE and the other fields 1–36 seconds later.

Production evidence, 20 orders matched across Likha, Incepxion and TeleSMS:
- Every order TeleSMS received without a province had its row's `updated_at` after `sent_at`.
- Every order that arrived complete had `updated_at` at or before `sent_at`.

About 75% of orders reached TeleSMS without a province. TeleSMS keeps the first copy and ignores re-sends as duplicates, so the fix has to be in when Likha sends.

Phase 1 is short because the cause is known. Build one test that goes red on the exact symptom: an order whose PROVINCE is written by the encode after the row is created is posted without `province`. Then fix it.

## Stories (add `## Slice 319 – send to TeleSMS after the encode result` to `qa/stories.md`)
- **S-319.1 (P1).** A live order created by the encode flow is posted to TeleSMS only once its encode result is final.
  - Final means Astra is done, or the encode is done when Astra does not run (PROCEED).
  - The body carries the row's fields as they are then: PROVINCE, CITY, BARANGAY, ADDRESS, ITEM, COD and details.
  - Case: the row is created with PROVINCE blank, the encode or Astra then fills it, and the posted body has that `province`.
- **S-319.2 (P1). Backstop.** If the encode result never becomes final (Astra busy, failed, skipped, a lost job, a crash), the order is still posted exactly once. It goes no later than a few minutes after the row was created; pick the delay, about 5 minutes, record the ruling, and keep it in one constant or setting. It is posted with whatever the row holds then.
- **S-319.3. Exactly once.** No path posts an order twice: the result hook, the backstop, retries, and the open-row update path. Keep using the existing `macro_output_telesms` state guard (`insertOrIgnore` / state `queued`). Case: the result hook and the backstop both fire, and there is one POST.
- **S-319.4.** The open-row update path (an order merged into a customer's open row) follows the same rule as S-319.1 and S-319.2.
- **S-319.5. Unchanged.**
  - The page switch `telesms.order_calls` off means nothing is sent.
  - CANNOT PROCEED, invalid phone and no name are finished as today.
  - The sheet import paths (`ImportLikhaFromGoogleSheet`, `ImportMacroFromGoogleSheet`) keep their current behaviour: their rows are complete when written.
  - `TELESMS_ORDER_FEED_SINCE`, the pause/resume and the retry window keep working.
  - /order-encode/telesms stats and problems still show the right states. A row waiting for its encode result shows as queued or waiting, never as stuck before the backstop time.
- **S-319.6.** The order's `ordered_at` and `external_id` do not change.

**Tests:** one failing test per case first, named with its case ID, at the seam the real call uses: the job, the encode-result hook, and `TelesmsOrders`. Use the HTTP fake for TeleSMS and assert the exact posted body or its keys. Expected values come from the case, not recomputed the way the code does it. Watch each red before the code. Revert the fix once to prove the S-319.1 test goes red, then restore it.

## Constraints
**Decisions already made (by the owner, don't reopen):**
- Keep it automatic for every page with the switch on. A flow "Webhook" step comes later, as a separate spec.
- Send after the encode and Astra, so the province is there.
- Calls are manual (Held) on TeleSMS, so a delay of seconds to minutes costs nothing.

**Threat model.** No new untrusted input. The order fields come from the encode (customer text, already handled as data). Trusted: config, env, page settings.

**Rules**
- Don't start other Claude Code sessions. Use subagents inside this session if needed.
- Plan first (`docs/plans/319-telesms-send-after-encode.md`), then build.
- No `Co-Authored-By`, `Claude-Session` or "Generated with Claude Code" lines in commits.
- Comments explain the reason. No people's names or decision ids. The spec number may appear in commits.
- No commands that start with an environment variable.
- No migration unless truly needed. If you need one, it must be additive only, and you must say so in the result.
- Don't touch production, don't deploy, don't open a PR. Push only the branch `feat/319-telesms-send-after-encode`.
- Your messages to the reviewer may be held because of a permission-mode mismatch. Write progress into the result's Progress section ("result updated: <stage>"), commit and push it. The reviewer reads from git.

## Budget
At most 2 tries at the same step. Small-to-medium job. If it turns out bigger, for example if the encode has no single "result final" point, stop and write what you found in the result.

## Done when
- [ ] S-319.1 to S-319.6 pass, each with a test named after its case, and the red lines are recorded in the result.
- [ ] `--filter Telesms tests/Feature` and `tests/Feature/OrderEncode` are green.
- [ ] Full suite on base 15236184 vs the branch adds no new failures (beyond the 3 known). Both counts are in the result.
- [ ] `qa/stories.md` has the slice. The result is filled in, including rulings and the merge danger. The branch is pushed. "result updated: done" is written.

## Out of scope
- The flow Webhook step.
- Backfilling provinces for orders already sent. TeleSMS handles that separately.
- Any TeleSMS change.
