# 440 — Result

Branch `fix/440-booking-flow-steps`, from e089e17e. No migrations.

## What changed

### 440-1 Value steps: history 0, value-only answer
`app/Services/Bookings/BookingFlow.php`
- :194-198 the `$ai` step builder takes `history` (default 0); `$language` is the Taglish instruction.
- :207 date: "… If they give no date, answer with today's date. Answer with the date only, as YYYY-MM-DD, nothing else."
- :209 service: "… If it is not clear, answer with the first service. Answer with the service only, nothing else."
- :211 staff: "… Otherwise answer with: any. Answer with the name only (or any), nothing else."
- :239 time pick (the offer's reply and the retry message's reply both lead here): "… If they did not pick one,
  answer with {{booking_first}}. Answer with the time only, like 9:00 AM, nothing else."
- :234 the offer and :248 the retry message keep history 10 (they write to the customer).
- Each step keeps its existing none/unclear answer (today's date, the first service, "any", {{booking_first}}); no
  "NONE" was added since no step had one.

### 440-2 Defensive parse
`app/Services/Bookings/OpenTimes.php`
- :170 `time()`: the whole-reply forms first (as before); else every time in the reply with a colon or am/pm
  (:176) is read; exactly one distinct time is that time, none or two different ones is null (never a pick between two).
  A same time twice ("9:00 AM (9:00 AM)") is one time. A bare number inside words ("Dec 16") is never a time.
- :143 `day()`: the date has the same simple fix: a reply with words around exactly one YYYY-MM-DD date (:147) is that
  date; two different ones are null. A plain date or date-time, and every other form ("Dec 18", "tomorrow"), is read as
  before.

### 440-3 Taglish texts
`app/Services/Bookings/BookingFlow.php`
- :213 "Pakibigay po ng mobile number ninyo para ma-contact namin kayo tungkol sa appointment."
- :217 each custom field: "Pakisagot po: <label>" (the label as the owner wrote it). The spec's "Ano po ang concern
  ninyo?" is the example of a field question; there is no per-label wording, every field uses "Pakisagot po: <label>".
- :232 "Pasensya na po, walang bakanteng oras para sa {{booking_service}} sa {{booking_day}}. Pumili po ng ibang araw."
- :244 "Booked na po kayo: {{booking_service}} sa {{booking_day}}, {{booking_time}} (oras sa Manila). Magpapadala po kami
  ng paalala bago ang appointment ninyo."
- :254 "Pasensya na po, hindi po namin na-book: {{booking_error}} Pakisend po ulit ang detalye, o subukan po ulit after a
  few minutes."
- :198 / :234 / :248 the offer and the retry: "Answer in Taglish unless the customer writes in another language; then
  answer in their language."
- Only the template changed: an existing flow is never rewritten by this (each page's flow is its own copy; the owner's
  texts stay). An existing flow changes only through 440-4, and only when unedited.

### 440-4 `bookings:refresh-flow {page} --company= [--dry-run]`
- `app/Console/Commands/BookingsRefreshFlow.php` (new): checks the company, runs under it, prints the page, the flow,
  "Old steps:" and "New steps:" (one line per step: id, type, saved field, history, text or instruction); dry run stops
  there ("Dry run: nothing was written."). Refusals exit 1 with "Refused: …".
- `app/Services/Bookings/BookingFlow.php`
  - :80 `templateGraph()` (shared with `create()`): the template for the page's current services, staff, fields.
  - :101 `refreshPlan()`: Appointments page, linked flow, `notTemplate()` passes; old vs new graph; "same" = nothing to do.
  - :133 `notTemplate()`: refused unless named "Booking – <page>" (or " (n)") with its "Booking: open times" and
    "Booking: book" steps, AND unedited: the first version row is "Create booking flow"'s (note `CREATE_NOTE`, :68),
    every version row is the template's (create or refresh: an editor Publish adds another note), no unpublished draft,
    and the live graph is the last version row's graph. Edited: "Flow #id "name" was edited since it was made (reason).
    Nothing was written; change it in the flow editor."
  - :113 `refresh()`: in one transaction with the flow row locked and checked again: writes the graph as the editor's
    Publish does (no draft, published_at, draft_version + 1 so an open editor reloads), a version row with note
    "Booking flow refreshed from the template (spec 440)" (:69), clears the flow cache and the Results version cache.
    Same flow id, the page link untouched. A second run on a refreshed, unedited flow says nothing to do.

### 440-5 Tests
`tests/Feature/Bookings412/BookingFlowSteps440Test.php` (new, 6 tests)
- :60 value steps history 0, `{{last_input}}`, the value-only ending, the existing fallbacks; offer/retry history 10;
  the retry's reply goes to the same pick.
- :93 Taglish texts and the Taglish instruction; an owner's edited text stays and a second page gets its own copy.
- :124 `time()` accepts "9:00 AM po", "Oras: 9:00 AM", "Sige po, 9am.", "9:00 a.m. po", the bug's paragraph; refuses
  "", "9:00 or 10:00", "9:00 AM o 10:30 AM po", "9:00 - 9:30", no time; `day()` with one / two ISO dates.
- :156 the full flow engine on the template flow (a real customer run, three messages, the AI faked): the time pick
  answers the bug's chatty paragraph with one time, and the booking is made at 2026-12-16 09:00 with "Booked na po
  kayo: Cleaning sa Wednesday, Dec 16, 9:00 AM …"; every value step was sent only its prompt and the customer's reply.
- :221 refresh of an unedited old template flow: dry run prints old and new steps and writes nothing; the run publishes
  a new version of the same flow (still linked, new service in, Taglish texts, history 0); a second run: nothing to do.
- :262 refused: an unpublished edit, a published edit, a renamed flow, a page without a flow, an unknown company;
  nothing written.
- `tests/Feature/Bookings412/FlowTemplateTest.php`: the two text checks follow the Taglish texts.

## Evidence

- Before the fix (spec commit only + the new test file): 6 of 6 new tests fail: history 10 is not 0; the Taglish text
  is missing; `time('9:00 AM po')` is null; the engine run fails at the first AI step (it read the chat history);
  `bookings:refresh-flow` does not exist.
- After: `BookingFlowSteps440Test` OK (6 tests, 169 assertions); `tests/Feature/Bookings412` (FlowTemplateTest,
  BookingSetup436Test, PageTypeCompany438Test, OpenTimesTest, BookingStepsTest …) OK (72 tests, 1175 assertions).

## Full suite

`C:\tools\likha-prun.sh` with 8 jobs (another worktree's suite was running at the same time): 451 units, 11,793 tests,
11 units nonzero. No new failures:
- Known: ChatbotDataSpeed S_207_9, CopyValuesServer S_343_3, CopyValuesScreen S_343_4, ExampleTest,
  ItemTableFitScript, Read395Pin S_395_1 (2 data sets).
- Known flaky: BigBroadcast S_167_1, SequencePoolThroughput BP_2_H, AstraReplayCommand S_31_3.
- MarketingSummaryPerf: skipped (listed as skipped/risky, as known).
- Under load only, passing alone: GatewaySendStalls S_383_A_4 (a 50 ms timing limit, 53.7 / 50.6 ms under load;
  alone OK, 14 tests) and Org413 OrgChartCanvas S_413_2 (alone OK, 10 tests). Neither touches bookings.

## To run for the page "Tech Flask Ph" (company likha), on the server that runs Likha

```
php artisan bookings:refresh-flow "Tech Flask Ph" --company=likha --dry-run
php artisan bookings:refresh-flow "Tech Flask Ph" --company=likha
```

The dry run prints the old and new steps; if it says "Refused: … was edited since it was made", the owner changed the
flow in the editor and it is left as it is (update it there, or decide separately). Nothing to deploy beyond this
branch; no migrations.
