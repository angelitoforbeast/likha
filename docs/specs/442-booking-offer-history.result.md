# 442 — Result

Branch `fix/442-booking-offer-history`, from 249375b9 (live). No migrations.

## What changed

### 442-1 The offer and the retry read only the open times
`app/Services/Bookings/BookingFlow.php`
- :239 `$allOpen`: "Every time in this list is open. Never say that a listed time is taken or already booked."
- :240 the offer (save_to `booking_answer`): history 0 (was 10), user `{{last_input}}`; "The open times for
  {{booking_service}} on {{booking_day}} are: {{booking_times}}." + `$allOpen` + "Tell the customer these open times and
  ask which time they want. Keep it short." + the Taglish instruction.
- :256 the retry after "time just taken": history 0 (was 10), user `{{last_input}}`; "The booking step could not book
  {{booking_time}}: that time was just taken. Say so briefly. Name only {{booking_time}} as taken. Then offer the open
  times …: {{booking_times}}." + `$allOpen` + "Ask which one they want. Keep it short." + Taglish.

`app/Services/Bookings/BookingSteps.php`
- :257 the taken time comes from the booking step's result: on the `taken` exit, "Booking: book" (and "Booking: change")
  now also writes its `time` output (`booking_time`) as the clean time it tried (e.g. "9:00 AM", from its date and time
  inputs). Before, `booking_time` still held the AI pick's raw words, and `booking_error` is emptied by the "open times
  again" step before the retry, so the retry had no clean value from the booking step.

### 442-2 refresh-flow takes a flow already refreshed by 440
`app/Services/Bookings/BookingFlow.php`
- :69 `REFRESH_NOTE` is now "Booking flow refreshed from the template (spec 442)"; :71 `EARLIER_REFRESH_NOTES` keeps the
  440 note; :147 `notTemplate()` counts create, 442 and 440 version notes as the template's. Any other note (an editor
  Publish) still refuses.

### Tests
`tests/Feature/Bookings412/BookingOffer442Test.php` (new, 4 tests)
- :43 template and created flow: offer and retry history 0, user `{{last_input}}`, the open-times lines, Taglish; the
  offer never says "could not be booked"; the retry names `{{booking_time}}` as the only taken time.
- :112 flow engine, the chat holds an earlier failed attempt (a botcake_chats message, our sent reply "Pasensya na po,
  9:00 AM ay na-book na. That time was just taken…", a later message); the fake AI echoes every history message it gets.
  The offer has no "na-book na" / "taken" / "Pick another time" / "next time"; the offer request is exactly
  [system, user] with user "0917 000 0000"; no AI step got the old chat; 9:00 AM then books.
- :139 flow engine, 9:00 AM gets taken by two other customers before the pick ("9:00 AM po"): no booking; the retry
  request is [system, user] ("9 na lang po"), its prompt says "The booking step could not book 9:00 AM: that time was
  just taken.", `booking time` = "9:00 AM" (the step's clean time, not the pick's words), 9:00 AM is not in its list.
- :165 a flow made by Create and refreshed once by 440 (offer/retry history 10, note "(spec 440)"): dry run shows
  history 10; the run refreshes it (same flow, linked, history 0, notes create / 440 / 442); a second run: nothing to
  do; after an editor Publish: refused "edited".
- `BookingFlowSteps440Test.php` :81 offer/retry now history 0; :254 the refresh note is `REFRESH_NOTE` (442).

## Evidence

- Before the fix (spec + new test file only, 5aac78b6): 4 of 4 fail. The engine test shows the bug: the offer was
  "Pa-book po ng cleaning, 9:00 AM sa Dec 16 Pasensya na po, 9:00 AM ay na-book na. That time was just taken. … Bakante
  po ang 9:00 AM …"; the retry request had [system, user, assistant, user, user].
- After: `tests/Feature/Bookings412` OK (76 tests, 1249 assertions).

## Full suite

`C:\tools\likha-prun.sh` with 10 jobs: 452 units, 11,804 tests, 7 units nonzero, all known:
ChatbotDataSpeed S_207_9, CopyValuesServer S_343_3, CopyValuesScreen S_343_4, ExampleTest, ItemTableFitScript,
Read395Pin S_395_1 (2 data sets); known flaky BigBroadcast S_167_1; MarketingSummaryPerf skipped/risky. No new failures.

## To run for "Tech Flask Ph" (company likha), after the release

```
php artisan bookings:refresh-flow "Tech Flask Ph" --company=likha --dry-run
php artisan bookings:refresh-flow "Tech Flask Ph" --company=likha
```
