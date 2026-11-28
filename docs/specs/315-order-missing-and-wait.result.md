# Result 315: order_missing, and Encode order can wait for the result

**Status:** done (pending the reviewer's check; nothing deployed)
**Branch:** `feat/315-order-missing-and-wait`, cut from origin/main 3a27c554
**Amendment:** 315-1 (max wait 30–180 s), applied; see Rulings.

## Plan

Risk tier: medium (spec). No new table, no migration: the wait reuses the old order-encode ticket in `chatbot_ai_requests`
(model `order-encode`, status `encoding`), which 137 used and 143 kept for its sweep and `resumeAi`.

**G1. order_missing (OM-1)** (backend)
- New `App\Services\OrderEncode\OrderMissing::of(row, outputs, astra, locations)`: the rule, one value, no AI call.
- `OrderVars::read` adds `order_missing` (only when `order_hold_reason` is `address`, else blank), from the same row and the
  same encode basis as `order_hold_reason`. `OrderVars::named` knows the new name.
- Picker: `order_missing` in the Order group with one-line help (ORDER_VAR_INFO), and in the Encode order help text.

**G2. Encode order can wait (OM-2)** (backend)
- Config `wait_result` (default off) and `max_wait` (default 180; 30..600 in the spec, 30..180 after amendment 315-1), saved only
  when on, so old configs clean to exactly what they were. Port `timeout` only when on.
- `FlowEncode::start` also returns the order_encodes row it queued, or the one already queued/running for the row (busy rule).
  `FlowEngine::encodeMacro` with `wait_result` on calls `EncodeWait::begin`: ticket + `__ai` mark, the run suspends like a waiting AI step.
- `EncodeWait::settle` ends the ticket when the encode (and Astra, when queued) is finished, or at the deadline; called by the encode,
  Astra and failure paths and by the AI pool's sweep. No queued job class changes.
- Resume: main flow through the existing `ChatbotRunner::resumeAi`; a sequence step through a new `ChatbotSequences::resumeEncode`.

**G3. Builder (OM-3)**: checkbox, max wait, summary "waits up to N s", help, timeout port only when on.

**G4.** Tests for every H/N/E case, the 143 tests that list the order_* names, full suite vs base 3a27c554, stories, doc.

## What shipped

### Files
- **New:** `app/Services/OrderEncode/OrderMissing.php` (the rule), `app/Services/OrderEncode/EncodeWait.php` (begin, resumed, answer,
  settle, settleRows, wake).
- **Changed:**
  - `app/Services/OrderEncode/OrderVars.php`: `order_missing` in NAMES and `read`; `basis()` (the old private `holdReason` split so both
    variables share one read); `named()` knows `missing`.
  - `app/Services/OrderEncode/FlowEncode.php`: `start` returns `encode` (the queued or in-flight order_encodes row); `inFlight()`
    (`busy()` now uses it); `afterAstra` wakes the waiting run.
  - `app/Services/OrderEncode/Runner.php`: wakes the waiting run after the encode of an upload row and when it fails.
  - `app/Services/Chatbot/FlowEngine.php`: `encodeMacro` waits when asked and resumes to next / timeout; run reason "waiting for the encode".
  - `app/Services/Chatbot/FlowGraph.php`: `ENCODE_WAIT` 180, `ENCODE_WAIT_MIN` 30, `ENCODE_WAIT_MAX` 180; `ports` (timeout when on);
    `cleanConfig` (`wait_result`, `max_wait` only when on).
  - `app/Services/Chatbot/FlowRun.php`: `$encodeWait` (the max wait of a waiting run).
  - `app/Services/Chatbot/ChatbotRunner.php`: `resumeAi` builds the encode answer with `EncodeWait::answer` and hands a sequence-step
    ticket to `ChatbotSequences::resumeEncode`.
  - `app/Services/Chatbot/ChatbotSequences.php`: `runStep` and `continueStep` do not move a waiting step on (`waitEncode`);
    new `resumeEncode`.
  - `app/Services/Chatbot/ChatbotAiQueue.php`: the sweep's encode branch is `EncodeWait::settleRows` on the same capped, indexed SELECT
    (now all `encoding` rows, not only the late ones; the 137 leftover rule is kept inside settleRows).
  - `app/Services/Chatbot/ChatbotEvents.php`: inbox line for the new `encode_wait` event.
  - `app/Http/Controllers/ChatbotFlowController.php`: ORDER_VAR_INFO `order_missing`.
  - `resources/views/chatbot/editor.blade.php`: ports, port label, summary, form, help.
  - Tests: new `OrderMissingTest` (34 incl. data sets), `EncodeWaitTest` (17), `EncodeWaitBuilderTest` (13); `EncodeMacroTest` and
    `UploadEncodeBuilderTest`: `order_missing` added to the three lists of order_* names (S-143.9 ×2, S-143.11).
  - Docs: `docs/order-encode.md` (wait and order_missing), `qa/stories.md` (S-315).
- **Migrations:** none.

### order_missing: the exact rule (`OrderMissing::of`)
Read only when `order_hold_reason` is `address`; blank otherwise (final row, not encoded yet, no row, or hold phone / duplicate /
name / price / other). The inputs are the same as for `order_hold_reason`: the row's current PROVINCE, CITY, BARANGAY, ADDRESS; the
outputs (hold rule, final) of the row's latest done live encode, or for a row without one the "HOLD Rn" of AI ANALYZE and APP
SCRIPT CHECKER (as 143 did); Astra's result stored on that encode (`input.astra`). The J&T lists are the encoder's own
(`LocationList::exactLocations`, the same file and maps the encode uses). The first rule that applies:

| # | Condition | Value | Reused code |
|---|---|---|---|
| 1 | PROVINCE, CITY and BARANGAY all blank | `full_address` | – |
| 2 | PROVINCE is not a J&T province (blank included): if the row's CITY and BARANGAY are a J&T pair of some province → `province`, else (two or more missing, province included) | `province` / `full_address` | `Locations::provinceOf`, `cityList`, `barangayList`, `Text::cityInList`, `Text::brgyInList` |
| 3 | CITY not in the province's J&T city list (blank included; the barangay cannot be judged) | `city` | `Text::cityInList` (the checker's list check; also the `validateRow` "CITY wala sa list ng province" rule) |
| 4 | BARANGAY not in the city's J&T barangay list (blank included) | `barangay` | `Text::brgyInList` (also `validateRow` "BARANGAY wala sa list ng city") |
| 5 | The place is a valid J&T combination: the judgement. Astra ran (status fixed/partial) → Astra's final code; else the encode's hold rule (R2 → `province`; R4, R6 → `barangay`) or the checker's final word. Words: Barangay → `barangay`; City, City and Barangay → `city`; Province → `province`; Province and City, Province and Barangay, Full Address → `full_address` | as mapped | `Rules` R2/R4/R6 (from `outputs.hold`), `Checker::computeW` / `MacroChecker::computeStatusCode` words, Astra `final_code` |
| 6 | ADDRESS is not a real address line | `address_line` | `AddressLine::isReal` (spec 312, the same check as R7 and `validateRow` "ADDRESS") |
| 7 | none of the above | blank | – |

