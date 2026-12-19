# 442 — The booking offer reads only the open times

## The bug

In the booking flow made from the template (`app/Services/Bookings/BookingFlow.php` `graph()`), the AI step that writes
the offer of open times and the retry step after "time just taken" read the old chat (history 10). In a Messenger test
the offer said "9:00 AM ay na-book na" though the open-times step listed 9:00 as open and no booking existed: it read an
earlier failed attempt in the chat history.

## Stories

- **442-1** The offer and retry AI steps use history 0; their prompts get the customer's last message as
  `{{last_input}}` and say every listed time is open and never to call a listed time taken; the retry step says which
  time was just taken only from the booking step's result.
- **442-2** `bookings:refresh-flow` treats flows refreshed by 440 as unedited (so an existing template flow can be
  refreshed again).
- **442-3** Tests: template offer/retry history 0 + the prompt lines; a flow-engine test with a chat history containing
  a failed earlier attempt where the fake AI echoes its history: the offer contains no "na-book na"/"taken" (assert the
  AI request has no history messages); refresh-flow updates a flow already refreshed once by 440.

## Done when

- Tests fail before / pass after where new; `tests/Feature/Bookings412` passes; the full suite has no new failures.
- Result in `docs/specs/442-booking-offer-history.result.md`.
- No migrations.
