# Result 315: order_missing, and Encode order can wait for the result

## Plan

Risk tier: medium (spec). No new table, no migration: the wait reuses the old order-encode ticket in `chatbot_ai_requests`
(model `order-encode`, status `encoding`), which 137 used and 143 kept for its sweep and `resumeAi`.

**G1. order_missing (OM-1)** (backend)
- New `App\Services\OrderEncode\OrderMissing::of(row, outputs, astra, locations)`: the rule, one value, no AI call.
- `OrderVars::read` adds `order_missing` (only when `order_hold_reason` is `address`, else blank), from the same row and the
  same encode basis as `order_hold_reason`. `OrderVars::named` knows the new name.
- The rule, in this order:
  1. province, city and barangay all blank → `full_address`;
  2. the row's PROVINCE is not a J&T province (`Locations::provinceOf`, blank included) → `province` when the row's city is a
     J&T city of some province and its barangay is in that city's list, else `full_address`;
  3. the CITY is not in the province's city list (`Text::cityInList`, the checker's own list check) → `city`;
  4. the BARANGAY is not in the city's barangay list (`Text::brgyInList`) → `barangay`;
  5. the place is a valid J&T combination: the judgement. Astra ran (fixed/partial) → Astra's final code; else the encode's
     hold rule (R2 → `province`; R4, R6 → `barangay`) or the checker's final word. The words map as Checker::computeW /
     MacroChecker::computeStatusCode name them: Barangay → `barangay`; City, City and Barangay → `city`; Province →
     `province`; Province and City, Province and Barangay, Full Address → `full_address`;
  6. ADDRESS not a real address line (`AddressLine::isReal`, spec 312) → `address_line`;
  7. none of these → blank (every address part checks out; the hold is about something else, e.g. Astra's TO FIX for a person).
- Picker: `order_missing` in the Order group with one-line help (ORDER_VAR_INFO), and in the Encode order help text.

**G2. Encode order can wait (OM-2)** (backend)
- Config: `wait_result` (checkbox, default off) and `max_wait` (seconds, default 180, clamped 30..600), saved only when
  the box is on, so old configs clean to exactly what they were. Port `timeout` only when on.
- `FlowEncode::start` also returns the order_encodes row it queued (or the one already queued/running for the row: busy
  rule, no second encode). `FlowEngine::encodeMacro`, when `wait_result` is on and there is such a row, calls
  `EncodeWait::begin`: a ticket (`order-encode` / `encoding`, deadline = max wait, context with the row, the order_encodes
  id and, in a sequence step, the step ticket), the customer's `__ai` mark, and the run suspends like a waiting AI step.
  It waits only where it can be resumed: a main-flow run or a sequence step, with the AI pool alive (its sweep is the
  backstop); otherwise it goes on at once as in 143, with a note.
- `EncodeWait::settle(?rowId)`: an `encoding` ticket whose encode (and Astra, when queued) is finished (`OrderVars::state`
  done/failed) → answered (done/failed), and the resume job; past the deadline → failed ("did not finish in time"). Called
  right after the encode (Runner), after Astra (FlowEncode::afterAstra), on a failed encode (Runner::fail), and from the AI
  pool's sweep every 5 s (backstop, also for a lost job). No queued job class changes.
- Resume, main flow: the existing `ChatbotRunner::resumeAi` → `encodeMacro` with the answer: done → **next**; failed or timeout
  → **timeout** when wired, else next; order_* re-read.
- Resume, sequence step: `resumeAi` hands a ticket with a step to `ChatbotSequences::resumeEncode`, which (under the customer
  lock, once) checks the subscription still holds the step, runs the step's flow from the Encode order node, then advances
  the subscription (or hands off its next send) like `continueStep`. `runStep` / `continueStep` do not advance a step that
  is waiting; `runStep` moves `next_send_at` past the deadline so the tick leaves it alone.
- Customer message while waiting: the same as a waiting AI step: `ChatbotAiQueue::pending` sees the `__ai` mark, the chat
  job is put back ("locked") and runs after the resume.

**G3. Builder (OM-3)**: checkbox "Wait for the result (and Astra)" and "Max wait (seconds)", the summary "waits up to N s",
the help text (wait vs background, order_missing values), port `timeout` drawn only when on.

**G4.** Tests for every H/N/E case (new `OrderMissingTest`, `EncodeWaitTest`), the 143 tests that list the order_*
names, full suite vs base 3a27c554, result.

## What shipped

## Evidence per done-when item

## Story changes

## Rulings

## Merge danger