### The wait: how it suspends and resumes
- **When it waits.** `wait_result` on, and `FlowEncode::start` left an encode for the row queued or running (the one it queued, or the one
  another run queued: no second encode). A final row, the "no row" failure and "not ready" failure never wait. It waits only where the
  run can be continued and resolved (`EncodeWait::cannot`): not the Test tab; a main-flow run (`startedBy` null: chat run, wait-skip run,
  run after a send) or a sequence step holding its subscription (`sequenceTicket.subscription_id`); the ticket table exists; the AI pool
  is alive (its sweep is the backstop). Otherwise it goes on with next at once as in 143 and records `encode_wait` "not waiting: <reason>".
- **Suspend (main flow and sequence step).** A `chatbot_ai_requests` row: model `order-encode`, status `encoding`, deadline = now +
  max wait, context = the run (input, name, time, AI calls, steps, ad group), `row_id`, `order_encode` (the order_encodes id), `wait`, and in
  a sequence step `sequence` (the step ticket). The customer's `__ai` = that request id; `aiPending` and `encodeWait` set; event
  `encode_wait` waiting; the run ends with "waiting for the encode".
  - Main flow: as after an AI step, `ChatbotRunner::handle` returns `locked` for any later chat of the customer.
  - Sequence step (`runStep`): the step is not moved on and no "ran" event is written; the subscription gets `dispatched_at` null and
    `next_send_at` = now + max wait + 60 s, so the tick leaves it alone. In a step continued after a send (`continueStep`) the subscription
    stays tied to that send ticket and gets a fresh `dispatched_at`, so the 20-minute backstop does not finish it while it waits.
- **The end of the wait (`EncodeWait::settle` / `settleRows`).** For each `encoding` ticket: the state of its order_encodes row
  (`OrderVars::state`: done, or failed; `running` while Astra is queued and not finished). Finished → answered with `done` or `failed`;
  else past the deadline → failed "The encode did not finish in time."; then one `ResumeChatbotAi` (conditional update, so once). Called
  right after the encode job (`Runner::uploaded`), after Astra (`FlowEncode::afterAstra`, which also runs when the Astra job fails or
  cannot be queued), when the encode fails (`Runner::fail`, which `EncodeOrder::failed` calls), and by the AI pool's sweep every 5 s.
  `wake` never lets a failure reach the job.
- **Resume, main flow.** `ChatbotRunner::resumeAi` → the existing `resume` (customer lock, once, `__ai` must match, same flow and node)
  → `FlowEngine::encodeMacro` with `EncodeWait::answer`: `done` → **next**; `failed` or late → **timeout** when it has a wire, else **next**.
  order_* are read again, so `order_status`, `order_hold_reason`, `order_missing`, `order_encode_state` show the result.
- **Resume, sequence step.** `resumeAi` sees `context.sequence` and calls `ChatbotSequences::resumeEncode` (customer lock, once, `__ai`
  must match): the subscription must still hold the step (active, same current_step, same send ticket); the step's published flow must
  still have the Encode order node; a paused bot ends the step without sending. It runs the step's flow from the Encode order node with
  the answer, then moves the subscription on (`advance`), hands off its next send (`sending`), or waits again.
- **Timeout.** The sweep fails the ticket at the deadline; the run goes to timeout (or next), the note and the `encode_macro` event say
  "No result in N s: the encode goes on in the background". The encode and Astra jobs go on and write the row as in 143; their wake finds
  no waiting ticket.
- **Customer message while waiting.** The same as a waiting AI step today: the `__ai` mark makes the chat job return `locked` (it is
  put back on the queue) and it runs after the resume. In a sequence step with exit on reply, the reply unsubscribes the customer, and the
  resume then drops the step (event `ai_dropped` "the customer left the sequence step").
- **Job failure / lost job.** A failed encode job (`EncodeOrder::failed` → `Runner::fail`) resolves the ticket at once as `failed` →
  timeout port, note "The encode failed". A lost job (worker died) is resolved by the sweep at the deadline → timeout. A dead AI pool:
  nothing waits (checked before waiting); a pool that dies during a wait leaves the ticket until it restarts (the same as an AI step).

### Editor
- Form: "Wait for the result (and Astra)" checkbox (default off) and, when on, "Max wait (seconds, 30 to 180)" (number, default 180,
  clamped). Help: "Off: runs in the background and goes on with next at once. On: the run waits here …" and the order_* list with
  `order_missing (barangay, city, province, address_line, full_address or blank)`.
- Canvas: summary "Encodes the order row and waits for the result … ⏳ waits up to N s"; port `timeout` ("timeout (no result in time)")
  only when on (Apply drops a timeout wire when the box is turned off, as for any vanished port).
- Variable picker: `order_missing` under Order with the help "what the address lacks when order_hold_reason is address: …".
- Inbox: `encode_wait` lines ("waiting for the result (up to N s)" / "not waiting: …").
- `npm run build`: not run (no new classes; the editor script is inline Blade). Browser check: not run (no browser in this session).

## Evidence per done-when item

### 1. A test for every case; full suite vs base
Red first: the three new files run against the base code (app/ and resources/ stashed): 64 tests, 50 errors, 9 failures — e.g.
`Undefined array key "order_hold_reason"` (no order_missing), `Node n5 has no port "timeout"` (no wait config), "Failed asserting that two
arrays are identical" (clean drops `wait_result`). The 5 that passed on base are blank-value cases that are correct before the change too.

| Case | Test | Result |
|---|---|---|
| OM-1 H: city + province valid, barangay blank → barangay | `OrderMissingTest::test_S_315_1_order_missing_names_…` "H: city and province valid, barangay blank" | pass |
| OM-1 H: barangay not under that city → barangay | same, "H: barangay not under that city" (+ "not in the J&T list at all", "R6", "checker word Barangay"); `test_S_315_1_a_real_encode_held_for_the_barangay_says_barangay` | pass |
| OM-1 H: city not under that province → city | same, "H: city not under that province" (+ "city blank", "checker word City and Barangay") | pass |
| OM-1 province values | same, "H: province blank…", "H: province not in the J&T list", "H: R2 …" | pass |
| OM-1 H: Address Line 1 "N/A" or only the barangay → address_line | same, "H: place valid, address line N/A", "… only the barangay name", "… blank" | pass |
| OM-1 H: no place at all → full_address | same, "H: no place at all", "H: province and city both missing", "H: province missing and the barangay is not under the city", "checker word Province and City" | pass |
| OM-1 N: PROCEED row → blank; hold phone/duplicate/price → blank | `test_S_315_1_order_missing_is_blank_when_the_row_is_final_or_the_hold_is_not_about_the_address` (PROCEED, waybill, phone, duplicate, price, name); `…_before_the_row_is_encoded_and_without_a_row` | pass |
| OM-1 E: Astra fixed the place, Address Line 1 not real → address_line | same data provider, "E: Astra fixed the place but the address line is still not real" (+ "Astra left the barangay open", "Astra TO FIX on a complete address", "Astra failed") | pass |
| OM-1 row without a flow encode; named; picker | `test_S_315_1_a_row_without_a_flow_encode_…` (3), `…_is_named_…`, `EncodeWaitBuilderTest::test_S_315_1_the_variable_picker_lists_order_missing_with_help` | pass |
| OM-2 H: main flow, Condition sees the result without a delay | `EncodeWaitTest::test_S_315_2_main_flow_waits_and_the_condition_sees_the_final_result_without_a_delay_step`, `…_main_flow_wait_on_a_held_order_reads_order_missing` | pass |
| OM-2 H: sequence step | `test_S_315_2_a_sequence_step_waits_and_resumes_inside_the_step` (real `runStep`, `tick`, resume, `advance`) | pass |
| OM-2 H: Astra → only after Astra; not needed → after the encode | `test_S_315_2_astra_runs_so_the_run_resumes_only_after_astra`, `…_astra_on_but_not_needed_resumes_after_the_encode` | pass |
| OM-2 N: max wait passes → timeout (or next), note, encoded later | `test_S_315_2_past_the_max_wait_…` ("timeout wired", "timeout not wired: next"), `test_S_315_2_a_sequence_step_past_the_max_wait_goes_to_timeout` | pass |
| OM-2 N: wait off → next at once (143 cases pass) | `test_S_315_2_wait_off_goes_on_at_once_as_in_143`; all S-143 tests in `EncodeMacroTest` / `ExpressLaneTest` / `UploadEncodeBuilderTest` | pass |
| OM-2 E: customer writes while waiting; no duplicate encode | `test_S_315_2_a_customer_message_during_the_wait_waits_like_after_an_ai_step_and_nothing_is_encoded_twice`, `test_S_315_2_a_row_already_being_encoded_is_waited_for_without_a_second_encode` | pass |
| OM-2 E: Test tab | `test_S_315_2_the_test_tab_queues_nothing_and_does_not_wait` | pass |
| OM-2 E: job fails / lost → timeout, never stuck | `test_S_315_2_a_failed_encode_job_resumes_through_timeout_at_once`, `test_S_315_2_a_lost_encode_job_resumes_through_timeout_by_the_sweep`, `test_S_315_2_without_a_running_ai_pool_the_step_does_not_wait`, `test_S_315_2_a_sequence_step_whose_customer_left_the_sequence_while_waiting_is_not_continued` | pass |
| Amendment 315-1: 30–180, clamp on save and on run | `EncodeWaitBuilderTest::test_S_315_3_the_wait_config_is_cleaned` (9 data sets), `EncodeWaitTest::test_S_315_2_a_saved_max_wait_above_180_waits_180_on_run_amendment_315_1` | pass |
| OM-3 | `EncodeWaitBuilderTest::test_S_315_3_the_timeout_port_…`, `…_saves_and_reloads_with_its_timeout_wire`, `…_form_summary_port_label_and_help_…` | pass |

Full suite, both trees with `php artisan config:clear` then `php -d memory_limit=4G vendor/bin/phpunit --log-junit <file>` (Herd PHP 8.4):
- **Base 3a27c554** (this worktree before any code change): 6693 tests, 109853 assertions, 0 errors, 3 failures, 15 skipped.
- **Branch 3d972062** (code and tests as pushed; after it only docs and one whitespace fix in `FlowEngine.php`): 6757 tests,
  110099 assertions, 0 errors, 3 failures, 15 skipped. +64 tests = the three new files (34 + 17 + 13).
- **Red:** the same 3 on both runs, all known and unrelated (spec 313/314 listed them):
  `ExampleTest::test_the_application_returns_a_successful_response`,
  `ItemTableFitScriptTest::test_every_catalog_column_id_has_a_minimum_width_and_a_place_in_the_drop_order`,
  `SharedPagesBasePinTest::test_S_42_4_the_shared_owner_pages_render_byte_for_byte_as_at_the_base` (/owner/private). No new failure.
- The three 143 tests that list the order_* names (S-143.9 ×2, S-143.11) failed with `order_missing` added, as expected, and were updated.

### 2. The result lists the rules, the wait, the editor
Above under What shipped.

### 3. Pushed, Merge danger
`git push -u origin feat/315-order-missing-and-wait` (branch only; no PR opened, no main/develop push). Merge danger below.

## Commits
- c03071b9 docs: spec 315 and result skeleton
- 9b736e11 docs: 315 plan
- b2a1cd46 feat: order_missing names the part of the address a held order lacks (spec 315 OM-1)
- 3d972062 feat: Encode order can wait for the result (and Astra) in a main flow and in a sequence step, with a timeout port (spec 315 OM-2, OM-3, amendment 315-1)
- the commit of this result, the doc, the stories and the whitespace fix

## Story changes
- New S-315.1 to S-315.3 in `qa/stories.md`.
- S-143.9 (two tests) and S-143.11: the exact lists of order_* names gain `order_missing`; nothing else in 143 changed. S-143.10 (an old
  `wait` key is dropped) still holds: the 315 keys are `wait_result` and `max_wait`.

## Rulings
- **Amendment 315-1 (verbatim):** "Amendment 315-1 (save it verbatim as handoff note in your result under Rulings; it changes OM-2): the
  owner decided the wait is at most 3 minutes. The Encode order "max wait" setting is now allowed 30-180 seconds (not 30-600), default 180.
  A saved value above 180 is clamped to 180 on save and on run. Update the tests and the editor's input limits accordingly. Reason
  (owner): "3 minutes siguro, max.""
  Applied: `FlowGraph::ENCODE_WAIT_MAX` = 180, `EncodeWait::seconds` clamps on save (`cleanConfig`) and on run, the editor input is
  min 30 / max 180 and clamps, tests updated.
- **"R7/no address" in full_address.** R7 with a valid J&T place is `address_line` (the H case "Address Line 1 N/A → address_line");
  `full_address` is when there is no usable place at all, or the province is missing together with another part.
- **Blank when nothing is missing.** When the hold is "address" but every part checks out (e.g. Astra's TO FIX for a person, CANCEL?,
  INQUIRY?), `order_missing` is blank: the hold is not about a missing part, so the flow should not ask one. Tested ("E: Astra TO FIX on a
  complete address").
- **Order of the sources.** The spec says "the encode's own outputs and hold rule, Astra's final result when Astra ran, and the row's
  current fields". The row's current fields decide first whether a part is blank or not in the J&T lists (they hold the latest values,
  after the encode, Astra or a staff edit); only when the place is a valid combination does the judgement come from Astra (when it ran)
  or the encode's hold rule and checker word; the address line last. This keeps "the row is fixed now" from being answered with a stale
  encode word.
- **R4 on a valid-looking place → barangay** (the city is valid by then; the combination fails on the barangay label).
- **A failed encode goes to timeout, not failed.** The spec: "the encode job fails / is lost → resume through timeout". The failed port
  keeps its 143 meaning (no order row / not ready, nothing queued).
- **Customer message while waiting** is handled as a waiting AI step handles it: held (`locked`) until the resume, then run.
- **Waits only with a live AI pool.** Its sweep is what ends a late ticket; without it a wait could hold the customer, so the step does
  not wait then (note in the run). Same condition as the async AI step.
- **The wait attaches to an encode already in flight** for the row (busy rule) instead of failing or queuing a second one.
- `vendor/bin/pint --test` not run: the repo has no `pint.json` and its files are not Pint-formatted (long lines), so Pint would flag
  every touched file; style follows the files.

## Merge danger
- **Migrations:** none. No new table or column; the wait uses `chatbot_ai_requests` rows with model `order-encode`, status `encoding`
  (the 137 ticket shape), already excluded from every AI report (BotHealth, LiveFeed, ProblemsPanel, ResponseSpeed, ChatbotAiCompare).
- **Queued job classes:** none changed (`EncodeOrder`, `RunEncodeAstra`, `ResumeChatbotAi`, `RunChatbotSequenceStep` untouched). No drain
  needed.
- **What staff see change:** the Encode order form has a new checkbox "Wait for the result (and Astra)" and a "Max wait" field; the picker
  has `order_missing`; the canvas shows a timeout port and "waits up to N s" only on a step with the box on; inbox lines for `encode_wait`.
  A flow that does not tick the box saves and runs exactly as before (tested: config, ports, no ticket, next at once).
- **Behaviour without the box:** the only always-on changes are `order_missing` being read with the other order_* (only in flows that
  name an order_* variable, one extra in-memory check, no query) and the AI sweep reading all `encoding` tickets instead of only late
  ones (normally zero rows; same capped, indexed SELECT).
- **Revert:** revert the two feature commits (b2a1cd46, 3d972062). A flow saved with the box on then just loses the keys on its next
  save and runs as 143 (the extra keys are ignored; a timeout wire would be refused on the next save, so untick the box first). A ticket
  left waiting at revert time is ended by the old sweep branch at its deadline (answer present → next, else failed → the run goes on).
- **Incepxion cherry-pick touches:** `app/Services/OrderEncode/{OrderMissing,EncodeWait}.php` (new), `OrderVars.php`, `FlowEncode.php`,
  `Runner.php`, `app/Services/Chatbot/{FlowEngine,FlowGraph,FlowRun,ChatbotRunner,ChatbotSequences,ChatbotAiQueue,ChatbotEvents}.php`,
  `app/Http/Controllers/ChatbotFlowController.php`, `resources/views/chatbot/editor.blade.php`, the tests listed above, `docs/order-encode.md`,
  `qa/stories.md`. Nothing site-specific. Conflicts are most likely in `ChatbotSequences.php` and the editor if Incepxion's line differs there.
- **Read-only check after the release** (MySQL, either site; read-only SELECTs):
  ```sql
  -- runs that waited, average and max wait, timeouts, failed encodes, stuck tickets (last 2 days: the sweep clears the
  -- answer text of finished rows after KEEP_DAYS = 2; error and the times stay)
  SELECT COUNT(*) AS waited,
         ROUND(AVG(TIMESTAMPDIFF(SECOND, created_at, answered_at))) AS avg_wait_s,
         MAX(TIMESTAMPDIFF(SECOND, created_at, answered_at)) AS max_wait_s,
         SUM(error = 'The encode did not finish in time.') AS timeouts,
         SUM(answer = 'failed') AS encode_failed,
         SUM(status = 'encoding' AND deadline_at < NOW() - INTERVAL 1 MINUTE) AS stuck
  FROM chatbot_ai_requests
  WHERE model = 'order-encode' AND created_at >= NOW() - INTERVAL 2 DAY;
  -- order_missing values seen: the encode_macro events after a wait carry no value, so read what the flows did with it
  SELECT JSON_UNQUOTE(JSON_EXTRACT(detail, '$.result')) AS result, COUNT(*) FROM chatbot_events
  WHERE type IN ('encode_wait', 'encode_macro') AND created_at >= NOW() - INTERVAL 7 DAY GROUP BY 1;
  ```
  `order_missing` itself is computed when read and never stored or logged (like the other order_* values). To see its values, run on a
  sample of held rows the same rule through tinker read-only: `App\Services\OrderEncode\OrderVars::read('<page>', '<psid>')['order_missing']`
  for the customers of the last day's CANNOT PROCEED / blank rows, and count by value.
